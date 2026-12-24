<?php

namespace App\Services\Payment;

use App\Enums\DepositStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentChannel;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Exceptions\Invoice\InvalidInvoiceStatusTransitionException;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\Finance\InvoiceFinancialEntryRecorder;
use App\Services\Finance\InvoiceRefundFinancialEntryRecorder;
use App\Support\Money\Money;
use Illuminate\Support\Facades\Log;

/**
 * O que um pagamento confirmado (ou devolvido) faz com a fatura. Chamado dentro de transação, com
 * o `Payment` já gravado no novo status.
 */
final class InvoiceSettlementService
{
    public function __construct(
        private readonly InvoiceFinancialEntryRecorder $financialEntries,
        private readonly InvoiceRefundFinancialEntryRecorder $refundEntries,
    ) {}

    /**
     * Único ponto de escrita de "fatura foi paga" — gateway e `mark-as-paid` do balcão. Contrato
     * docs/atendimento-veterinario/09-faturamento-do-atendimento.md §6/§12.1: a coluna real é
     * `payment_date` (não `paid_at`, que não existe em `invoices`), e `payment_channel` é sempre
     * gravado explicitamente — nunca inferido.
     */
    public function markAsPaid(Invoice $invoice, Payment $payment, PaymentChannel $channel): Invoice
    {
        $current = InvoiceStatus::from($invoice->status);

        if (! $current->canTransitionTo(InvoiceStatus::PAID)) {
            throw InvalidInvoiceStatusTransitionException::notAllowed($current, InvoiceStatus::PAID);
        }

        $invoice->update([
            'status' => InvoiceStatus::PAID->value,
            'payment_date' => ($payment->paid_at ?? now())->toDateString(),
            'payment_method' => $payment->method,
            'payment_channel' => $channel->value,
        ]);

        // Perna contábil da fatura (doc 02): receita no DRE, independente do canal.
        $this->financialEntries->recordForPaidInvoice($invoice, $payment);

        return $invoice;
    }

    public function applyGatewayStatus(Payment $payment, PaymentStatus $status): void
    {
        match ($status) {
            PaymentStatus::PAID => $this->settleFromGateway($payment),
            PaymentStatus::REFUNDED => $this->reflectRefund($payment),
            default => null,
        };
    }

    /**
     * O dinheiro já entrou no gateway: o pagamento fica `paid` em qualquer caso, e a fatura só muda
     * se ainda esperava por ele. O que sobrou é devolvido à mão, a partir do log.
     */
    private function settleFromGateway(Payment $payment): void
    {
        $invoice = Invoice::query()->lockForUpdate()->find($payment->invoice_id);

        if ($invoice === null || ! $invoice->isPending()) {
            $this->reportManualRefund($payment, 'fatura já quitada, cancelada ou removida');

            return;
        }

        $amount = Money::of($payment->amount);
        $remaining = $this->remainingBefore($invoice, $payment);

        if ($amount->isLessThan($remaining)) {
            // A conta cresceu depois da cobrança: vale como recebimento parcial, e o saldo continua aberto.
            $payment->update(['purpose' => PaymentPurpose::ADVANCE->value]);
            Log::warning('Pagamento online menor que o saldo da fatura', $this->context($payment));

            return;
        }

        $this->markAsPaid($invoice, $payment, PaymentChannel::PLATFORM_GATEWAY);

        if ($amount->isGreaterThan($remaining)) {
            $this->reportManualRefund($payment, 'valor pago maior que o saldo da fatura');
        }
    }

    /**
     * A fatura só vira `refunded` se foi este pagamento que a fechou: devolver um Pix duplicado de
     * uma conta quitada no balcão, ou só o sinal, não desfaz o que continua pago.
     */
    public function reflectRefund(Payment $payment): void
    {
        $this->clearDepositStatus($payment);

        $invoice = Invoice::query()->lockForUpdate()->find($payment->invoice_id);

        if ($invoice === null) {
            return;
        }

        $stillPaid = Money::of($invoice->amountPaid());
        $this->refundEntries->record($invoice, $payment, $stillPaid);

        if (! $invoice->isPaid()) {
            return;
        }

        $isUncovered = $stillPaid->isLessThan($invoice->total);
        $closedTheInvoice = $payment->purpose === PaymentPurpose::SETTLEMENT->value || $stillPaid->isZero();

        if ($isUncovered && $closedTheInvoice) {
            $invoice->update(['status' => InvoiceStatus::REFUNDED->value]);
        }
    }

    public function reportManualRefund(Payment $payment, string $reason): void
    {
        Log::error("Pagamento online precisa de reembolso manual: {$reason}", $this->context($payment));
    }

    private function clearDepositStatus(Payment $payment): void
    {
        if ($payment->purpose === PaymentPurpose::DEPOSIT->value) {
            $payment->appointment?->update(['deposit_status' => DepositStatus::NONE->value]);
        }
    }

    private function remainingBefore(Invoice $invoice, Payment $payment): Money
    {
        $alreadyPaid = Payment::query()->where('invoice_id', $invoice->id)
            ->where('status', PaymentStatus::PAID->value)
            ->whereKeyNot($payment->id)
            ->pluck('amount');

        return Money::of($invoice->total)->minus(Money::sum($alreadyPaid))->max(Money::zero());
    }

    /** @return array<string, mixed> */
    private function context(Payment $payment): array
    {
        return [
            'payment_id' => $payment->id,
            'gateway_payment_id' => $payment->gateway_payment_id,
            'invoice_id' => $payment->invoice_id,
            'appointment_id' => $payment->appointment_id,
            'amount' => (string) $payment->amount,
        ];
    }
}
