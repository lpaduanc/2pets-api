<?php

namespace App\Services\Payment;

use App\Contracts\PaymentGatewayInterface;
use App\Enums\PaymentStatus;
use App\Exceptions\Payment\PaymentRefundException;
use App\Models\Payment;
use App\Support\Money\Money;
use Illuminate\Support\Facades\DB;

/** Devolve pelo gateway um pagamento que entrou por ele. */
final class PaymentRefundService
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly InvoiceSettlementService $settlement,
    ) {}

    public function refund(Payment $payment, ?float $amount = null): void
    {
        $this->assertRefundable($payment, $amount);

        if (! $this->gateway->refundPayment($payment->gateway_payment_id)) {
            throw PaymentRefundException::gatewayRefused();
        }

        DB::transaction(function () use ($payment): void {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            // O webhook do próprio reembolso pode ter chegado antes.
            if ($locked->status !== PaymentStatus::PAID->value) {
                return;
            }

            $locked->update(['status' => PaymentStatus::REFUNDED->value]);
            $this->settlement->reflectRefund($locked);
        });
    }

    /**
     * Reembolso parcial é recusado: `payments` não guarda quanto foi devolvido, e a linha inteira
     * viraria `refunded` por alguns reais.
     */
    private function assertRefundable(Payment $payment, ?float $amount): void
    {
        match (true) {
            $payment->status !== PaymentStatus::PAID->value => throw PaymentRefundException::notPaid(),
            $payment->gateway_payment_id === null => throw PaymentRefundException::notFromGateway(),
            $amount !== null && ! Money::of($amount)->isEqualTo($payment->amount) => throw PaymentRefundException::partialNotSupported(),
            default => null,
        };
    }
}
