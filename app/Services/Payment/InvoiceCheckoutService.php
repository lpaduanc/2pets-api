<?php

namespace App\Services\Payment;

use App\Contracts\PaymentGatewayInterface;
use App\DataTransferObjects\Payment\PayerProfile;
use App\Enums\OnlinePaymentBlock;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Exceptions\Payment\OnlinePaymentException;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** O tutor paga a fatura pelo app. O valor é sempre o saldo calculado aqui, nunca vem do pedido. */
final class InvoiceCheckoutService
{
    /** O Mercado Pago exige no mínimo 30 minutos. */
    private const PIX_EXPIRATION_MINUTES = 60;

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly OnlinePaymentOptions $options,
        private readonly GatewayChargeCanceller $canceller,
        private readonly InvoiceSettlementService $settlement,
        private readonly InvoicePaymentLock $lock,
    ) {}

    /** Devolve a cobrança em aberto igual, se houver; senão cria uma (`wasRecentlyCreated`). */
    public function checkout(Invoice $invoice, User $payer, PaymentMethod $method): Payment
    {
        $profile = PayerProfile::fromUser($payer);

        return $this->lock->run($invoice, function () use ($invoice, $payer, $profile, $method): Payment {
            $invoice = $this->payableInvoice($invoice, $profile, $method);
            $reusable = $this->findReusable($invoice, $method);
            $this->closeCharges($invoice, $reusable);

            // Fechar uma cobrança pode revelar que ela já tinha sido paga: o saldo é relido.
            $invoice = $this->payableInvoice($invoice, $profile, $method);

            if ($reusable !== null && $this->chargesBalanceOf($reusable, $invoice)) {
                return $reusable;
            }

            $this->closeCharges($invoice, null);

            return $this->charge($invoice, $payer, $profile, $method);
        });
    }

    private function payableInvoice(Invoice $invoice, PayerProfile $payer, PaymentMethod $method): Invoice
    {
        $invoice = $invoice->fresh(['appointment', 'payments']) ?? throw OnlinePaymentException::because(OnlinePaymentBlock::NOT_PAYABLE);
        $block = $this->options->blockFor($invoice);

        if ($block !== null) {
            throw OnlinePaymentException::because($block);
        }

        match (true) {
            $method === PaymentMethod::PIX => null,
            $method !== PaymentMethod::BOLETO => throw OnlinePaymentException::cardUnavailable(),
            ! $payer->canPayBoleto() => throw OnlinePaymentException::boletoNeedsPayerData(),
            default => null,
        };

        return $invoice;
    }

    private function findReusable(Invoice $invoice, PaymentMethod $method): ?Payment
    {
        return Payment::query()
            ->where('invoice_id', $invoice->id)
            ->where('purpose', PaymentPurpose::SETTLEMENT->value)
            ->whereNotNull('gateway_payment_id')
            ->whereIn('status', PaymentStatus::openValues())
            ->where('method', $method->value)
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->get()
            ->first(fn (Payment $payment): bool => $this->chargesBalanceOf($payment, $invoice));
    }

    private function chargesBalanceOf(Payment $payment, Invoice $invoice): bool
    {
        return Money::of($payment->amount)->isEqualTo($invoice->balanceDue());
    }

    /** Duas cobranças pagáveis da mesma conta permitiriam pagar duas vezes. */
    private function closeCharges(Invoice $invoice, ?Payment $except): void
    {
        if (! $this->canceller->closeOpenCharges($invoice, $except)) {
            throw OnlinePaymentException::because(OnlinePaymentBlock::GATEWAY_ERROR);
        }
    }

    private function charge(Invoice $invoice, User $payer, PayerProfile $profile, PaymentMethod $method): Payment
    {
        $amount = Money::of($invoice->balanceDue());
        $result = $this->gateway->createPayment($amount->toFloat(), $method, $profile->toArray(), 1, [
            'description' => 'Fatura '.($invoice->invoice_number ?? $invoice->id),
            // A conferência do pagamento (`GatewayPaymentRefresher`) depende deste formato.
            'external_reference' => "invoice-{$invoice->id}",
            'expires_at' => $this->expirationFor($method),
        ]);

        $status = PaymentStatus::tryFrom((string) ($result['status'] ?? ''));

        if (! $result['success'] || $status === null || ! ($status->isOpen() || $status->isPaid())) {
            throw OnlinePaymentException::because(OnlinePaymentBlock::GATEWAY_ERROR);
        }

        return DB::transaction(fn (): Payment => $this->store($invoice, $payer, $method, $amount, $status, $result));
    }

    /** @param  array<string, mixed>  $result */
    private function store(Invoice $invoice, User $payer, PaymentMethod $method, Money $amount, PaymentStatus $status, array $result): Payment
    {
        $payment = Payment::create([
            'invoice_id' => $invoice->id,
            'user_id' => $payer->id,
            'gateway' => 'mercadopago',
            'gateway_payment_id' => $result['payment_id'],
            'purpose' => PaymentPurpose::SETTLEMENT->value,
            'method' => $method->value,
            'amount' => $amount->toString(),
            'status' => $status->value,
            'installments' => 1,
            'paid_at' => $status->isPaid() ? now() : null,
            'expires_at' => $result['expires_at'] ?? null,
            'gateway_response' => $result['response'] ?? null,
            'metadata' => [
                'qr_code' => $result['qr_code'] ?? null,
                'qr_code_base64' => $result['qr_code_base64'] ?? null,
                'ticket_url' => $result['ticket_url'] ?? null,
            ],
        ]);

        $this->settlement->applyGatewayStatus($payment, $status);

        return $payment;
    }

    /** Boleto fica com o vencimento padrão do Mercado Pago, devolvido na resposta. */
    private function expirationFor(PaymentMethod $method): ?CarbonInterface
    {
        return $method === PaymentMethod::PIX ? now()->addMinutes(self::PIX_EXPIRATION_MINUTES) : null;
    }
}
