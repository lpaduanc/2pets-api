<?php

namespace App\Services\Appointment;

use App\Enums\AppointmentStatus;
use App\Enums\NotificationType;
use App\Models\Appointment;
use App\Notifications\Support\FrontendRoute;
use App\Services\Notification\NotificationService;
use App\Support\BusinessClock;
use Illuminate\Support\Collection;

/**
 * Lembretes de consulta (24 h e 2 h antes). A agenda guarda hora de parede, então a janela é
 * calculada em Brasília; e a hora vem de `startsAt()`, porque `appointment_date` sozinha é 00:00
 * em tudo que a clínica marca.
 */
final class AppointmentReminderSender
{
    /** O comando roda a cada 10 min: 20 de janela dão duas chances, e `alreadySent()` evita repetir. */
    private const TOLERANCE_MINUTES = 10;

    /** `pending` fica de fora: a clínica ainda não aceitou, lembrar seria prometer. */
    private const REMINDABLE_STATUSES = [AppointmentStatus::SCHEDULED, AppointmentStatus::CONFIRMED];

    public function __construct(private readonly NotificationService $notifications) {}

    /** @return int quantos lembretes saíram */
    public function send(NotificationType $type, int $hoursAhead): int
    {
        $due = $this->startingIn($hoursAhead)->reject(fn (Appointment $appointment): bool => $this->alreadySent($appointment, $type));
        $due->each(fn (Appointment $appointment) => $this->remind($appointment, $type, $hoursAhead));

        return $due->count();
    }

    /** @return Collection<int, Appointment> */
    private function startingIn(int $hours): Collection
    {
        $target = BusinessClock::wallNow()->addHours($hours);
        $from = $target->subMinutes(self::TOLERANCE_MINUTES);
        $until = $target->addMinutes(self::TOLERANCE_MINUTES);

        return Appointment::query()
            ->whereIn('status', array_column(self::REMINDABLE_STATUSES, 'value'))
            // Dias inteiros, que o índice atende; a hora exata é conferida abaixo.
            ->where('appointment_date', '>=', $from->startOfDay())
            ->where('appointment_date', '<', $until->startOfDay()->addDay())
            ->whereHas('client')
            ->with(['client', 'professional.professional'])
            ->get()
            ->filter(fn (Appointment $appointment): bool => $this->hasTime($appointment)
                && $appointment->startsAt()->betweenIncluded($from, $until))
            ->values();
    }

    /** Agendamento antigo sem hora não pode virar "sua consulta é às 00:00". */
    private function hasTime(Appointment $appointment): bool
    {
        return $appointment->appointment_time !== null || ! $appointment->appointment_date->isStartOfDay();
    }

    /** O horário entra na conferência: consulta remarcada merece um lembrete novo. */
    private function alreadySent(Appointment $appointment, NotificationType $type): bool
    {
        return $appointment->client->notifications()
            ->where('data->type', $type->value)
            ->where('data->data->appointment_id', $appointment->id)
            ->where('data->data->starts_at', $this->startLabel($appointment))
            ->exists();
    }

    private function remind(Appointment $appointment, NotificationType $type, int $hoursAhead): void
    {
        $professionalName = $appointment->professional?->professional?->business_name
            ?? $appointment->professional?->name;
        $start = $appointment->startsAt();

        $this->notifications->sendNotification(
            $appointment->client,
            $type,
            "Lembrete: Consulta em {$hoursAhead} horas",
            "Você tem uma consulta agendada com {$professionalName} em {$start->format('d/m/Y')} às {$start->format('H:i')}.",
            [
                'appointment_id' => $appointment->id,
                'appointment_date' => $appointment->appointment_date->toISOString(),
                'starts_at' => $this->startLabel($appointment),
                'professional_name' => $professionalName,
            ],
            actionUrl: FrontendRoute::TUTOR_APPOINTMENTS,
        );
    }

    /** Hora de Brasília, sem fuso. */
    private function startLabel(Appointment $appointment): string
    {
        return $appointment->startsAt()->format('Y-m-d\TH:i');
    }
}
