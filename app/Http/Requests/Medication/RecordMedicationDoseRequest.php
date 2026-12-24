<?php

namespace App\Http\Requests\Medication;

use App\Enums\DoseStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /me/medication-doses — a medicação de outro tutor responde 404 no service, não aqui. */
class RecordMedicationDoseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user();
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'medication_id' => ['required', 'integer'],
            'scheduled_at' => ['required', 'string', 'date'],
            'status' => ['required', Rule::enum(DoseStatus::class)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'medication_id.*' => 'Informe a medicação.',
            'scheduled_at.*' => 'Informe a data e a hora da dose.',
            'status.*' => 'Informe se a dose foi dada, pulada ou está pendente.',
        ];
    }

    public function medicationId(): int
    {
        return (int) $this->validated('medication_id');
    }

    public function scheduledAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->validated('scheduled_at'))->utc()->startOfSecond();
    }

    public function status(): DoseStatus
    {
        return DoseStatus::from($this->validated('status'));
    }
}
