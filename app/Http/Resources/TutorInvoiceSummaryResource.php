<?php

namespace App\Http\Resources;

use App\Services\Payment\OnlinePaymentOptions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A fatura dentro do agendamento, para o tutor decidir se paga. */
class TutorInvoiceSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_number' => $this->invoice_number,
            'status' => $this->status,
            'is_overdue' => $this->resource->isOverdue(),
            'total' => (float) $this->total,
            'amount_paid' => $this->resource->amountPaid(),
            'balance_due' => $this->resource->balanceDue(),
            'online_payment' => app(OnlinePaymentOptions::class)->describe($this->resource, $request->user()),
        ];
    }
}
