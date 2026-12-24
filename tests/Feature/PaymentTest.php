<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\FinancialEntry;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Payment;
use App\Models\Pet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Pagamento da fatura pelo tutor. O gateway é o real, com o HTTP simulado. */
class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'segredo-de-teste';

    private User $tutor;

    private User $vet;

    private Invoice $invoice;

    /** @var array<string, array<string, mixed>|int> resposta (ou status HTTP) por "VERBO caminho" */
    private array $gateway = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'http://localhost:8000',
            'services.mercadopago.access_token' => 'TEST-token',
            'services.mercadopago.webhook_secret' => null,
        ]);

        $this->tutor = User::factory()->tutor()->create([
            'name' => 'Maria da Silva', 'cpf' => '52998224725', 'cnpj' => null,
            'zip_code' => '01310-100', 'address' => 'Avenida Paulista', 'number' => null,
            'neighborhood' => 'Bela Vista', 'city' => 'São Paulo', 'state' => 'SP',
        ]);
        $this->vet = User::factory()->professional()->create();
        $this->invoice = $this->makeInvoice();

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $key = $request->method().' '.str_replace('https://api.mercadopago.com/v1', '', $request->url());
            $answer = $this->gateway[$key] ?? null;
            $this->assertNotNull($answer, "Chamada inesperada ao gateway: {$key}");

            return is_int($answer) ? Http::response(['message' => 'segredo técnico'], $answer) : Http::response($answer, 200);
        });
        $this->gateway['POST /payments'] = $this->pixResponse(1001);
    }

    public function test_config_reads_the_documented_env_names_with_the_old_ones_as_fallback(): void
    {
        $previous = $_SERVER;

        try {
            $_SERVER['MERCADOPAGO_ACCESS_TOKEN'] = 'antigo';
            $_SERVER['MERCADO_PAGO_ACCESS_TOKEN'] = '';
            $this->assertSame('antigo', (require config_path('services.php'))['mercadopago']['access_token']);

            $_SERVER['MERCADO_PAGO_ACCESS_TOKEN'] = 'novo';
            $this->assertSame('novo', (require config_path('services.php'))['mercadopago']['access_token']);
        } finally {
            $_SERVER = $previous;
        }
    }

    // --- criar cobrança ---------------------------------------------------------------

    public function test_pix_charges_the_balance_and_returns_the_contract_shape(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $this->makePayment(['purpose' => 'advance', 'gateway' => 'manual', 'gateway_payment_id' => null, 'amount' => 50, 'status' => 'paid']);

        $response = $this->pay('pix');

        $response->assertCreated()
            ->assertJsonPath('data.amount', 100)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.qr_code', 'copia-e-cola')
            ->assertJsonPath('data.ticket_url', 'https://mp.test/pix')
            ->assertJsonPath('data.expires_at', '2026-12-24T13:00:00.000000Z')
            ->assertJsonMissingPath('data.gateway_response');

        $sent = $this->sent('POST', '/payments')[0];
        $this->assertEquals(100, $sent['transaction_amount']);
        $this->assertSame('2026-12-24T10:00:00.000-03:00', $sent['date_of_expiration']);
        $this->assertSame("invoice-{$this->invoice->id}", $sent['external_reference']);
        $this->assertSame(['type' => 'CPF', 'number' => '52998224725'], $sent['payer']['identification']);
        $this->assertSame(['Maria', 'da Silva'], [$sent['payer']['first_name'], $sent['payer']['last_name']]);
        $this->assertArrayNotHasKey('address', $sent['payer']);
        $this->assertArrayNotHasKey('notification_url', $sent->data());
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $sent->header('X-Idempotency-Key')[0]);
        $this->assertDatabaseHas('payments', ['gateway_payment_id' => '1001', 'expires_at' => '2026-12-24 13:00:00']);
    }

    public function test_payer_document_is_cnpj_or_omitted(): void
    {
        $this->tutor->update(['cpf' => null, 'cnpj' => '11222333000181']);
        $this->pay('pix')->assertCreated();
        $this->assertSame(['type' => 'CNPJ', 'number' => '11222333000181'], $this->sent('POST', '/payments')[0]['payer']['identification']);

        $this->tutor->update(['cnpj' => null]);
        $this->invoice = $this->makeInvoice();
        $this->gateway['POST /payments'] = $this->pixResponse(1002);
        $this->pay('pix')->assertCreated();
        $this->assertArrayNotHasKey('identification', $this->sent('POST', '/payments')[1]['payer']);
    }

    #[DataProvider('apiUrls')]
    public function test_notification_url_is_sent_only_for_a_public_https_api(string $url, bool $sends): void
    {
        config(['app.url' => $url]);
        $this->pay('pix')->assertCreated();

        $expected = $sends ? $url.'/api/webhooks/mercadopago?source_news=webhooks' : null;
        $this->assertSame($expected, $this->sent('POST', '/payments')[0]->data()['notification_url'] ?? null);
    }

    /** @return array<string, array{string, bool}> */
    public static function apiUrls(): array
    {
        return [
            'pública' => ['https://api.2pets.com.br', true],
            'http' => ['http://api.2pets.com.br', false],
            'localhost' => ['https://localhost', false],
            'rede interna' => ['https://192.168.0.10', false],
        ];
    }

    public function test_boleto_sends_the_address_and_returns_its_own_ticket_url(): void
    {
        $this->gateway['POST /payments'] = [
            'id' => 2001, 'status' => 'pending', 'date_of_expiration' => '2026-12-27T22:59:59.000-04:00',
            'transaction_details' => ['external_resource_url' => 'https://mp.test/boleto'],
        ];

        $this->pay('boleto')->assertCreated()
            ->assertJsonPath('data.ticket_url', 'https://mp.test/boleto')
            ->assertJsonPath('data.expires_at', '2026-12-28T02:59:59.000000Z');

        $this->assertSame([
            'zip_code' => '01310100', 'street_name' => 'Avenida Paulista', 'street_number' => 'S/N',
            'neighborhood' => 'Bela Vista', 'city' => 'São Paulo', 'federal_unit' => 'SP',
        ], $this->sent('POST', '/payments')[0]['payer']['address']);
    }

    public function test_boleto_without_address_and_cards_are_unavailable(): void
    {
        $this->tutor->update(['neighborhood' => null]);

        foreach (['boleto', 'credit_card', 'debit_card'] as $method) {
            $this->pay($method)->assertUnprocessable()->assertJsonPath('code', 'method_unavailable');
        }

        Http::assertNothingSent();
    }

    public function test_coupon_and_unknown_method_are_rejected(): void
    {
        Sanctum::actingAs($this->tutor);

        $this->postJson('/api/payments', ['invoice_id' => $this->invoice->id, 'payment_method' => 'pix', 'coupon_code' => 'DEZ'])
            ->assertUnprocessable()->assertJsonPath('message', 'O cupom não se aplica a fatura de profissional.');
        $this->pay('bitcoin')->assertUnprocessable()->assertJsonValidationErrors(['payment_method']);
        $this->postJson('/api/payments', [])->assertUnprocessable()->assertJsonValidationErrors(['invoice_id', 'payment_method']);
        Http::assertNothingSent();
    }

    public function test_only_the_client_of_the_invoice_can_pay(): void
    {
        $this->postJson('/api/payments', ['invoice_id' => $this->invoice->id, 'payment_method' => 'pix'])->assertUnauthorized();

        Sanctum::actingAs(User::factory()->tutor()->create());
        $this->postJson('/api/payments', ['invoice_id' => $this->invoice->id, 'payment_method' => 'pix'])->assertForbidden();
        Http::assertNothingSent();
    }

    #[DataProvider('unpayableStatuses')]
    public function test_only_a_pending_invoice_can_be_paid(string $status): void
    {
        $this->invoice->update(['status' => $status]);

        $this->pay('pix')->assertUnprocessable()->assertJsonPath('code', 'not_payable');
        Http::assertNothingSent();
    }

    /** @return list<array{string}> */
    public static function unpayableStatuses(): array
    {
        return [['draft'], ['paid'], ['cancelled'], ['refunded']];
    }

    public function test_in_progress_and_not_configured_have_their_own_codes(): void
    {
        $appointment = $this->makeAppointment('in_progress');
        $this->invoice->update(['appointment_id' => $appointment->id]);
        $this->pay('pix')->assertUnprocessable()->assertJsonPath('code', 'in_progress');

        $appointment->update(['status' => 'completed']);
        config(['services.mercadopago.access_token' => '']);
        $this->pay('pix')->assertUnprocessable()->assertJsonPath('code', 'not_configured');
        Http::assertNothingSent();
    }

    public function test_gateway_refusal_never_leaks_the_technical_message(): void
    {
        $this->gateway['POST /payments'] = 400;
        $response = $this->pay('pix')->assertUnprocessable()->assertJsonPath('code', 'gateway_error');
        $this->assertStringNotContainsString('técnico', (string) $response->json('message'));

        $this->gateway['POST /payments'] = ['id' => 9, 'status' => 'rejected'];
        $this->pay('pix')->assertUnprocessable()->assertJsonPath('code', 'gateway_error');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_gateway_timeout_is_a_gateway_error(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->pay('pix')->assertUnprocessable()->assertJsonPath('code', 'gateway_error');
    }

    public function test_payment_already_approved_on_creation_settles_the_invoice(): void
    {
        $this->gateway['POST /payments'] = ['status' => 'approved'] + $this->pixResponse(1001);

        $this->pay('pix')->assertCreated()->assertJsonPath('data.status', 'paid');

        $this->assertNotNull(Payment::sole()->paid_at);
        $this->assertSame(['paid', 'platform_gateway'], [$this->invoice->fresh()->status, $this->invoice->fresh()->payment_channel]);
    }

    // --- cobrança repetida ------------------------------------------------------------

    public function test_same_open_charge_is_returned_again(): void
    {
        $first = $this->pay('pix')->assertCreated()->json('data.id');

        $this->pay('pix')->assertOk()->assertJsonPath('data.id', $first);
        $this->assertCount(1, $this->sent('POST', '/payments'));
    }

    public function test_changed_amount_method_or_expired_charge_is_cancelled_before_a_new_one(): void
    {
        $this->pay('pix')->assertCreated();
        $this->gateway['PUT /payments/1001'] = ['id' => 1001, 'status' => 'cancelled'];
        $this->gateway['POST /payments'] = $this->pixResponse(1002);
        $this->invoice->update(['total' => 180]);

        $this->pay('pix')->assertCreated()->assertJsonPath('data.amount', 180);
        $this->assertSame('cancelled', Payment::where('gateway_payment_id', '1001')->value('status'));

        $this->gateway['PUT /payments/1002'] = ['id' => 1002, 'status' => 'cancelled'];
        $this->gateway['POST /payments'] = $this->pixResponse(1003);
        $this->pay('boleto')->assertCreated();
        $this->assertSame('cancelled', Payment::where('gateway_payment_id', '1002')->value('status'));

        Payment::where('gateway_payment_id', '1003')->update(['expires_at' => now()->subMinute()]);
        $this->gateway['PUT /payments/1003'] = 400;
        $this->gateway['GET /payments/1003'] = ['status' => 'cancelled'];
        $this->gateway['POST /payments'] = $this->pixResponse(1004);
        $this->pay('boleto')->assertCreated();
        $this->assertSame('cancelled', Payment::where('gateway_payment_id', '1003')->value('status'));
    }

    public function test_no_second_charge_while_the_first_cannot_be_closed(): void
    {
        $this->pay('pix')->assertCreated();
        $this->gateway['PUT /payments/1001'] = 500;
        $this->gateway['GET /payments/1001'] = 500;

        $this->pay('boleto')->assertUnprocessable()->assertJsonPath('code', 'gateway_error');
        $this->assertSame('pending', Payment::sole()->status);
    }

    public function test_switching_method_after_the_pix_was_paid_settles_instead_of_charging_again(): void
    {
        $this->pay('pix')->assertCreated();
        $this->gateway['PUT /payments/1001'] = 400;
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('approved');

        $this->pay('boleto')->assertUnprocessable()->assertJsonPath('code', 'not_payable');
        $this->assertSame('paid', $this->invoice->fresh()->status);
        $this->assertCount(1, $this->sent('POST', '/payments'));
    }

    public function test_checkout_is_refused_while_another_payment_of_the_invoice_runs(): void
    {
        Cache::lock("invoice-payment:{$this->invoice->id}", 60)->get();
        Sleep::fake(syncWithCarbon: true);

        $this->pay('pix')->assertUnprocessable()->assertJsonPath('code', 'gateway_error');
        Http::assertNothingSent();
    }

    // --- baixa e cancelamento pelo profissional ---------------------------------------

    public function test_manual_settlement_cancels_the_open_pix_and_keeps_its_row(): void
    {
        $this->pay('pix')->assertCreated();
        $this->gateway['PUT /payments/1001'] = ['status' => 'cancelled'];

        $this->markAsPaid()->assertOk()->assertJsonPath('data.amount_paid', 150)->assertJsonPath('data.online_payment', null);

        $this->assertDatabaseHas('payments', ['gateway_payment_id' => '1001', 'gateway' => 'mercadopago', 'status' => 'cancelled']);
        $this->assertDatabaseHas('payments', ['gateway' => 'manual', 'status' => 'paid', 'amount' => 150]);
    }

    public function test_manual_settlement_is_refused_when_the_pix_was_already_paid(): void
    {
        $this->pay('pix')->assertCreated();
        $this->gateway['PUT /payments/1001'] = 400;
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('approved');

        $this->markAsPaid()->assertUnprocessable();

        $this->assertSame('platform_gateway', $this->invoice->fresh()->payment_channel);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_cancelling_the_invoice_or_changing_its_total_closes_the_open_pix(): void
    {
        $this->pay('pix')->assertCreated();
        $this->gateway['PUT /payments/1001'] = ['status' => 'cancelled'];
        Sanctum::actingAs($this->vet);
        $this->postJson("/api/professional/invoices/{$this->invoice->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('cancelled', Payment::sole()->status);

        $this->invoice = $this->makeInvoice(['appointment_id' => $this->makeAppointment('completed')->id]);
        $this->gateway['POST /payments'] = $this->pixResponse(1002);
        $this->pay('pix')->assertCreated();
        $this->gateway['PUT /payments/1002'] = ['status' => 'cancelled'];
        Sanctum::actingAs($this->vet);
        $this->putJson("/api/professional/invoices/{$this->invoice->id}", ['discount' => 10])->assertOk();
        $this->assertSame('cancelled', Payment::where('gateway_payment_id', '1002')->value('status'));
    }

    // --- status vindo do gateway ------------------------------------------------------

    public function test_repeated_webhook_settles_and_records_revenue_once(): void
    {
        $this->pay('pix')->assertCreated();
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('approved');

        $this->webhook('1001')->assertOk();
        $paidAt = Payment::sole()->paid_at;
        $this->travel(5)->minutes();
        $this->webhook('1001')->assertOk();

        $this->assertSame('paid', $this->invoice->fresh()->status);
        $this->assertTrue($paidAt->equalTo(Payment::sole()->paid_at));
        $this->assertSame(1, FinancialEntry::where('reference_type', 'invoice')->where('reference_id', $this->invoice->id)->count());
    }

    public function test_status_never_goes_back_and_unknown_is_never_stored(): void
    {
        $payment = $this->makePayment(['status' => 'paid', 'paid_at' => now()]);
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('pending');
        $this->webhook('1001')->assertOk();
        $this->assertSame('paid', $payment->fresh()->status);

        $payment->update(['status' => 'pending']);
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('novidade_do_gateway');
        Sanctum::actingAs($this->tutor);
        $this->getJson("/api/payments/{$payment->id}")->assertOk()->assertJsonPath('data.status', 'pending');
    }

    public function test_approved_payment_for_a_closed_invoice_is_kept_and_flagged_for_manual_refund(): void
    {
        $log = Log::spy();

        foreach (['cancelled', 'paid'] as $index => $status) {
            $invoice = $this->makeInvoice(['status' => $status]);
            $id = (string) (3000 + $index);
            $payment = $this->makePayment(['invoice_id' => $invoice->id, 'gateway_payment_id' => $id]);
            $this->gateway["GET /payments/{$id}"] = ['status' => 'approved'];

            $this->webhook($id)->assertOk();

            $this->assertSame('paid', $payment->fresh()->status);
            $this->assertSame($status, $invoice->fresh()->status);
        }

        $log->shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'reembolso manual'))->twice();
    }

    public function test_payment_that_does_not_match_the_charge_is_ignored(): void
    {
        $payment = $this->makePayment();

        foreach ([['transaction_amount' => 1.5], ['external_reference' => 'invoice-999999']] as $different) {
            $this->gateway['GET /payments/1001'] = $different + $this->gatewayAnswer('approved');
            $this->webhook('1001')->assertOk();
        }

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $this->invoice->fresh()->status);
    }

    public function test_payment_smaller_than_a_grown_invoice_counts_as_partial(): void
    {
        $payment = $this->makePayment();
        $this->invoice->update(['total' => 200]);
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('approved');
        $this->webhook('1001')->assertOk();

        $this->assertSame(['paid', 'advance'], [$payment->fresh()->status, $payment->fresh()->purpose]);
        $this->assertSame('pending', $this->invoice->fresh()->status);
        $this->assertEqualsWithDelta(50.0, $this->invoice->fresh()->balanceDue(), 0.001);
    }

    public function test_show_syncs_at_most_once_every_ten_seconds(): void
    {
        $payment = $this->makePayment();
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('pending');
        Sanctum::actingAs($this->tutor);

        $this->getJson("/api/payments/{$payment->id}")->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.gateway_response')->assertJsonMissingPath('data.metadata');
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('approved');
        $this->getJson("/api/payments/{$payment->id}")->assertJsonPath('data.status', 'pending');
        $this->assertCount(1, $this->sent('GET', '/payments/1001'));

        $this->travel(11)->seconds();
        $paid = $this->getJson("/api/payments/{$payment->id}")->assertJsonPath('data.status', 'paid');
        $this->assertNotNull($paid->json('data.paid_at'));
        $this->assertSame('paid', $this->invoice->fresh()->status);

        $this->travel(11)->seconds();
        $this->getJson("/api/payments/{$payment->id}")->assertOk();
        $this->assertCount(2, $this->sent('GET', '/payments/1001'));

        Sanctum::actingAs(User::factory()->tutor()->create());
        $this->getJson("/api/payments/{$payment->id}")->assertNotFound();
    }

    // --- webhook ----------------------------------------------------------------------

    public function test_webhook_signature_follows_the_documented_manifest(): void
    {
        config(['services.mercadopago.webhook_secret' => self::SECRET]);
        $payment = $this->makePayment(['gateway_payment_id' => 'ABC123']);
        $this->gateway['GET /payments/ABC123'] = $this->gatewayAnswer('approved');
        $signature = 'ts=1700,v1='.hash_hmac('sha256', 'id:abc123;request-id:req-1;ts:1700;', self::SECRET);

        $this->webhook('ABC123')->assertUnauthorized();
        $this->webhook('ABC123', ['x-signature' => 'ts=1700,v1=errado', 'x-request-id' => 'req-1'])->assertUnauthorized();
        $this->webhook('ABC123', ['x-signature' => $signature])->assertUnauthorized();
        $this->assertDatabaseCount('payment_webhooks', 0);

        $this->webhook('ABC123', ['x-signature' => $signature, 'x-request-id' => 'req-1'])->assertOk();
        $this->assertSame('paid', $payment->fresh()->status);

        $withoutRequestId = 'ts=1700,v1='.hash_hmac('sha256', 'id:abc123;ts:1700;', self::SECRET);
        $this->withoutHeader('x-request-id')->webhook('ABC123', ['x-signature' => $withoutRequestId])->assertOk();
    }

    public function test_webhook_does_not_trust_the_status_in_the_body_nor_log_it(): void
    {
        $log = Log::spy();
        $payment = $this->makePayment();
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('pending');

        $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '1001', 'status' => 'approved'], 'email' => 'x@y.z'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $log->shouldNotHaveReceived('info', [\Mockery::any(), \Mockery::on(fn (array $context): bool => str_contains((string) json_encode($context), 'x@y.z'))]);
    }

    // --- reembolso --------------------------------------------------------------------

    public function test_only_who_manages_the_invoice_or_admin_can_refund(): void
    {
        $organization = Organization::factory()->create();
        $owner = User::factory()->professional()->create();
        $colleague = User::factory()->professional()->create();
        OrganizationMember::factory()->owner()->create(['organization_id' => $organization->id, 'user_id' => $owner->id]);
        OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $colleague->id]);
        $this->invoice->forceFill(['organization_id' => $organization->id, 'status' => 'paid'])->save();
        $payment = $this->makePayment(['status' => 'paid', 'paid_at' => now()]);
        $this->gateway['POST /payments/1001/refunds'] = ['id' => 1];

        foreach ([User::factory()->professional()->create(), $colleague, $this->tutor] as $stranger) {
            Sanctum::actingAs($stranger);
            $this->postJson("/api/payments/{$payment->id}/refund")->assertForbidden();
        }

        Sanctum::actingAs($owner);
        $this->postJson("/api/payments/{$payment->id}/refund", ['amount' => 10])->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson("/api/payments/{$payment->id}/refund")->assertOk();
        $this->assertSame(['refunded', 'refunded'], [$payment->fresh()->status, $this->invoice->fresh()->status]);
        $this->assertNotEmpty($this->sent('POST', '/payments/1001/refunds')[0]->header('X-Idempotency-Key'));
    }

    public function test_refunding_a_duplicate_payment_keeps_the_invoice_paid(): void
    {
        $this->markAsPaid()->assertOk();
        $duplicate = $this->makePayment(['status' => 'paid', 'paid_at' => now()]);
        $this->gateway['POST /payments/1001/refunds'] = ['id' => 1];

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->postJson("/api/payments/{$duplicate->id}/refund")->assertOk();

        $this->assertSame('paid', $this->invoice->fresh()->status);
        $this->assertSame(['150.00'], $this->ledger());
    }

    public function test_refund_reverses_the_recorded_revenue_once(): void
    {
        $this->makePayment();
        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('approved');
        $this->webhook('1001')->assertOk();
        $this->assertSame(['150.00'], $this->ledger());

        $this->gateway['GET /payments/1001'] = $this->gatewayAnswer('refunded');
        $this->webhook('1001')->assertOk();
        $this->webhook('1001')->assertOk();

        $this->assertSame('refunded', $this->invoice->fresh()->status);
        $this->assertSame(['150.00', '-150.00'], $this->ledger());
        [$revenue, $reversal] = FinancialEntry::orderBy('id')->get()->all();
        $this->assertSame([$revenue->financial_category_id, $revenue->professional_id], [$reversal->financial_category_id, $reversal->professional_id]);
        $this->assertSame(\App\Support\BusinessClock::todayString(), $reversal->accrual_date->toDateString());
    }

    public function test_refund_reverses_only_what_the_remaining_payments_do_not_cover(): void
    {
        $deposit = $this->makePayment(['gateway_payment_id' => '1002', 'purpose' => 'deposit', 'amount' => 50, 'status' => 'paid', 'paid_at' => now()]);
        $this->markAsPaid()->assertOk();
        $this->assertSame(['150.00'], $this->ledger());
        $this->gateway['POST /payments/1002/refunds'] = ['id' => 1];

        $this->postJson("/api/payments/{$deposit->id}/refund")->assertOk();

        $this->assertSame('paid', $this->invoice->fresh()->status);
        $this->assertSame(['150.00', '-50.00'], $this->ledger());
    }

    public function test_manual_payment_cannot_be_refunded_by_the_platform(): void
    {
        $this->markAsPaid()->assertOk();

        $this->postJson('/api/payments/'.Payment::sole()->id.'/refund')->assertUnprocessable();
    }

    // ----------------------------------------------------------------------------------

    /** @return list<string> */
    private function ledger(): array
    {
        return FinancialEntry::orderBy('id')->pluck('net_amount')->map(fn ($value): string => (string) $value)->all();
    }

    private function pay(string $method): TestResponse
    {
        Sanctum::actingAs($this->tutor->refresh());

        return $this->postJson('/api/payments', ['invoice_id' => $this->invoice->id, 'payment_method' => $method]);
    }

    private function markAsPaid(): TestResponse
    {
        Sanctum::actingAs($this->vet);

        return $this->postJson("/api/professional/invoices/{$this->invoice->id}/mark-as-paid", ['method' => 'cash']);
    }

    /** @param  array<string, string>  $headers */
    private function webhook(string $id, array $headers = []): TestResponse
    {
        return $this->postJson("/api/webhooks/mercadopago?data.id={$id}&type=payment", ['type' => 'payment', 'data' => ['id' => $id]], $headers);
    }

    /** @return list<Request> */
    private function sent(string $method, string $path): array
    {
        return Http::recorded(fn (Request $request): bool => $request->method() === $method && str_ends_with($request->url(), '/v1'.$path))
            ->map(fn (array $pair): Request => $pair[0])->values()->all();
    }

    /** @return array<string, mixed> */
    private function pixResponse(int $id): array
    {
        return ['id' => $id, 'status' => 'pending', 'point_of_interaction' => ['transaction_data' => [
            'qr_code' => 'copia-e-cola', 'qr_code_base64' => 'aW1n', 'ticket_url' => 'https://mp.test/pix',
        ]]];
    }

    /** @return array<string, mixed> */
    private function gatewayAnswer(string $status): array
    {
        return ['status' => $status, 'transaction_amount' => 150, 'external_reference' => "invoice-{$this->invoice->id}"];
    }

    /** @param  array<string, mixed>  $attributes */
    private function makePayment(array $attributes = []): Payment
    {
        return Payment::create($attributes + [
            'invoice_id' => $this->invoice->id, 'user_id' => $this->tutor->id, 'gateway' => 'mercadopago',
            'gateway_payment_id' => '1001', 'purpose' => 'settlement', 'method' => 'pix', 'amount' => 150,
            'status' => 'pending', 'installments' => 1, 'gateway_response' => ['payer' => 'x'],
        ]);
    }

    private function makeAppointment(string $status): Appointment
    {
        return Appointment::create([
            'professional_id' => $this->vet->id, 'client_id' => $this->tutor->id,
            'pet_id' => Pet::factory()->create(['user_id' => $this->tutor->id])->id,
            'appointment_date' => now(), 'type' => 'consultation', 'status' => $status,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeInvoice(array $attributes = []): Invoice
    {
        return Invoice::create($attributes + [
            'professional_id' => $this->vet->id, 'client_id' => $this->tutor->id,
            'invoice_number' => 'INV-'.uniqid(), 'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'items' => [['description' => 'Consulta', 'quantity' => 1, 'unit_price' => 150, 'total' => 150]],
            'subtotal' => 150, 'discount' => 0, 'tax' => 0, 'total' => 150, 'status' => 'pending',
        ]);
    }
}
