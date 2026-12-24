<?php

namespace App\DataTransferObjects;

use App\Enums\ReminderType;
use App\Models\Pet;
use App\Models\PetDeworming;
use App\Models\Vaccination;
use App\Notifications\DewormingReminderNotification;
use App\Notifications\VaccineOverdueNotification;
use App\Notifications\VaccineReminderNotification;
use App\Support\BusinessClock;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Um aviso de saúde com data (vacina ou vermífugo) pronto para sair.
 *
 * A descrição usa a data, nunca "em N dias": ela fica gravada no `Reminder` e volta a ser
 * enviada se o tutor adiar o lembrete.
 */
final readonly class HealthDueNotice
{
    public const STAGE_UPCOMING = 'upcoming';

    public const STAGE_DUE_DAY = 'due_day';

    /**
     * @param  array<string, int|string>  $identity  metadados que identificam o registro; basta um
     *                                               coincidir para o aviso ser considerado repetido
     */
    private function __construct(
        public Pet $pet,
        public ReminderType $type,
        public string $stage,
        public string $title,
        public string $description,
        public CarbonInterface $dueDate,
        public Notification $mail,
        public array $identity,
    ) {}

    public static function forVaccination(Vaccination $vaccination): self
    {
        $isDueDay = $vaccination->next_dose_date->isSameDay(BusinessClock::today());

        return $isDueDay ? self::vaccineDueDay($vaccination) : self::vaccineUpcoming($vaccination);
    }

    public static function forDeworming(PetDeworming $deworming): self
    {
        $petName = $deworming->pet->name;
        $dueDate = $deworming->next_date->format('d/m/Y');

        return new self(
            pet: $deworming->pet,
            type: ReminderType::DEWORMING,
            stage: self::STAGE_UPCOMING,
            title: "Vermífugo de {$petName}",
            description: "O vermífugo está próximo! Data prevista: {$dueDate}.",
            dueDate: $deworming->next_date,
            mail: new DewormingReminderNotification($petName, $dueDate),
            identity: ['deworming_id' => $deworming->id],
        );
    }

    private static function vaccineUpcoming(Vaccination $vaccination): self
    {
        $petName = $vaccination->pet->name;
        $dueDate = $vaccination->next_dose_date->format('d/m/Y');
        $daysUntil = (int) BusinessClock::today()->diffInDays($vaccination->next_dose_date);

        return new self(
            pet: $vaccination->pet,
            type: ReminderType::VACCINATION,
            stage: self::STAGE_UPCOMING,
            title: "Vacina de {$petName} vencendo!",
            description: "A vacina {$vaccination->vaccine_name} vence em {$dueDate}.",
            dueDate: $vaccination->next_dose_date,
            mail: new VaccineReminderNotification($petName, $vaccination->vaccine_name, $daysUntil, $dueDate),
            identity: self::vaccineIdentity($vaccination),
        );
    }

    private static function vaccineDueDay(Vaccination $vaccination): self
    {
        $petName = $vaccination->pet->name;
        $dueDate = $vaccination->next_dose_date->format('d/m/Y');

        return new self(
            pet: $vaccination->pet,
            type: ReminderType::VACCINATION,
            stage: self::STAGE_DUE_DAY,
            title: "URGENTE: Vacina de {$petName} vencida!",
            description: "A vacina {$vaccination->vaccine_name} está vencida desde {$dueDate}.",
            dueDate: $vaccination->next_dose_date,
            mail: new VaccineOverdueNotification($petName, $vaccination->vaccine_name, $dueDate),
            identity: self::vaccineIdentity($vaccination),
        );
    }

    /**
     * O nome entra junto do id porque a mesma dose pode estar gravada em duas linhas (o PUT do
     * pet duplicava o histórico) e o tutor não deve receber dois avisos por ela.
     *
     * @return array{vaccination_id: int, vaccine_key: string}
     */
    private static function vaccineIdentity(Vaccination $vaccination): array
    {
        return [
            'vaccination_id' => $vaccination->id,
            'vaccine_key' => Str::lower(trim($vaccination->vaccine_name)),
        ];
    }
}
