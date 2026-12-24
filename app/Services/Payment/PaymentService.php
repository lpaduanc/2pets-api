<?php

namespace App\Services\Payment;

use App\Enums\PaymentChannel;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Exceptions\Invoice\CreditResolutionRequiredException;
use App\Exceptions\Invoice\InconsistentInvoicePaymentStateException;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\Commercial\InvoicePaymentCashRecorder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Acerto final recebido fora da plataforma. O pagamento pelo app é `InvoiceCheckoutService`. */
final class PaymentService
{
    public function __construct(
        private readonly InvoicePaymentCashRecorder $cashRecorder,
        private readonly InvoiceSettlementService $settlement,
        private readonly GatewayChargeCanceller $chargeCanceller,
        private readonly InvoicePaymentLock $lock,
    ) {}

    /**
     * `POST /invoices/{id}/mark-as-paid` — declaração auditável do profissional (dinheiro,
     * PIX direto), nunca autodeclarada pelo tutor (`InvoicePolicy::receivePayment` já
     * garantiu isso antes de chegar aqui). Um Pix ou boleto ainda aberto é cancelado no gateway
     * antes; a linha dele continua, com o id do gateway, e o recebimento manual é outra linha:
     * sobrescrevê-la faria um Pix pago depois sumir.
     *
     * Contrato docs/atendimento-veterinario/11-internacao-no-fluxo-de-faturamento.md
     * §3-bis.3: o valor do acerto final é `balanceDue()`, não `Invoice.total` — para fatura
     * sem adiantamento os dois são idênticos (comportamento de hoje, sem mudança); para
     * internação com adiantamento, é o que falta depois do que já foi recebido. Sobra
     * (`creditBalance() > 0`) exige `credit_resolution` declarado — nunca devolução
     * automática (o 2pets não custodiou o adiantamento, ele é sempre `manual_offline`).
     */
    public function markInvoiceAsPaidManually(
        Invoice $invoice,
        User $recordedBy,
        PaymentMethod $method,
        Carbon $paidAt,
        ?string $notes,
        ?string $creditResolution = null,
    ): Invoice {
        return $this->lock->run($invoice, function () use ($invoice, $recordedBy, $method, $paidAt, $notes, $creditResolution): Invoice {
            // Recusa o que já dá para recusar antes de mexer no gateway.
            $this->assertCanSettle($invoice->refresh(), $creditResolution);
            $this->chargeCanceller->closeOpenCharges($invoice);

            return DB::transaction(function () use ($invoice, $recordedBy, $method, $paidAt, $notes, $creditResolution): Invoice {
                $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
                // De novo: a cobrança que se tentou cancelar pode ter sido paga.
                $this->assertCanSettle($locked, $creditResolution);

                return $this->settleManually($locked, $recordedBy, $method, $paidAt, array_filter([
                    'notes' => $notes,
                    'recorded_by' => $recordedBy->id,
                    'credit_resolution' => $creditResolution,
                ], fn (mixed $value): bool => $value !== null));
            });
        });
    }

    /** @param  array<string, mixed>  $metadata */
    private function settleManually(Invoice $invoice, User $recordedBy, PaymentMethod $method, Carbon $paidAt, array $metadata): Invoice
    {
        $payment = Payment::create([
            'invoice_id' => $invoice->id,
            'user_id' => $invoice->client_id,
            'gateway' => 'manual',
            'purpose' => PaymentPurpose::SETTLEMENT->value,
            'method' => $method->value,
            'amount' => $invoice->balanceDue(),
            'status' => PaymentStatus::PAID->value,
            'paid_at' => $paidAt,
            'metadata' => $metadata,
        ]);

        $this->settlement->markAsPaid($invoice, $payment, PaymentChannel::MANUAL_OFFLINE);

        // Recebimento no balcão entra no caixa aberto de quem recebeu (doc
        // gap-simplesvet/01). Sem caixa aberto, nada muda neste fluxo.
        $this->cashRecorder->record($payment, $recordedBy);

        return $invoice;
    }

    private function assertCanSettle(Invoice $invoice, ?string $creditResolution): void
    {
        if ($this->hasPaidPayment($invoice)) {
            throw InconsistentInvoicePaymentStateException::alreadyHasPaidPayment($invoice);
        }

        $this->assertCreditResolutionProvidedIfNeeded($invoice, $creditResolution);
    }

    private function assertCreditResolutionProvidedIfNeeded(Invoice $invoice, ?string $creditResolution): void
    {
        if ($invoice->creditBalance() > 0.0 && $creditResolution === null) {
            throw CreditResolutionRequiredException::forInvoice($invoice);
        }
    }

    /**
     * Contrato §3-bis.2: a trava de duplicidade passa a checar "já existe um ACERTO FINAL
     * pago", não mais "qualquer `Payment` pago" — um adiantamento pago não bloqueia o
     * acerto final que vem depois dele. Para fatura sem adiantamento (100% dos casos fora
     * de internação), as duas perguntas têm sempre a mesma resposta.
     */
    private function hasPaidPayment(Invoice $invoice): bool
    {
        return Payment::where('invoice_id', $invoice->id)
            ->where('status', PaymentStatus::PAID->value)
            ->where('purpose', PaymentPurpose::SETTLEMENT->value)
            ->exists();
    }
}
