<?php

namespace App\Services\Payment;

use Illuminate\Support\Facades\Log;

/**
 * Cabeçalho `Stripe-Signature: t=...,v1=...` (https://docs.stripe.com/webhooks): o `v1` é o
 * HMAC-SHA256 de `<t>.<corpo cru>`. Pode vir mais de um `v1` durante a troca do segredo.
 *
 * Sem segredo configurado nada é aceito.
 */
final class StripeWebhookSignature
{
    private const TOLERANCE_SECONDS = 300;

    /** Valor de exemplo do `.env.example`: é público, então não vale como segredo. */
    private const PLACEHOLDER_PREFIX = 'whsec_your_';

    public function isValid(string $header, string $payload): bool
    {
        $secret = (string) config('services.stripe.webhook_secret');

        if ($secret === '' || str_starts_with($secret, self::PLACEHOLDER_PREFIX)) {
            Log::error('Stripe: webhook recusado, segredo não configurado (STRIPE_WEBHOOK_SECRET)');

            return false;
        }

        [$timestamp, $signatures] = $this->parse($header);

        if (! ctype_digit($timestamp) || abs(now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

        return array_filter($signatures, static fn (string $signature): bool => hash_equals($expected, $signature)) !== [];
    }

    /** @return array{0: string, 1: list<string>} */
    private function parse(string $header): array
    {
        $timestamp = '';
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            match ($key) {
                't' => $timestamp = $value,
                'v1' => $signatures[] = $value,
                default => null,
            };
        }

        return [$timestamp, $signatures];
    }
}
