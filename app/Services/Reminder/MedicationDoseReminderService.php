<?php

namespace App\Services\Reminder;

use App\Enums\NotificationType;
use App\Models\PetMedication;
use App\Notifications\Support\FrontendRoute;
use App\Services\Medication\MedicationDoseLedger;
use App\Services\Notification\NotificationService;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisa o tutor na hora de cada dose, uma vez por dose.
 *
 * A reserva em `medication_doses` vem antes do envio: se o envio falhar, a dose fica sem aviso em
 * vez de arriscar um aviso repetido, que poderia levar a uma dose em dobro.
 */
final class MedicationDoseReminderService
{
    /** Cobre execuções atrasadas. Depois disso o aviso já não é "na hora". */
    private const WINDOW_MINUTES = 30;

    private const CHUNK_SIZE = 500;

    public function __construct(
        private readonly MedicationDoseLedger $ledger,
        private readonly NotificationService $notifications,
    ) {}

    /** @return int quantas doses foram avisadas */
    public function sendDue(): int
    {
        $now = CarbonImmutable::now();
        $sent = 0;

        $this->runningMedications($now)->chunkById(self::CHUNK_SIZE, function (Collection $medications) use ($now, &$sent): void {
            $sent += $medications
                ->filter(fn (PetMedication $medication): bool => $this->dueDose($medication, $now) !== null)
                ->load('pet.user')
                ->filter(fn (PetMedication $medication): bool => $this->sendSafely($medication, $this->dueDose($medication, $now)))
                ->count();
        });

        return $sent;
    }

    private function runningMedications(CarbonImmutable $now): Builder
    {
        $windowStartDay = $now->subMinutes(self::WINDOW_MINUTES)->setTimezone(BusinessClock::timezone())->toDateString();

        return PetMedication::query()
            ->withDoseReminders()
            ->where('start_date', '<=', BusinessClock::todayString())
            ->where(fn (Builder $end) => $end->whereNull('end_date')->orWhere('end_date', '>=', $windowStartDay))
            ->whereHas('pet.user', fn (Builder $user) => $user->whereNull('deactivated_at'));
    }

    private function dueDose(PetMedication $medication, CarbonImmutable $now): ?CarbonImmutable
    {
        return $medication->doseSchedule()?->dueWithin($now, self::WINDOW_MINUTES);
    }

    private function sendSafely(PetMedication $medication, CarbonImmutable $scheduledAt): bool
    {
        try {
            if (! $this->ledger->claimNotice($medication, $scheduledAt)) {
                return false;
            }

            $this->notify($medication, $scheduledAt);

            return true;
        } catch (Throwable $exception) {
            Log::error('Medication dose reminder failed', [
                'pet_medication_id' => $medication->id,
                'pet_id' => $medication->pet_id,
                'scheduled_at' => $scheduledAt->toIso8601ZuluString(),
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function notify(PetMedication $medication, CarbonImmutable $scheduledAt): void
    {
        $pet = $medication->pet;

        $this->notifications->sendNotification(
            $pet->user,
            NotificationType::MEDICATION_REMINDER,
            "Hora do remédio de {$pet->name}",
            implode(', ', array_filter([$medication->name, $medication->dosage], filled(...))),
            [
                'pet_id' => $pet->id,
                'medication_id' => $medication->id,
                'scheduled_at' => $scheduledAt->toIso8601ZuluString(),
            ],
            FrontendRoute::tutorPetMedications($pet->id),
        );
    }
}
