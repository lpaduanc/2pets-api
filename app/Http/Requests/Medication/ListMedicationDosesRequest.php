<?php

namespace App\Http\Requests\Medication;

use App\Support\BusinessClock;
use Illuminate\Foundation\Http\FormRequest;

/** GET /me/medication-doses — um dia da agenda, por padrão hoje. */
class ListMedicationDosesRequest extends FormRequest
{
    private const MAX_DISTANCE_DAYS = 7;

    public function authorize(): bool
    {
        return (bool) $this->user();
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $today = BusinessClock::today();

        return [
            'date' => [
                'nullable',
                'bail',
                'date_format:Y-m-d',
                'after_or_equal:'.$today->subDays(self::MAX_DISTANCE_DAYS)->toDateString(),
                'before_or_equal:'.$today->addDays(self::MAX_DISTANCE_DAYS)->toDateString(),
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'date.date_format' => 'Informe a data no formato AAAA-MM-DD.',
            'date.after_or_equal' => 'Só é possível consultar até 7 dias atrás.',
            'date.before_or_equal' => 'Só é possível consultar até 7 dias à frente.',
        ];
    }

    public function day(): string
    {
        return $this->validated('date') ?? BusinessClock::todayString();
    }
}
