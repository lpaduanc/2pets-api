<?php

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Models\ScheduledNotification;
use App\Services\Appointment\AppointmentReminderSender;
use App\Services\Notification\NotificationService;
use Illuminate\Console\Command;

class SendScheduledNotifications extends Command
{
    protected $signature = 'notifications:send';

    protected $description = 'Send scheduled notifications';

    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly AppointmentReminderSender $reminders,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('Processing scheduled notifications...');

        $this->sendAppointmentReminders();
        $this->sendQueuedNotifications();

        $this->info('Scheduled notifications processed.');

        return Command::SUCCESS;
    }

    private function sendAppointmentReminders(): void
    {
        $dayBefore = $this->reminders->send(NotificationType::APPOINTMENT_REMINDER_24H, 24);
        $hoursBefore = $this->reminders->send(NotificationType::APPOINTMENT_REMINDER_2H, 2);

        $this->info("Sent {$dayBefore} 24h reminders and {$hoursBefore} 2h reminders");
    }

    private function sendQueuedNotifications(): void
    {
        $notifications = ScheduledNotification::where('scheduled_for', '<=', now())
            ->where('sent', false)
            ->with('user')
            ->get();

        foreach ($notifications as $notification) {
            try {
                $type = NotificationType::from($notification->notification_type);
                $data = $notification->data;

                $this->notificationService->sendNotification(
                    $notification->user,
                    $type,
                    $data['title'] ?? '',
                    $data['body'] ?? '',
                    $data['extra'] ?? []
                );

                $notification->update([
                    'sent' => true,
                    'sent_at' => now(),
                ]);
            } catch (\Exception $e) {
                $this->error("Failed to send notification {$notification->id}: {$e->getMessage()}");
            }
        }

        $this->info("Sent {$notifications->count()} queued notifications");
    }
}
