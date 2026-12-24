<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Pagamento para quem paga. `gateway_response` fica de fora: tem documento e dados internos. */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'status' => $this->status,
            'amount' => (float) $this->amount,
            'method' => $this->method,
            'qr_code' => $this->metadata['qr_code'] ?? null,
            'qr_code_base64' => $this->metadata['qr_code_base64'] ?? null,
            'ticket_url' => $this->metadata['ticket_url'] ?? null,
            'expires_at' => $this->expires_at?->toISOString(),
            'paid_at' => $this->paid_at?->toISOString(),
        ];
    }
}
