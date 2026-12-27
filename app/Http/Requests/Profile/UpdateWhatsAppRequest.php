<?php

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;

/** WhatsApp público: DDD + número, só dígitos. Vazio tira o botão da página. */
class UpdateWhatsAppRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $digits = preg_replace('/\D/', '', (string) $this->input('whatsapp_number'));

        // Colado da agenda do celular vem com o 55 do país; o DDD 55 (RS) tem no máximo 11 dígitos.
        if (strlen($digits) > 11 && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }

        $this->merge(['whatsapp_number' => $digits === '' ? null : $digits]);
    }

    /**
     * Fixo (10 dígitos) vale: o WhatsApp Business aceita.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['whatsapp_number' => ['present', 'nullable', 'string', 'regex:/^[1-9]{2}(9\d{8}|[2-5]\d{7})$/']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['whatsapp_number.regex' => 'Informe o DDD e o número, por exemplo (11) 91234-5678.'];
    }
}
