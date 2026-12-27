<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Pet;
use App\Models\Professional;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** `invoice`/`online_payment` nas leituras do tutor, e a ausência deles nas do profissional. */
class TutorInvoiceReadTest extends TestCase
{
    use RefreshDatabase;

    private User $vet;

    private User $tutor;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.mercadopago.access_token' => 'TEST-token']);
        Http::preventStrayRequests();
        $this->vet = User::factory()->professional()->create();
        Professional::factory()->create(['user_id' => $this->vet->id]);
        $this->tutor = User::factory()->tutor()->create([
            'cpf' => '52998224725', 'zip_code' => '01310100', 'address' => 'Rua A', 'number' => '10',
            'neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP',
        ]);
        $this->pet = Pet::factory()->create(['user_id' => $this->tutor->id]);
    }

    public function test_appointment_brings_the_invoice_summary(): void
    {
        $invoice = $this->makeVisit('completed');
        Payment::create(['invoice_id' => $invoice->id, 'user_id' => $this->tutor->id, 'gateway' => 'manual', 'purpose' => 'advance', 'method' => 'pix', 'amount' => 30, 'status' => 'paid']);
        Sanctum::actingAs($this->tutor);

        $expected = [
            'id' => $invoice->id, 'invoice_number' => $invoice->invoice_number, 'status' => 'pending', 'is_overdue' => false,
            'total' => 100, 'amount_paid' => 30, 'balance_due' => 70,
            'online_payment' => ['available' => true, 'methods' => ['pix', 'boleto'], 'reason' => null],
        ];
        $this->assertEquals($expected, $this->getJson('/api/appointments')->assertOk()->json('data.0.invoice'));
        $detail = $this->getJson("/api/appointments/{$invoice->appointment_id}")->assertOk();
        $this->assertEquals($expected, $detail->json('data.invoice'));
        $this->assertSame($invoice->id, $detail->json('data.invoice_id'));
    }

    public function test_draft_is_hidden_and_missing_invoice_is_null(): void
    {
        $this->makeVisit('completed', 'draft');
        Sanctum::actingAs($this->tutor);

        $row = $this->getJson('/api/appointments')->assertOk()->json('data.0');
        $this->assertArrayHasKey('invoice', $row);
        $this->assertSame([null, null], [$row['invoice'], $row['invoice_id']]);
    }

    public function test_reason_and_methods_follow_the_contract(): void
    {
        $invoice = $this->makeVisit('in_progress');
        Sanctum::actingAs($this->tutor);
        $read = fn (): array => $this->getJson("/api/invoices/{$invoice->id}")->assertOk()->json('data.online_payment');

        $this->assertSame(['available' => false, 'methods' => [], 'reason' => 'in_progress'], $read());

        $invoice->appointment->update(['status' => 'completed']);
        $this->tutor->update(['cpf' => null, 'cnpj' => null]);
        $this->assertSame(['available' => true, 'methods' => ['pix'], 'reason' => null], $read());

        config(['services.mercadopago.access_token' => null]);
        $this->assertSame('not_configured', $read()['reason']);

        $invoice->update(['status' => 'cancelled']);
        $this->assertSame('not_payable', $read()['reason']);
    }

    public function test_invoice_detail_brings_pet_service_and_professional_to_the_tutor(): void
    {
        $invoice = $this->makeVisit('completed');
        Sanctum::actingAs($this->tutor);

        $this->getJson("/api/invoices/{$invoice->id}")->assertOk()
            ->assertJsonPath('data.appointment.pet.id', $this->pet->id)
            ->assertJsonPath('data.appointment.service_name', 'Consulta')
            ->assertJsonPath('data.appointment.professional.id', $this->vet->id);
        $this->assertNotNull($this->getJson("/api/pets/{$this->pet->id}/invoices")->assertOk()->json('data.0.online_payment'));
    }

    public function test_professional_reads_do_not_change(): void
    {
        $invoice = $this->makeVisit('completed');
        Sanctum::actingAs($this->vet);

        $this->getJson("/api/professional/invoices/{$invoice->id}")->assertOk()
            ->assertJsonPath('data.online_payment', null)->assertJsonMissingPath('data.appointment.pet');
        $this->getJson('/api/professional/invoices')->assertOk()->assertJsonPath('data.0.online_payment', null);

        foreach (['/api/professional/appointments', '/api/professional/appointments/today'] as $url) {
            $this->getJson($url)->assertOk()->assertJsonPath('data.0.invoice_id', $invoice->id)->assertJsonMissingPath('data.0.invoice');
        }
        $this->getJson("/api/professional/appointments/{$invoice->appointment_id}")->assertOk()
            ->assertJsonPath('data.invoice_id', $invoice->id)->assertJsonMissingPath('data.invoice');
    }

    public function test_lists_run_the_same_number_of_queries_for_one_or_many_rows(): void
    {
        Sanctum::actingAs($this->tutor);

        foreach (['/api/appointments', "/api/pets/{$this->pet->id}/invoices"] as $url) {
            $this->makeVisit('completed');
            $this->makeVisit('completed');
            $this->countQueries($url);
            $few = $this->countQueries($url);
            array_map(fn () => $this->makeVisit('completed'), range(1, 5));
            $this->assertSame($few, $this->countQueries($url), $url);
        }
    }

    private function countQueries(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function makeVisit(string $appointmentStatus, string $invoiceStatus = 'pending'): Invoice
    {
        $service = Service::firstOrCreate(
            ['professional_id' => $this->vet->id, 'name' => 'Consulta'],
            ['category' => 'consultation', 'duration' => 30, 'price' => 100, 'active' => true],
        );
        $appointment = Appointment::create([
            'professional_id' => $this->vet->id, 'client_id' => $this->tutor->id, 'pet_id' => $this->pet->id,
            'service_id' => $service->id, 'appointment_date' => \App\Support\BusinessClock::todayString(), 'type' => 'consultation', 'status' => $appointmentStatus,
        ]);

        return Invoice::create([
            'professional_id' => $this->vet->id, 'client_id' => $this->tutor->id, 'appointment_id' => $appointment->id,
            'invoice_number' => 'INV-'.uniqid(), 'issue_date' => now()->toDateString(), 'due_date' => now()->addDay()->toDateString(),
            'items' => [['description' => 'Consulta', 'quantity' => 1, 'unit_price' => 100, 'total' => 100]],
            'subtotal' => 100, 'discount' => 0, 'tax' => 0, 'total' => 100, 'status' => $invoiceStatus,
        ]);
    }
}
