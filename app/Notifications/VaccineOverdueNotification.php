<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VaccineOverdueNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $petName,
        private readonly string $vaccineName,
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
            ->subject("URGENTE: Vacina de {$this->petName} vencida! - 2pets")
            ->view('emails.vaccine-overdue', [
                'petName' => $this->petName,
                'vaccineName' => $this->vaccineName,
                'dueDate' => $this->dueDate,
            ]);
    }
}
