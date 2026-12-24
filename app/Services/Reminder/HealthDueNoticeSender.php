<?php

namespace App\Services\Reminder;

use App\DataTransferObjects\HealthDueNotice;
use App\Enums\ReminderType;
use App\Models\Reminder;
use App\Services\Notification\NotificationService;
use App\Support\BusinessClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Entrega um `HealthDueNotice` no máximo uma vez: a linha em `reminders` é gravada ANTES do
 * envio e serve de trava. Uma falha no meio do envio não gera repetição no dia seguinte.
 */
final class HealthDueNoticeSender
{
    private const TITLE_MAX_LENGTH = 255;

    public function __construct(private readonly NotificationService $notifications) {}

    public function sendOnce(HealthDueNotice $notice): bool
    {
        if ($this->alreadySent($notice)) {
            return false;
        }

        $reminder = $this->record($notice);

        $this->notifications->sendNotification(
            $notice->pet->user,
            $notice->type->notificationType(),
            $reminder->title,
            $reminder->description,
            ['reminder_id' => $reminder->id, 'pet_id' => $notice->pet->id],
            $notice->type->actionUrl(),
            $notice->mail,
        );

        return true;
    }

    private function alreadySent(HealthDueNotice $notice): bool
    {
        return Reminder::query()
            ->where('pet_id', $notice->pet->id)
            ->where('type', $notice->type->value)
            ->whereDate('due_date', $notice->dueDate->toDateString())
            ->where('metadata->stage', $notice->stage)
            // Vermífugo é um só por pet (`latestPerPet`): pet + data já identificam o aviso.
            ->when($notice->type !== ReminderType::DEWORMING, fn (Builder $query) => $this->matchIdentity($query, $notice))
            ->exists();
    }

    private function matchIdentity(Builder $query, HealthDueNotice $notice): void
    {
        $query->where(function (Builder $anyKey) use ($notice): void {
            foreach ($notice->identity as $key => $value) {
                $anyKey->orWhere("metadata->{$key}", $value);
            }
        });
    }

    private function record(HealthDueNotice $notice): Reminder
    {
        return Reminder::create([
            'user_id' => $notice->pet->user_id,
            'pet_id' => $notice->pet->id,
            'type' => $notice->type->value,
            'title' => Str::limit($notice->title, self::TITLE_MAX_LENGTH, ''),
            'description' => $notice->description,
            'due_date' => $notice->dueDate,
            'reminder_date' => BusinessClock::today(),
            'status' => 'sent',
            'sent_at' => now(),
            'metadata' => [
                ...$notice->identity,
                'stage' => $notice->stage,
                'due_date' => $notice->dueDate->toDateString(),
            ],
        ]);
    }
}
