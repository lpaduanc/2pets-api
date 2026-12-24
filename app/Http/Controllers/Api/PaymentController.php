<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\CreatePaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\Payment\GatewayPaymentSynchronizer;
use App\Services\Payment\InvoiceCheckoutService;
use App\Services\Payment\PaymentRefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PaymentController extends Controller
{
    public function __construct(
        private readonly InvoiceCheckoutService $checkout,
        private readonly GatewayPaymentSynchronizer $synchronizer,
        private readonly PaymentRefundService $refunds,
    ) {}

    /** 201 com cobrança nova; 200 quando devolve a que já estava em aberto, igual. */
    public function create(CreatePaymentRequest $request): JsonResponse
    {
        $invoice = Invoice::findOrFail($request->validated('invoice_id'));

        abort_unless($invoice->client_id === $request->user()->id, 403, 'Esta fatura não é sua.');

        $payment = $this->checkout->checkout(
            $invoice,
            $request->user(),
            PaymentMethod::from($request->validated('payment_method')),
        );

        return (new PaymentResource($payment))
            ->additional(['message' => $payment->wasRecentlyCreated ? 'Cobrança gerada.' : 'Esta cobrança já estava aberta.'])
            ->response()
            ->setStatusCode($payment->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, int $id): PaymentResource
    {
        $payment = Payment::where('user_id', $request->user()->id)->findOrFail($id);

        $this->synchronizer->syncIfOpen($payment);

        return new PaymentResource($payment);
    }

    public function validateCoupon(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:20',
        ]);

        $coupon = Coupon::where('code', strtoupper($validated['code']))->first();

        if (! $coupon || ! $coupon->isValid()) {
            return response()->json([
                'valid' => false,
                'message' => 'Cupom inválido ou expirado',
            ]);
        }

        return response()->json([
            'valid' => true,
            'code' => $coupon->code,
            'discount_type' => $coupon->discount_type,
            'discount_value' => (float) $coupon->discount_value,
            'discount_amount' => $coupon->discount_type === 'fixed'
                ? (float) $coupon->discount_value
                : null,
        ]);
    }

    /** Quem pode: `PaymentPolicy::refund`. */
    public function refund(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01']]);
        $payment = Payment::with(['invoice', 'appointment'])->findOrFail($id);
        Gate::forUser($request->user())->authorize('refund', $payment);

        $this->refunds->refund($payment, isset($validated['amount']) ? (float) $validated['amount'] : null);

        return response()->json(['message' => 'Pagamento reembolsado.']);
    }
}
