<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VaccineReminderNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $petName,
        private readonly string $vaccineName,
        private readonly int $daysUntil,
        private readonly string $dueDate
    ) {}

    /**
     * Só e-mail: o aviso in-app e o push saem por `NotificationService::sendNotification()`,
     * que recebe esta classe em `$mail`. Declarar `database` aqui duplicaria os dois.
     */
    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Vacina de {$this->petName} vence em {$this->timeLeft()} - 2pets")
            ->view('emails.vaccine-reminder', [
                'petName' => $this->petName,
                'vaccineName' => $this->vaccineName,
                'timeLeft' => $this->timeLeft(),
                'dueDate' => $this->dueDate,
            ]);
    }

    private function timeLeft(): string
    {
        return $this->daysUntil === 1 ? '1 dia' : "{$this->daysUntil} dias";
    }
}
