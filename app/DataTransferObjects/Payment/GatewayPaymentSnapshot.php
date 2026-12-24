<?php

namespace App\DataTransferObjects\Payment;

use App\Enums\PaymentStatus;

/** O que o gateway respondeu sobre uma cobrança. `amount`/`externalReference` nulos = não informados. */
final readonly class GatewayPaymentSnapshot
{
    public function __construct(
        public PaymentStatus $status,
        public ?string $amount = null,
        public ?string $externalReference = null,
    ) {}
}
