<?php

namespace App\Http\Controllers\Api;

use App\Contracts\PaymentGatewayInterface;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessPaymentWebhook;
use App\Models\PaymentWebhook;
use App\Services\Payment\StripeWebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly StripeWebhookSignature $stripeSignature,
    ) {}

    public function stripe(Request $request): JsonResponse
    {
        if (! $this->stripeSignature->isValid((string) $request->header('Stripe-Signature'), $request->getContent())) {
            Log::warning('Stripe: webhook com assinatura ausente ou inválida');

            return response()->json(['error' => 'Invalid signature'], 400);
        }

        $eventData = $request->json()->all();

        $webhook = PaymentWebhook::create([
            'gateway' => 'stripe',
            'event_type' => $eventData['type'] ?? 'unknown',
            'gateway_payment_id' => $eventData['data']['object']['id'] ?? null,
            'payload' => $eventData,
        ]);

        ProcessPaymentWebhook::dispatch($webhook->id);

        return response()->json(['success' => true]);
    }

    /**
     * O corpo não decide nada: só diz qual pagamento reconsultar no gateway
     * (`GatewayPaymentSynchronizer`).
     */
    public function mercadopago(Request $request): JsonResponse
    {
        // O PHP troca o ponto de `?data.id=` por `_`.
        $signedId = $this->stringOrNull($request->query('data_id'));

        if (! $this->gateway->verifyWebhookSignature((string) $request->header('x-signature'), $signedId, $request->header('x-request-id'))) {
            Log::warning('Mercado Pago: webhook com assinatura ausente ou inválida', ['gateway_payment_id' => $signedId]);

            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $payload = $request->all();
        $parsed = $this->gateway->parseWebhookPayload($payload);

        $webhook = PaymentWebhook::create([
            'gateway' => 'mercadopago',
            'event_type' => $parsed['event_type'] ?? 'unknown',
            // O id da URL é o que a assinatura cobre.
            'gateway_payment_id' => $signedId ?? $parsed['payment_id'],
            'payload' => $payload,
        ]);

        Log::info('Mercado Pago: webhook recebido', [
            'webhook_id' => $webhook->id,
            'event_type' => $webhook->event_type,
            'gateway_payment_id' => $webhook->gateway_payment_id,
        ]);

        ProcessPaymentWebhook::dispatch($webhook->id);

        return response()->json(['success' => true]);
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
