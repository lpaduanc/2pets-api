<?php

namespace App\Services\Reminder;

use App\Enums\NotificationType;
use App\Enums\ReminderType;
use App\Models\Pet;
use App\Models\PetMedication;
use App\Models\Reminder;
use App\Models\ReminderPreference;
use App\Notifications\Support\FrontendRoute;
use App\Services\Notification\NotificationService;
use App\Support\BusinessClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

final class HealthReminderService
{
    public function __construct(
        private readonly NotificationService $notificationService
    ) {}

    public function createCheckupReminder(Pet $pet): Reminder
    {
        $user = $pet->user;
        $preference = $this->getUserPreference($user->id, 'checkup');

        $dueDate = now()->addYear();
        $reminderDate = $dueDate->copy()->subDays($preference->days_before);

        return Reminder::create([
            'user_id' => $user->id,
            'pet_id' => $pet->id,
            'type' => 'checkup',
            'title' => 'Checkup Anual',
            'description' => "Está na hora do checkup anual de {$pet->name}.",
            'due_date' => $dueDate,
            'reminder_date' => $reminderDate,
        ]);
    }

    /**
     * Envia os lembretes do dia e os adiados cujo prazo acabou.
     *
     * @return int quantos avisos saíram
     */
    public function sendDue(): int
    {
        return $this->dueReminders()
            ->groupBy(fn (Reminder $reminder): string => $this->noticeKey($reminder))
            ->filter(fn (Collection $sameNotice): bool => $this->sendSafely($sameNotice))
            ->count();
    }

    public function sendReminder(Reminder $reminder): void
    {
        if ($reminder->isSent()) {
            return;
        }

        $type = ReminderType::tryFrom($reminder->type);

        $this->notificationService->sendNotification(
            $reminder->user,
            $type?->notificationType() ?? NotificationType::MEDICATION_REMINDER,
            $reminder->title,
            $reminder->description,
            [
                'reminder_id' => $reminder->id,
                'pet_id' => $reminder->pet_id,
                'type' => $reminder->type,
                'due_date' => $reminder->due_date->toDateString(),
            ],
            $type?->actionUrl() ?? FrontendRoute::TUTOR_HEALTH,
        );

        $reminder->markAsSent();
    }

    /**
     * Pendente com vencimento passado não sai: a dose perdida não volta. O adiado sai mesmo
     * vencido, porque foi o tutor quem pediu para ser lembrado depois.
     *
     * @return Collection<int, Reminder>
     */
    private function dueReminders(): Collection
    {
        $today = BusinessClock::todayString();

        return Reminder::query()
            ->where(fn (Builder $due) => $due
                ->where(fn (Builder $pending) => $pending
                    ->where('status', 'pending')
                    ->whereDate('reminder_date', '<=', $today)
                    ->whereDate('due_date', '>=', $today)
                    ->whereNotExists($this->medicationsWithDoseReminders()))
                ->orWhere(fn (Builder $snoozed) => $snoozed
                    ->where('status', 'snoozed')
                    ->where('snoozed_until', '<=', now())))
            ->whereHas('pet')
            ->whereHas('user', fn (Builder $user) => $user->whereNull('deactivated_at'))
            ->with('user')
            ->orderBy('id')
            ->get();
    }

    /**
     * O item da receita que o tutor acompanha dose a dose (`reminders:medication-doses`) não gera
     * também o aviso diário. Vale mesmo com a medicação já encerrada: não há mais o que administrar.
     */
    private function medicationsWithDoseReminders(): Builder
    {
        return PetMedication::query()
            ->selectRaw('1')
            ->where('reminders_enabled', true)
            ->whereRaw("pet_medications.prescription_item_id::text = reminders.metadata->>'prescription_item_id'");
    }

    /** A prescrição grava um lembrete por dose, mas o comando é diário: um aviso por item. */
    private function noticeKey(Reminder $reminder): string
    {
        $itemId = $reminder->metadata['prescription_item_id'] ?? null;

        return $itemId === null ? "reminder:{$reminder->id}" : "prescription_item:{$itemId}";
    }

    /** @param  Collection<int, Reminder>  $sameNotice */
    private function sendSafely(Collection $sameNotice): bool
    {
        try {
            $this->sendReminder($sameNotice->first());
            $sameNotice->skip(1)->each->markAsSent();

            return true;
        } catch (Throwable $exception) {
            Log::error('Reminder delivery failed', [
                'reminder_id' => $sameNotice->first()->id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    public function getPendingReminders(int $userId): Collection
    {
        return Reminder::where('user_id', $userId)
            ->whereIn('status', ['pending', 'snoozed'])
            ->where(function ($query) {
                $query->where('reminder_date', '<=', now())
                    ->orWhere(function ($q) {
                        $q->where('status', 'snoozed')
                            ->where('snoozed_until', '<=', now());
                    });
            })
            ->with('pet')
            ->orderBy('due_date')
            ->get();
    }

    private function getUserPreference(int $userId, string $type): ReminderPreference
    {
        return ReminderPreference::firstOrCreate(
            ['user_id' => $userId, 'type' => $type],
            ['days_before' => 7]
        );
    }
}
