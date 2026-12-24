<?php

namespace App\Services\Reminder;

use App\Enums\NotificationType;
use App\Enums\ServiceCategory;
use App\Models\Appointment;
use App\Models\Pet;
use App\Models\Reminder;
use App\Notifications\Support\FrontendRoute;
use App\Services\Notification\NotificationService;
use App\Support\Appointment\RebookingTarget;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * "Está chegando a hora do próximo banho": lembra o tutor no ritmo que ELE já segue, com o
 * link de agendar de novo pronto.
 *
 * O intervalo é a mediana entre os últimos banhos concluídos (a mediana ignora a viagem de
 * dois meses que distorceria a média); com um banho só, `DEFAULT_INTERVAL_DAYS`. Um aviso por
 * banho: o `Reminder` gravado com o id do agendamento é a trava contra repetição.
 */
final class GroomingReminderService
{
    public const REMINDER_TYPE = 'grooming';

    private const DEFAULT_INTERVAL_DAYS = 30;

    private const MIN_INTERVAL_DAYS = 7;

    private const MAX_INTERVAL_DAYS = 90;

    private const NOTICE_DAYS = 3;

    /** Últimos banhos que definem o ritmo: hábito antigo não deve pesar no atual. */
    private const HISTORY_SIZE = 5;

    private const COMPLETED = 'completed';

    private const UPCOMING_STATUSES = ['pending', 'scheduled', 'confirmed'];

    public function __construct(private readonly NotificationService $notifications) {}

    /** @return int quantos tutores foram avisados */
    public function sendDue(): int
    {
        $sent = 0;

        $this->candidatePets()->chunkById(200, function (Collection $pets) use (&$sent): void {
            foreach ($pets as $pet) {
                $sent += $this->remind($pet) ? 1 : 0;
            }
        });

        return $sent;
    }

    private function candidatePets(): Builder
    {
        $today = BusinessClock::today();

        return Pet::query()
            ->with('user')
            ->whereIn('id', Appointment::query()
                ->select('pet_id')
                ->where('type', ServiceCategory::GROOMING->value)
                ->where('status', self::COMPLETED)
                ->where('appointment_date', '>=', $today->subDays(self::MAX_INTERVAL_DAYS)))
            ->whereNotIn('id', Appointment::query()
                ->select('pet_id')
                ->whereNotNull('pet_id')
                ->where('type', ServiceCategory::GROOMING->value)
                ->whereIn('status', self::UPCOMING_STATUSES)
                ->where('appointment_date', '>=', $today));
    }

    private function remind(Pet $pet): bool
    {
        $history = $this->completedGroomings($pet);
        $last = $history->first();
        $dueDate = $this->dayOf($last)->addDays($this->intervalDays($history));

        if (! $this->isTimeToRemind($dueDate) || $this->alreadyReminded($pet, $last) || $pet->user === null) {
            return false;
        }

        $this->notify($pet, $last, $this->recordReminder($pet, $last, $dueDate));

        return true;
    }

    /** @return Collection<int, Appointment> do mais recente para o mais antigo */
    private function completedGroomings(Pet $pet): Collection
    {
        return Appointment::query()
            ->with(['service', 'organization.owner', 'professional'])
            ->where('pet_id', $pet->id)
            ->where('type', ServiceCategory::GROOMING->value)
            ->where('status', self::COMPLETED)
            ->orderByDesc('appointment_date')
            ->limit(self::HISTORY_SIZE)
            ->get();
    }

    /** @param  Collection<int, Appointment>  $history */
    private function intervalDays(Collection $history): int
    {
        $gaps = $history->sliding(2)
            ->map(fn (Collection $pair): int => (int) $this->dayOf($pair->last())->diffInDays($this->dayOf($pair->first())))
            // Banho e tosa no mesmo dia são dois agendamentos, não um ritmo de zero dias.
            ->filter(fn (int $days): bool => $days > 0);

        $interval = (int) round($gaps->median() ?? self::DEFAULT_INTERVAL_DAYS);

        return max(self::MIN_INTERVAL_DAYS, min(self::MAX_INTERVAL_DAYS, $interval));
    }

    /** Janela, não um dia exato: se o comando falhar num dia, o aviso sai no seguinte. */
    private function isTimeToRemind(CarbonImmutable $dueDate): bool
    {
        $today = BusinessClock::today();

        return $today->gte($dueDate->subDays(self::NOTICE_DAYS)) && $today->lte($dueDate);
    }

    private function alreadyReminded(Pet $pet, Appointment $last): bool
    {
        return Reminder::query()
            ->where('pet_id', $pet->id)
            ->where('type', self::REMINDER_TYPE)
            ->where('metadata->appointment_id', $last->id)
            ->exists();
    }

    private function recordReminder(Pet $pet, Appointment $last, CarbonImmutable $dueDate): Reminder
    {
        return Reminder::create([
            'user_id' => $pet->user_id,
            'pet_id' => $pet->id,
            'type' => self::REMINDER_TYPE,
            'title' => "Próximo banho: {$pet->name}",
            'description' => "O último banho foi em {$this->dayOf($last)->format('d/m')}. Quer agendar o próximo?",
            'due_date' => $dueDate,
            'reminder_date' => BusinessClock::today(),
            'status' => 'sent',
            'sent_at' => now(),
            'metadata' => ['appointment_id' => $last->id],
        ]);
    }

    private function notify(Pet $pet, Appointment $last, Reminder $reminder): void
    {
        $target = RebookingTarget::for($last);

        $this->notifications->sendNotification(
            $pet->user,
            NotificationType::GROOMING_DUE,
            $reminder->title,
            $reminder->description,
            ['reminder_id' => $reminder->id, 'pet_id' => $pet->id],
            $target === null ? FrontendRoute::TUTOR_APPOINTMENTS : FrontendRoute::tutorRebooking($target),
        );
    }

    private function dayOf(Appointment $appointment): CarbonImmutable
    {
        return CarbonImmutable::parse($appointment->appointment_date)->startOfDay();
    }
}
