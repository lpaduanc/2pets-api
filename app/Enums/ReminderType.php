<?php

namespace App\Enums;

use App\Notifications\Support\FrontendRoute;

/** Tipos gravados em `reminders.type` e `reminder_preferences.type`. */
enum ReminderType: string
{
    case VACCINATION = 'vaccination';
    case DEWORMING = 'deworming';
    case MEDICATION = 'medication';
    case CHECKUP = 'checkup';
    case GROOMING = 'grooming';

    public function notificationType(): NotificationType
    {
        return match ($this) {
            self::VACCINATION => NotificationType::VACCINATION_DUE,
            self::DEWORMING => NotificationType::DEWORMING_REMINDER,
            self::GROOMING => NotificationType::GROOMING_DUE,
            // Nada cria `checkup` hoje; um tipo próprio seria um botão sem efeito nas preferências.
            self::MEDICATION, self::CHECKUP => NotificationType::MEDICATION_REMINDER,
        };
    }

    public function actionUrl(): string
    {
        return $this === self::GROOMING ? FrontendRoute::TUTOR_APPOINTMENTS : FrontendRoute::TUTOR_HEALTH;
    }
}
