<?php

namespace App\Services\Payment;

use App\Contracts\PaymentGatewayInterface;
use App\DataTransferObjects\Payment\GatewayPaymentSnapshot;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class MercadoPagoService implements PaymentGatewayInterface
{
    private const API_URL = 'https://api.mercadopago.com/v1';

    private const TIMEOUT_SECONDS = 15;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly MercadoPagoPayload $payload,
        private readonly MercadoPagoWebhookSignature $webhookSignature,
    ) {}

    public function isConfigured(): bool
    {
        return $this->accessToken() !== '';
    }

    public function createPayment(
        float $amount,
        PaymentMethod $method,
        array $payerData,
        ?int $installments = 1,
        ?array $metadata = []
    ): array {
        if (! $this->isConfigured()) {
            return ['success' => false, 'error' => 'not_configured'];
        }

        $body = $this->payload->build($amount, $method, $payerData, $metadata ?? []);
        $data = $this->send('criar cobrança', fn (): Response => $this->writeRequest()->post(self::API_URL.'/payments', $body));

        if (! isset($data['id'])) {
            return ['success' => false, 'error' => 'gateway_error'];
        }

        $transaction = $data['point_of_interaction']['transaction_data'] ?? [];

        return [
            'success' => true,
            'payment_id' => (string) $data['id'],
            'status' => ($this->mapStatus($data['status'] ?? null) ?? PaymentStatus::PENDING)->value,
            'qr_code' => $transaction['qr_code'] ?? null,
            'qr_code_base64' => $transaction['qr_code_base64'] ?? null,
            // Pix: página do QR Code. Boleto: página do boleto, em outro campo da resposta.
            'ticket_url' => $transaction['ticket_url'] ?? $data['transaction_details']['external_resource_url'] ?? null,
            'expires_at' => isset($data['date_of_expiration'])
                ? CarbonImmutable::parse($data['date_of_expiration'])->setTimezone(config('app.timezone'))
                : ($metadata['expires_at'] ?? null),
            'response' => $data,
        ];
    }

    public function fetchPayment(string $paymentId): ?GatewayPaymentSnapshot
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $data = $this->send('consultar cobrança', fn (): Response => $this->request()->get($this->paymentUrl($paymentId)));
        $status = $this->mapStatus($data['status'] ?? null);

        if ($status === null) {
            return null;
        }

        return new GatewayPaymentSnapshot(
            $status,
            isset($data['transaction_amount']) ? (string) $data['transaction_amount'] : null,
            $data['external_reference'] ?? null,
        );
    }

    public function cancelPayment(string $paymentId): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        $data = $this->send('cancelar cobrança', fn (): Response => $this->writeRequest()
            ->put($this->paymentUrl($paymentId), ['status' => 'cancelled']));

        return ($data['status'] ?? null) === 'cancelled';
    }

    public function refundPayment(string $paymentId, ?float $amount = null): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        // Objeto, e não lista: `[]` viraria um corpo JSON inválido para "reembolso total".
        $body = $amount === null ? new \stdClass : ['amount' => $amount];

        return $this->send('reembolsar', fn (): Response => $this->writeRequest()
            ->withBody((string) json_encode($body))
            ->post($this->paymentUrl($paymentId).'/refunds')) !== null;
    }

    public function verifyWebhookSignature(string $signature, ?string $dataId, ?string $requestId): bool
    {
        return $this->webhookSignature->isValid($signature, $dataId, $requestId);
    }

    public function parseWebhookPayload(array $payload): array
    {
        $paymentId = data_get($payload, 'data.id');

        return [
            'payment_id' => is_scalar($paymentId) ? (string) $paymentId : null,
            'event_type' => is_string($payload['type'] ?? null) ? $payload['type'] : null,
        ];
    }

    /**
     * Resposta do gateway, ou `null` se ele recusou ou não respondeu. O log leva só status e
     * código do erro: a resposta inteira tem documento e e-mail do pagador.
     *
     * @param  callable(): Response  $call
     * @return array<string, mixed>|null
     */
    private function send(string $action, callable $call): ?array
    {
        try {
            $response = $call();
        } catch (Throwable $exception) {
            Log::error("Mercado Pago: sem resposta ao {$action}", ['error' => $exception->getMessage()]);

            return null;
        }

        if ($response->successful()) {
            return $response->json() ?? [];
        }

        Log::error("Mercado Pago: recusa ao {$action}", [
            'status' => $response->status(),
            'message' => $response->json('message'),
            'cause' => $response->json('cause.*.code'),
        ]);

        return null;
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->accessToken())
            ->acceptJson()
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::TIMEOUT_SECONDS);
    }

    /** Toda escrita leva uma chave nova: o reaproveitamento de cobrança é decidido por nós. */
    private function writeRequest(): PendingRequest
    {
        return $this->request()->withHeaders(['X-Idempotency-Key' => (string) Str::uuid()]);
    }

    private function paymentUrl(string $paymentId): string
    {
        return self::API_URL.'/payments/'.rawurlencode($paymentId);
    }

    private function accessToken(): string
    {
        return (string) config('services.mercadopago.access_token');
    }

    private function mapStatus(?string $status): ?PaymentStatus
    {
        return match ($status) {
            'approved' => PaymentStatus::PAID,
            'pending' => PaymentStatus::PENDING,
            'in_process', 'authorized', 'in_mediation' => PaymentStatus::PROCESSING,
            'rejected' => PaymentStatus::FAILED,
            'cancelled' => PaymentStatus::CANCELLED,
            'refunded', 'charged_back' => PaymentStatus::REFUNDED,
            default => null,
        };
    }
}
