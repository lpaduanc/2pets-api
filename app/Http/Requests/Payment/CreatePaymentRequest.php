<?php

namespace App\Http\Requests\Payment;

use App\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Só a fatura e a forma. O valor é o saldo calculado no servidor, e dado de cartão não é aceito
 * nem ignorado em silêncio: cartão responde `method_unavailable` no checkout.
 */
class CreatePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'invoice_id' => ['required', 'integer', 'exists:invoices,id'],
            'payment_method' => ['required', Rule::in([
                PaymentMethod::PIX->value,
                PaymentMethod::BOLETO->value,
                PaymentMethod::CREDIT_CARD->value,
                PaymentMethod::DEBIT_CARD->value,
            ])],
            'coupon_code' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'invoice_id.required' => 'Informe a fatura que será paga.',
            'invoice_id.exists' => 'Fatura não encontrada.',
            'payment_method.required' => 'Escolha a forma de pagamento.',
            'payment_method.in' => 'Forma de pagamento inválida.',
            'coupon_code.prohibited' => 'O cupom não se aplica a fatura de profissional.',
        ];
    }

    /** @return array<string, array{description: string}> */
    public function bodyParameters(): array
    {
        return [
            'invoice_id' => ['description' => 'ID da fatura que está sendo paga.'],
            'payment_method' => ['description' => 'Método: pix ou boleto. Cartão ainda responde 422.'],
        ];
    }
}
