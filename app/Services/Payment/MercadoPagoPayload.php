<?php

namespace App\Services\Payment;

use App\Enums\PaymentMethod;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/** Corpo de `POST /v1/payments` do Mercado Pago. */
final class MercadoPagoPayload
{
    /** O fuso vai no texto: o Mercado Pago recusa data sem milissegundos ou sem deslocamento. */
    private const DATE_FORMAT = 'Y-m-d\TH:i:s.vP';

    private const PRIVATE_HOST_SUFFIXES = ['localhost', '.local', '.test', '.internal'];

    /**
     * @param  array<string, mixed>  $payer
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function build(float $amount, PaymentMethod $method, array $payer, array $metadata): array
    {
        return array_filter([
            'transaction_amount' => $amount,
            'description' => $metadata['description'] ?? 'Pagamento 2Pets',
            'payment_method_id' => $this->paymentMethodId($method),
            'external_reference' => $metadata['external_reference'] ?? null,
            'date_of_expiration' => $this->formatDate($metadata['expires_at'] ?? null),
            'notification_url' => $this->notificationUrl(),
            'payer' => $this->payer($method, $payer),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $payer
     * @return array<string, mixed>
     */
    private function payer(PaymentMethod $method, array $payer): array
    {
        return array_filter([
            'email' => $payer['email'],
            'first_name' => $payer['first_name'] ?? null,
            'last_name' => $payer['last_name'] ?? null,
            'identification' => $payer['identification'] ?? null,
            'address' => $method === PaymentMethod::BOLETO ? ($payer['address'] ?? null) : null,
        ]);
    }

    /** Cartão exige o token gerado no aparelho pelo SDK do Mercado Pago, ainda não integrado. */
    private function paymentMethodId(PaymentMethod $method): string
    {
        return match ($method) {
            PaymentMethod::PIX => 'pix',
            PaymentMethod::BOLETO => 'bolbradesco',
            default => throw new InvalidArgumentException("Método sem cobrança pelo gateway: {$method->value}"),
        };
    }

    private function formatDate(?CarbonInterface $date): ?string
    {
        return $date === null
            ? null
            : CarbonImmutable::instance($date)->setTimezone(BusinessClock::timezone())->format(self::DATE_FORMAT);
    }

    /** O Mercado Pago recusa a cobrança inteira se a URL não for alcançável pela internet. */
    private function notificationUrl(): ?string
    {
        $baseUrl = rtrim((string) config('app.url'), '/');

        if (! $this->isPublicHttps($baseUrl)) {
            return null;
        }

        // `source_news=webhooks`: sem isto chega também o IPN antigo, que não é assinado.
        return $baseUrl.'/api/webhooks/mercadopago?source_news=webhooks';
    }

    private function isPublicHttps(string $url): bool
    {
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));

        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! str_contains($host, '.')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return ! collect(self::PRIVATE_HOST_SUFFIXES)->contains(fn (string $suffix): bool => str_ends_with($host, $suffix));
    }
}
