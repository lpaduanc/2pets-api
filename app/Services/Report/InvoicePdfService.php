<?php

namespace App\Services\Report;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\Invoice;
use App\Services\Commercial\QuoteIssuer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

final class InvoicePdfService
{
    private const RELATIONS = ['client', 'appointment.pet', 'payments'];

    public function generate(Invoice $invoice): Response
    {
        return Pdf::loadView('pdfs.invoice', $this->viewData($invoice))
            ->download("fatura-{$invoice->invoice_number}.pdf");
    }

    /** @return array<string, mixed> */
    public function viewData(Invoice $invoice): array
    {
        $invoice->loadMissing(self::RELATIONS);

        return [
            'invoice' => $invoice,
            'issuer' => $this->issuer($invoice),
            'statusLabel' => $invoice->isOverdue() ? InvoiceStatus::OVERDUE->label() : InvoiceStatus::from($invoice->status)->label(),
            'paymentMethodLabel' => PaymentMethod::tryFrom((string) $invoice->payment_method)?->label(),
            'items' => array_map($this->line(...), $invoice->items ?? []),
        ];
    }

    /**
     * Sem organização, o endereço do cadastro pode ser o da casa do profissional: não sai no PDF.
     *
     * @return array<string, ?string>
     */
    private function issuer(Invoice $invoice): array
    {
        $issuer = QuoteIssuer::for($invoice);

        return $invoice->organization_id !== null ? $issuer : [...$issuer, 'address' => null];
    }

    /**
     * Fatura antiga guarda o valor unitário em `price` e não tem `total` por item.
     *
     * @param  array<string, mixed>  $item
     * @return array{description: string, quantity: float, unit_price: float, total: float}
     */
    private function line(array $item): array
    {
        $quantity = (float) ($item['quantity'] ?? 1);
        $unitPrice = (float) ($item['unit_price'] ?? $item['price'] ?? 0);

        return [
            'description' => (string) ($item['description'] ?? '—'),
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'total' => (float) ($item['total'] ?? round($quantity * $unitPrice, 2)),
        ];
    }
}
