<?php

namespace App\Services\Finance;

use App\Enums\FinancialEntryStatus;
use App\Models\FinancialEntry;
use App\Models\Invoice;
use App\Models\Payment;
use App\Support\BusinessClock;
use App\Support\Money\Money;

/**
 * Pagamento de fatura devolvido → estorno da receita lançada pelo `InvoiceFinancialEntryRecorder`.
 *
 * Mesma regra do `SaleRevenueReversalRecorder`: lançamento negativo na MESMA categoria, com
 * competência e caixa na data do estorno, sem reescrever o mês em que a receita entrou.
 *
 * Só sai a parte que deixou de estar coberta pelos pagamentos restantes: devolver um Pix duplicado
 * não mexe na receita, e devolver só o sinal tira só o sinal.
 */
final class InvoiceRefundFinancialEntryRecorder
{
    public const REFERENCE_TYPE = 'invoice_refund';

    public function record(Invoice $invoice, Payment $refunded, Money $stillPaid): void
    {
        $entries = FinancialEntry::query()
            ->whereIn('reference_type', [InvoiceFinancialEntryRecorder::REFERENCE_TYPE, self::REFERENCE_TYPE])
            ->where('reference_id', $invoice->id)
            ->where('status', '!=', FinancialEntryStatus::CANCELLED->value)
            ->orderBy('id')
            ->get();

        $template = $entries->firstWhere('reference_type', InvoiceFinancialEntryRecorder::REFERENCE_TYPE);
        $uncovered = Money::sum($entries->pluck('net_amount'))->minus($stillPaid);

        if ($template === null || ! $uncovered->isPositive()) {
            return;
        }

        $amount = $uncovered->isGreaterThan($refunded->amount) ? Money::of($refunded->amount) : $uncovered;

        $this->store($template, $amount->negated()->toString());
    }

    private function store(FinancialEntry $template, string $negated): void
    {
        $today = BusinessClock::todayString();

        FinancialEntry::create([
            'organization_id' => $template->organization_id,
            'professional_id' => $template->professional_id,
            'financial_category_id' => $template->financial_category_id,
            'account_id' => $template->account_id,
            'payment_method_id' => $template->payment_method_id,
            'description' => 'Reembolso — '.$template->description,
            'nature' => $template->nature,
            'due_date' => $today,
            'accrual_date' => $today,
            'amount' => $negated,
            'net_amount' => $negated,
            'paid_at' => now(),
            'paid_amount' => $negated,
            'status' => FinancialEntryStatus::PAID,
            'reference_type' => self::REFERENCE_TYPE,
            'reference_id' => $template->reference_id,
            'created_by' => $template->created_by,
        ]);
    }
}
