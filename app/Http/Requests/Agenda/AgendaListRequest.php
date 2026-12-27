<?php

namespace App\Http\Requests\Agenda;

use App\Enums\AppointmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** `GET professional/agenda/list` — a lista paginada da agenda. */
class AgendaListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'order' => ['nullable', Rule::in(['asc', 'desc'])],
            'professional_ids' => ['nullable', 'array', 'max:100'],
            'professional_ids.*' => ['integer'],
            'services' => ['nullable', 'array', 'max:100'],
            'services.*' => ['string', 'max:255'],
            'status' => ['nullable', Rule::enum(AppointmentStatus::class)],
            'recurring' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
