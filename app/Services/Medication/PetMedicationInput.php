<?php

namespace App\Services\Medication;

use App\Models\PetMedication;
use App\Support\BusinessClock;
use App\Support\Medication\DoseSchedule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Regras dos campos de lembrete de uma medicação gravada em `/pets/{pet}/health/medications`.
 *
 * Quem recebe os avisos é o tutor, então só ele decide sobre eles. O veterinário edita o resto da
 * medicação e pode reenviar estes campos sem mudança (o formulário manda tudo).
 */
final class PetMedicationInput
{
    private const REMINDER_FIELDS = ['dose_interval_hours', 'first_dose_time', 'reminders_enabled'];

    private const REQUIRED_FOR_REMINDERS = [
        'dose_interval_hours' => 'Informe o intervalo entre as doses para ativar os lembretes.',
        'first_dose_time' => 'Informe o horário da primeira dose para ativar os lembretes.',
        'start_date' => 'Informe a data de início para ativar os lembretes.',
    ];

    /** @return array<string, list<mixed>> */
    public static function reminderRules(): array
    {
        return [
            'dose_interval_hours' => ['nullable', 'integer', Rule::in(DoseSchedule::ALLOWED_INTERVAL_HOURS)],
            'first_dose_time' => ['nullable', 'string', 'date_format:H:i'],
            'reminders_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        $interval = 'Escolha um intervalo de '.implode(', ', DoseSchedule::ALLOWED_INTERVAL_HOURS).' horas.';

        return [
            'dose_interval_hours.integer' => $interval,
            'dose_interval_hours.in' => $interval,
            'first_dose_time.string' => 'Informe o horário no formato HH:MM.',
            'first_dose_time.date_format' => 'Informe o horário no formato HH:MM.',
            'reminders_enabled.boolean' => 'Informe se os lembretes estão ligados ou desligados.',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function forCreate(array $data, bool $isOwner): array
    {
        $this->validateReminders(new PetMedication, $data, $isOwner);

        return $this->withoutNulls([
            ...$data,
            'dosage' => $data['dosage'] ?? '',
            'frequency' => $data['frequency'] ?? '',
            // Mesmo padrão do cadastro do pet (`PetReportedHistorySync`): a coluna é obrigatória.
            'start_date' => $data['start_date'] ?? BusinessClock::todayString(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function forUpdate(PetMedication $medication, array $data, bool $isOwner): array
    {
        $this->validateReminders($medication, $data, $isOwner);

        if (array_key_exists('start_date', $data) && $data['start_date'] === null) {
            throw ValidationException::withMessages(['start_date' => 'Informe a data de início.']);
        }

        return $this->withoutNulls($data);
    }

    /** @param  array<string, mixed>  $data */
    private function validateReminders(PetMedication $current, array $data, bool $isOwner): void
    {
        $result = (clone $current)->fill($data);
        $errors = [
            ...($isOwner ? [] : $this->changedByVet($current, $result)),
            ...($result->reminders_enabled ? $this->missingForReminders($result) : []),
        ];

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<string, string> */
    private function changedByVet(PetMedication $current, PetMedication $result): array
    {
        $errors = [];

        foreach (self::REMINDER_FIELDS as $field) {
            // Medicação nova: `reminders_enabled` nulo e `false` são o mesmo "desligado".
            if (($current->{$field} ?: null) !== ($result->{$field} ?: null)) {
                $errors[$field] = 'Só o tutor do pet pode alterar os lembretes desta medicação.';
            }
        }

        return $errors;
    }

    /** @return array<string, string> */
    private function missingForReminders(PetMedication $result): array
    {
        return array_filter(
            self::REQUIRED_FOR_REMINDERS,
            fn (string $field): bool => $result->{$field} === null,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Campo apagado no formulário chega como `null`, e estas colunas não aceitam nulo.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutNulls(array $data): array
    {
        foreach (['dosage', 'frequency'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] ??= '';
            }
        }

        if (array_key_exists('active', $data) && $data['active'] === null) {
            unset($data['active']);
        }

        return $data;
    }
}
