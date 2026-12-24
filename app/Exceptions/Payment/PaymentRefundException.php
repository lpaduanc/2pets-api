<?php

namespace App\Exceptions\Payment;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class PaymentRefundException extends RuntimeException
{
    public static function notPaid(): self
    {
        return new self('Só um pagamento confirmado pode ser reembolsado.');
    }

    public static function notFromGateway(): self
    {
        return new self('Este pagamento foi recebido fora da plataforma. Devolva o valor diretamente ao cliente.');
    }

    public static function partialNotSupported(): self
    {
        return new self('O reembolso precisa ser do valor total do pagamento.');
    }

    public static function gatewayRefused(): self
    {
        return new self('Não foi possível reembolsar agora. Tente de novo em alguns minutos.');
    }

    public function report(): bool
    {
        return false;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
