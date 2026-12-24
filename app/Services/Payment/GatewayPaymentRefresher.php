<?php

namespace App\Services\Payment;

use App\Contracts\PaymentGatewayInterface;
use App\DataTransferObjects\Payment\GatewayPaymentSnapshot;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Support\Money\Money;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Traz o status do gateway para um `Payment`, uma vez só: a linha é travada, a mudança só anda para
 * a frente, e aviso repetido não executa `$onChange` de novo.
 */
final class GatewayPaymentRefresher
{
    public function __construct(private readonly PaymentGatewayInterface $gateway) {}

    /**
     * @param  Closure(Payment, PaymentStatus): void  $onChange  roda na mesma transação do novo status
     * @return bool `false` quando o gateway não respondeu — vale tentar de novo
     */
    public function refresh(Payment $payment, Closure $onChange): bool
    {
        if ($payment->gateway_payment_id === null) {
            return true;
        }

        $snapshot = $this->gateway->fetchPayment($payment->gateway_payment_id);

        if ($snapshot === null) {
            return false;
        }

        if ($this->matches($payment, $snapshot)) {
            DB::transaction(fn () => $this->apply($payment, $snapshot->status, $onChange));
            $payment->refresh();
        }

        return true;
    }

    private function apply(Payment $payment, PaymentStatus $status, Closure $onChange): void
    {
        $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

        if (! PaymentStatus::from($locked->status)->canMoveTo($status)) {
            return;
        }

        $locked->update([
            'status' => $status->value,
            'paid_at' => $status === PaymentStatus::PAID ? ($locked->paid_at ?? now()) : $locked->paid_at,
        ]);

        $onChange($locked, $status);
    }

    /** A cobrança consultada tem que ser a nossa: mesmo valor e mesma referência, quando informados. */
    private function matches(Payment $payment, GatewayPaymentSnapshot $snapshot): bool
    {
        $sameAmount = $snapshot->amount === null || Money::of($snapshot->amount)->isEqualTo($payment->amount);
        $sameReference = $snapshot->externalReference === null
            || $snapshot->externalReference === $this->expectedReference($payment);

        if ($sameAmount && $sameReference) {
            return true;
        }

        Log::error('Cobrança do gateway não corresponde ao pagamento registrado', [
            'payment_id' => $payment->id,
            'gateway_payment_id' => $payment->gateway_payment_id,
            'expected_amount' => (string) $payment->amount,
            'gateway_amount' => $snapshot->amount,
            'gateway_reference' => $snapshot->externalReference,
        ]);

        return false;
    }

    private function expectedReference(Payment $payment): string
    {
        return $payment->purpose === PaymentPurpose::DEPOSIT->value
            ? "appointment-deposit-{$payment->appointment_id}"
            : "invoice-{$payment->invoice_id}";
    }
}
