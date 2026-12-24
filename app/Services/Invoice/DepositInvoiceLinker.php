<?php

namespace App\Services\Invoice;

use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\Payment\InvoiceSettlementService;

/**
 * Abate o sinal pago da fatura do atendimento. O sinal é cobrado antes de a fatura existir, então o
 * vínculo (`payments.invoice_id`) nasce no que acontecer por último: a fatura ou o pagamento. Daí em
 * diante ele conta em `amountPaid()`/`balanceDue()` como o adiantamento da internação.
 *
 * Quem chama segura a trava da linha do agendamento: sem ela, os dois caminhos simultâneos não
 * enxergariam um ao outro e o sinal ficaria sem abater.
 */
final class DepositInvoiceLinker
{
    public function __construct(private readonly InvoiceSettlementService $settlement) {}

    public function link(Appointment $appointment): void
    {
        $invoice = Invoice::query()->where('appointment_id', $appointment->id)->first();

        if ($invoice === null) {
            return;
        }

        Payment::query()
            ->where('appointment_id', $appointment->id)
            ->where('purpose', PaymentPurpose::DEPOSIT->value)
            ->where('status', PaymentStatus::PAID->value)
            ->whereNull('invoice_id')
            ->get()
            ->each(fn (Payment $deposit) => $this->attach($deposit, $invoice));
    }

    private function attach(Payment $deposit, Invoice $invoice): void
    {
        if (! $invoice->isPending()) {
            $this->settlement->reportManualRefund($deposit, 'sinal pago depois de a fatura ser encerrada');

            return;
        }

        $deposit->update(['invoice_id' => $invoice->id]);
    }
}
