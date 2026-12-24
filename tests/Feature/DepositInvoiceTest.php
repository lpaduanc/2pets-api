<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\CashRegisterMovement;
use App\Models\FinancialEntry;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Pet;
use App\Models\Service;
use App\Models\User;
use App\Services\Finance\FinancialOverviewService;
use App\Services\Payment\GatewayPaymentSynchronizer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** O sinal pago é abatido da fatura do atendimento, aconteça antes ou depois de ela nascer. */
class DepositInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private User $vet;

    private User $tutor;

    private Appointment $appointment;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mercadopago.access_token' => 'TEST-token']);
        Http::preventStrayRequests();

        $this->vet = User::factory()->professional()->create();
        $this->tutor = User::factory()->tutor()->create();
        $service = Service::create([
            'professional_id' => $this->vet->id, 'name' => 'Consulta', 'category' => 'consultation',
            'duration' => 30, 'price' => 200, 'active' => true,
        ]);
        $this->appointment = Appointment::create([
            'professional_id' => $this->vet->id, 'client_id' => $this->tutor->id,
            'pet_id' => Pet::factory()->create(['user_id' => $this->tutor->id])->id,
            'service_id' => $service->id, 'appointment_date' => now(), 'duration' => 30,
            'type' => 'consultation', 'status' => 'confirmed', 'booking_source' => 'client',
        ]);
    }

    public function test_deposit_paid_before_the_visit_is_discounted_from_the_invoice(): void
    {
        $deposit = $this->makeDeposit(50, 'paid');
        $invoice = $this->startVisit();

        $this->assertSame($invoice->id, $deposit->fresh()->invoice_id);
        $this->assertSame([50.0, 150.0], [$invoice->amountPaid(), $invoice->balanceDue()]);
    }

    public function test_deposit_paid_after_the_invoice_exists_is_discounted_too(): void
    {
        $deposit = $this->makeDeposit(50, 'pending');
        $invoice = $this->startVisit();
        $this->assertSame(200.0, $invoice->balanceDue());

        $this->payDepositAtGateway($deposit);

        $this->assertSame(150.0, $invoice->fresh()->balanceDue());
        $this->assertSame('paid', $this->appointment->fresh()->deposit_status);
    }

    public function test_manual_settlement_receives_only_the_balance_and_revenue_is_the_whole_invoice(): void
    {
        $this->makeDeposit(50, 'paid');
        $invoice = $this->startVisit();
        $this->postJson('/api/professional/cash-registers', ['opening_amount' => 0])->assertCreated();
        $this->postJson("/api/professional/appointments/{$this->appointment->id}/close-without-finalizing")->assertOk();

        $overview = app(FinancialOverviewService::class);
        $period = [CarbonImmutable::now()->subMonth(), CarbonImmutable::now()->addMonth()];
        $this->assertSame(150.0, $overview->summary($this->vet, ...$period)['pending']['invoices']);

        $this->postJson("/api/professional/invoices/{$invoice->id}/mark-as-paid", ['method' => 'cash'])
            ->assertOk()->assertJsonPath('data.amount_paid', 200)->assertJsonPath('data.balance_due', 0);

        $this->assertEquals(150, Payment::where('purpose', 'settlement')->sole()->amount);
        $this->assertEquals(200, FinancialEntry::where('reference_type', 'invoice')->where('reference_id', $invoice->id)->sole()->amount);
        $this->assertEquals(200, $overview->summary($this->vet, ...$period)['received']['invoices']);
        // Na gaveta entra só o que foi recebido no balcão.
        $this->assertEquals(150, CashRegisterMovement::query()->where('description', 'like', 'Recebimento da conta%')->sole()->amount);
    }

    public function test_checkout_charges_only_the_balance_and_closes_an_unpaid_deposit(): void
    {
        $this->makeDeposit(50, 'paid');
        $open = $this->makeDeposit(20, 'pending', 'mp-aberto');
        $invoice = $this->startVisit();
        $this->appointment->update(['status' => 'completed']);

        Http::fake([
            '*/payments/mp-aberto' => Http::response(['status' => 'cancelled']),
            '*/payments' => Http::response(['id' => 77, 'status' => 'pending'], 201),
        ]);
        Sanctum::actingAs($this->tutor);
        $this->postJson('/api/payments', ['invoice_id' => $invoice->id, 'payment_method' => 'pix'])
            ->assertCreated()->assertJsonPath('data.amount', 150);

        $this->assertSame('cancelled', $open->fresh()->status);
    }

    /** Sinal que cobre a conta inteira: continua aberta até o profissional fechar, com acerto de R$ 0. */
    public function test_deposit_covering_the_whole_invoice_leaves_a_zero_settlement_for_the_professional(): void
    {
        $this->makeDeposit(200, 'paid');
        $invoice = $this->startVisit();
        $this->appointment->update(['status' => 'completed']);

        $this->assertSame(['pending', 0.0], [$invoice->status, $invoice->balanceDue()]);
        Sanctum::actingAs($this->tutor);
        $this->getJson("/api/invoices/{$invoice->id}")->assertJsonPath('data.online_payment.reason', 'not_payable');

        Sanctum::actingAs($this->vet);
        $this->postJson("/api/professional/invoices/{$invoice->id}/mark-as-paid", ['method' => 'pix'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertEquals(0, Payment::where('purpose', 'settlement')->sole()->amount);
        $this->assertEquals(200, FinancialEntry::where('reference_id', $invoice->id)->where('reference_type', 'invoice')->sole()->amount);
    }

    public function test_deposit_paid_after_the_invoice_was_closed_is_flagged_and_changes_nothing(): void
    {
        $deposit = $this->makeDeposit(50, 'pending');
        $invoice = $this->startVisit();
        $invoice->update(['status' => 'paid']);
        $log = Log::spy();

        $this->payDepositAtGateway($deposit);

        $this->assertSame(['paid', null], [$deposit->fresh()->status, $deposit->fresh()->invoice_id]);
        $log->shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'reembolso manual'))->once();
    }

    public function test_only_the_professional_of_the_appointment_refunds_a_deposit_without_invoice(): void
    {
        $deposit = $this->makeDeposit(50, 'paid');
        $this->appointment->update(['deposit_status' => 'paid']);
        Http::fake(['*/refunds' => Http::response(['id' => 1], 201)]);

        Sanctum::actingAs(User::factory()->professional()->create());
        $this->postJson("/api/payments/{$deposit->id}/refund")->assertForbidden();

        Sanctum::actingAs($this->vet);
        $this->postJson("/api/payments/{$deposit->id}/refund")->assertOk();
        $this->assertSame(['refunded', 'none'], [$deposit->fresh()->status, $this->appointment->fresh()->deposit_status]);
    }

    // --- agendamento do tutor sem linha de serviço ------------------------------------

    public function test_starting_a_tutor_booking_without_service_line_creates_one_item_once(): void
    {
        $invoice = $this->startVisit();
        $this->startVisit();

        $this->assertCount(1, $invoice->items);
        $this->assertEquals(200, $invoice->total);
        $this->assertSame(1, $this->appointment->services()->count());
        $this->assertSame(1, Invoice::count());
    }

    public function test_professional_appointment_without_service_line_stays_without_invoice(): void
    {
        $this->appointment->update(['booking_source' => 'professional']);
        Sanctum::actingAs($this->vet);
        $this->postJson("/api/professional/appointments/{$this->appointment->id}/start")->assertOk();

        $this->assertSame([0, 0], [Invoice::count(), $this->appointment->services()->count()]);
    }

    public function test_service_line_removed_by_the_professional_does_not_come_back(): void
    {
        $this->appointment->services()->create(['service_id' => $this->appointment->service_id, 'quantity' => 1, 'unit_price' => 200])->delete();
        Sanctum::actingAs($this->vet);
        $this->postJson("/api/professional/appointments/{$this->appointment->id}/start")->assertOk();

        $this->assertSame(0, Invoice::count());
    }

    // ----------------------------------------------------------------------------------

    private function startVisit(): Invoice
    {
        Sanctum::actingAs($this->vet);
        $this->postJson("/api/professional/appointments/{$this->appointment->id}/start")->assertOk();

        return Invoice::where('appointment_id', $this->appointment->id)->sole();
    }

    private function payDepositAtGateway(Payment $deposit): void
    {
        Http::fake(["*/payments/{$deposit->gateway_payment_id}" => Http::response([
            'status' => 'approved', 'transaction_amount' => (float) $deposit->amount,
            'external_reference' => "appointment-deposit-{$this->appointment->id}",
        ])]);

        app(GatewayPaymentSynchronizer::class)->sync($deposit);
        app(GatewayPaymentSynchronizer::class)->sync($deposit);
    }

    private function makeDeposit(float $amount, string $status, string $gatewayId = 'mp-sinal'): Payment
    {
        return Payment::create([
            'appointment_id' => $this->appointment->id, 'user_id' => $this->tutor->id, 'gateway' => 'mercadopago',
            'gateway_payment_id' => $gatewayId, 'purpose' => 'deposit', 'method' => 'pix', 'amount' => $amount,
            'status' => $status, 'paid_at' => $status === 'paid' ? now() : null,
        ]);
    }
}
