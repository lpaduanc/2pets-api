<?php

namespace App\Services\Payment;

use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\Appointment\AppointmentDepositService;
use Illuminate\Support\Facades\Cache;

/** Porta única para atualizar um pagamento pelo gateway: webhook, tela do tutor e cancelamento. */
final class GatewayPaymentSynchronizer
{
    private const POLL_INTERVAL_SECONDS = 10;

    public function __construct(
        private readonly GatewayPaymentRefresher $refresher,
        private readonly InvoiceSettlementService $settlement,
        private readonly AppointmentDepositService $deposits,
    ) {}

    /** `false` quando o gateway não respondeu. */
    public function sync(Payment $payment): bool
    {
        if ($payment->purpose === PaymentPurpose::DEPOSIT->value) {
            return $this->deposits->syncStatusFromGateway($payment);
        }

        return $this->refresher->refresh($payment, $this->settlement->applyGatewayStatus(...));
    }

    /**
     * O app consulta o pagamento a cada poucos segundos enquanto mostra o Pix; o gateway é
     * consultado no máximo uma vez por intervalo, para não depender só do webhook.
     */
    public function syncIfOpen(Payment $payment): void
    {
        if ($payment->gateway_payment_id === null || ! PaymentStatus::from($payment->status)->isOpen()) {
            return;
        }

        if (Cache::add("payment-sync:{$payment->id}", true, self::POLL_INTERVAL_SECONDS)) {
            $this->sync($payment);
        }
    }
}
