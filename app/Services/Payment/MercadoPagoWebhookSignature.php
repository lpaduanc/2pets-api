<?php

namespace App\Services\Payment;

use Illuminate\Support\Facades\Log;

/**
 * Cabeçalho `x-signature: ts=...,v1=...` das notificações do Mercado Pago. O `v1` é o HMAC-SHA256
 * de `id:<data.id da URL>;request-id:<x-request-id>;ts:<ts>;`, sem o par que não veio.
 */
final class MercadoPagoWebhookSignature
{
    public function isValid(string $signature, ?string $dataId, ?string $requestId): bool
    {
        $secret = (string) config('services.mercadopago.webhook_secret');

        if ($secret === '') {
            // Aceitável só porque o corpo nunca decide nada: o status é sempre reconsultado.
            Log::warning('Mercado Pago: webhook aceito sem conferir a assinatura (segredo não configurado)');

            return true;
        }

        $parts = $this->parse($signature);

        if (($parts['ts'] ?? '') === '' || ($parts['v1'] ?? '') === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $this->manifest($dataId, $requestId, $parts['ts']), $secret);

        return hash_equals($expected, $parts['v1']);
    }

    /** @return array<string, string> */
    private function parse(string $signature): array
    {
        $parts = [];

        foreach (explode(',', $signature) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parts[trim($key)] = trim($value);
        }

        return $parts;
    }

    private function manifest(?string $dataId, ?string $requestId, string $timestamp): string
    {
        $pairs = array_filter([
            'id' => mb_strtolower((string) $dataId),
            'request-id' => (string) $requestId,
            'ts' => $timestamp,
        ], static fn (string $value): bool => $value !== '');

        return implode('', array_map(
            static fn (string $key, string $value): string => "{$key}:{$value};",
            array_keys($pairs),
            $pairs,
        ));
    }
}
