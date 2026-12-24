<?php

namespace App\Exceptions\Payment;

use App\Enums\OnlinePaymentBlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** O tutor não pode pagar agora: 422 com `code` estável para o app e texto pronto para a tela. */
final class OnlinePaymentException extends RuntimeException
{
    private function __construct(public readonly OnlinePaymentBlock $block, ?string $message = null)
    {
        parent::__construct($message ?? $block->message());
    }

    public static function because(OnlinePaymentBlock $block): self
    {
        return new self($block);
    }

    public static function cardUnavailable(): self
    {
        return new self(OnlinePaymentBlock::METHOD_UNAVAILABLE, 'O pagamento com cartão ainda não está disponível no app. Use o Pix.');
    }

    public static function boletoNeedsPayerData(): self
    {
        return new self(
            OnlinePaymentBlock::METHOD_UNAVAILABLE,
            'Para pagar com boleto, complete o CPF e o endereço (CEP, rua, bairro, cidade e estado) no seu perfil.',
        );
    }

    public static function busy(): self
    {
        return new self(
            OnlinePaymentBlock::GATEWAY_ERROR,
            'Já existe um pagamento desta fatura sendo processado. Aguarde alguns segundos e tente de novo.',
        );
    }

    /** Resultado de negócio esperado, não incidente: não polui o log com stack trace. */
    public function report(): bool
    {
        return false;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->block->value], 422);
    }
}
