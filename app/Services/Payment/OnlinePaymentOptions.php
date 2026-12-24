<?php

namespace App\Services\Payment;

use App\Contracts\PaymentGatewayInterface;
use App\DataTransferObjects\Payment\PayerProfile;
use App\Enums\AppointmentStatus;
use App\Enums\OnlinePaymentBlock;
use App\Enums\PaymentMethod;
use App\Models\Invoice;
use App\Models\User;

/** Se, e como, o tutor pode pagar uma fatura pelo app. Fonte única da leitura e do checkout. */
final class OnlinePaymentOptions
{
    public function __construct(private readonly PaymentGatewayInterface $gateway) {}

    /** @return array{available: bool, methods: list<string>, reason: ?string} */
    public function describe(Invoice $invoice, User $payer): array
    {
        $block = $this->blockFor($invoice);

        return [
            'available' => $block === null,
            'methods' => $block === null ? $this->methodsFor(PayerProfile::fromUser($payer)) : [],
            'reason' => $block?->value,
        ];
    }

    public function blockFor(Invoice $invoice): ?OnlinePaymentBlock
    {
        $invoice->loadMissing('appointment', 'payments');

        return match (true) {
            ! $invoice->isPending(), $invoice->balanceDue() <= 0.0 => OnlinePaymentBlock::NOT_PAYABLE,
            // Enquanto o atendimento corre, os itens da conta ainda mudam.
            $invoice->appointment?->status === AppointmentStatus::IN_PROGRESS->value => OnlinePaymentBlock::IN_PROGRESS,
            ! $this->gateway->isConfigured() => OnlinePaymentBlock::NOT_CONFIGURED,
            default => null,
        };
    }

    /** @return list<string> */
    private function methodsFor(PayerProfile $payer): array
    {
        return $payer->canPayBoleto()
            ? [PaymentMethod::PIX->value, PaymentMethod::BOLETO->value]
            : [PaymentMethod::PIX->value];
    }
}
