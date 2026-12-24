<?php

namespace App\Contracts;

use App\DataTransferObjects\Payment\GatewayPaymentSnapshot;
use App\Enums\PaymentMethod;

interface PaymentGatewayInterface
{
    public function isConfigured(): bool;

    /**
     * @param  array{email: string, first_name: string, last_name: string, identification: ?array{type: string, number: string}, address: ?array<string, string>}  $payerData
     * @param  array{description?: string, external_reference?: string, expires_at?: \Carbon\CarbonInterface}  $metadata
     * @return array{success: bool, payment_id?: string, status?: string, qr_code?: ?string, qr_code_base64?: ?string, ticket_url?: ?string, expires_at?: ?\Carbon\CarbonInterface, response?: array<string, mixed>, error?: string}
     */
    public function createPayment(
        float $amount,
        PaymentMethod $method,
        array $payerData,
        ?int $installments = 1,
        ?array $metadata = []
    ): array;

    /** `null` quando o gateway não respondeu ou devolveu um status desconhecido: não é um estado. */
    public function fetchPayment(string $paymentId): ?GatewayPaymentSnapshot;

    /** `true` só quando o gateway confirma que a cobrança ficou cancelada. */
    public function cancelPayment(string $paymentId): bool;

    public function refundPayment(string $paymentId, ?float $amount = null): bool;

    /** `$dataId` é o `data.id` da URL da notificação; `$requestId`, o cabeçalho `x-request-id`. */
    public function verifyWebhookSignature(string $signature, ?string $dataId, ?string $requestId): bool;

    /** @return array{payment_id: ?string, event_type: ?string} */
    public function parseWebhookPayload(array $payload): array;
}
