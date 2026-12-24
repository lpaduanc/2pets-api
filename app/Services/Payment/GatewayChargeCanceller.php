<?php

namespace App\Services\Payment;

use App\Contracts\PaymentGatewayInterface;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Fecha no gateway as cobranças da fatura ainda pagáveis, antes de o valor ser recebido por outro
 * caminho. A linha do `Payment` fica, com o id do gateway: se o tutor pagar mesmo assim, o dinheiro
 * é encontrado.
 */
final class GatewayChargeCanceller
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly GatewayPaymentSynchronizer $synchronizer,
    ) {}

    /** `false` quando sobrou cobrança que pode ser paga. */
    public function closeOpenCharges(Invoice $invoice, ?Payment $except = null): bool
    {
        $stillOpen = $this->openCharges($invoice, $except)->reject(fn (Payment $charge): bool => $this->close($charge));

        $stillOpen->each(fn (Payment $charge) => Log::warning('Cobrança online continua aberta no gateway', [
            'payment_id' => $charge->id,
            'gateway_payment_id' => $charge->gateway_payment_id,
            'invoice_id' => $invoice->id,
        ]));

        return $stillOpen->isEmpty();
    }

    private function close(Payment $charge): bool
    {
        if ($this->gateway->cancelPayment($charge->gateway_payment_id)) {
            Payment::query()->whereKey($charge->id)
                ->whereIn('status', PaymentStatus::openValues())
                ->update(['status' => PaymentStatus::CANCELLED->value]);

            return true;
        }

        // Recusa costuma ser porque a cobrança já foi paga ou já venceu: vale o que o gateway disser.
        $this->synchronizer->sync($charge);

        return ! PaymentStatus::from($charge->refresh()->status)->isOpen();
    }

    /**
     * Inclui o sinal ainda não pago do mesmo agendamento: com a conta fechada, ele seria pago à toa.
     *
     * @return Collection<int, Payment>
     */
    private function openCharges(Invoice $invoice, ?Payment $except): Collection
    {
        return Payment::query()
            ->whereNotNull('gateway_payment_id')
            ->whereIn('status', PaymentStatus::openValues())
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->where(fn (Builder $query) => $query
                ->where('invoice_id', $invoice->id)
                ->when($invoice->appointment_id !== null, fn (Builder $deposit) => $deposit->orWhere(
                    fn (Builder $own) => $own->where('appointment_id', $invoice->appointment_id)
                        ->where('purpose', PaymentPurpose::DEPOSIT->value),
                )))
            ->get();
    }
}
