<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Report\InvoicePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InvoicePdfTest extends TestCase
{
    use RefreshDatabase;

    private User $vet;

    private User $tutor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vet = User::factory()->professional()->create(['name' => 'Ana Souza', 'address' => 'Rua da Casa, 10']);
        $this->tutor = User::factory()->tutor()->create(['name' => 'João Lima']);
    }

    public function test_professional_and_tutor_download_the_pdf(): void
    {
        $invoice = $this->makeInvoice();

        foreach ([$this->vet, $this->tutor] as $user) {
            Sanctum::actingAs($user);
            $response = $this->get("/api/reports/invoice/{$invoice->id}/pdf")->assertOk();
            $this->assertStringStartsWith('%PDF', $response->getContent());
            $this->assertSame('application/pdf', $response->headers->get('content-type'));
        }
    }

    public function test_content_has_values_and_hides_home_address_and_notes(): void
    {
        $html = $this->html($this->makeInvoice(['discount' => 20, 'total' => 180, 'notes' => 'anotação interna']));

        foreach (['INV-1', 'João Lima', 'Consulta', 'Curativo', 'R$ 200,00', 'R$ 20,00', 'R$ 180,00', 'Pendente'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Rua da Casa', $html);
        $this->assertStringNotContainsString('anotação interna', $html);
    }

    public function test_paid_invoice_shows_the_payment(): void
    {
        $html = $this->html($this->makeInvoice(['status' => 'paid', 'payment_date' => '2026-12-20', 'payment_method' => 'pix']));

        $this->assertStringContainsString('20/12/2026', $html);
        $this->assertStringContainsString('Paga', $html);
    }

    public function test_access_follows_the_invoice_policy(): void
    {
        $organization = Organization::factory()->create();
        $owner = User::factory()->professional()->create();
        OrganizationMember::factory()->owner()->create(['organization_id' => $organization->id, 'user_id' => $owner->id]);
        $invoice = $this->makeInvoice(['status' => 'draft', 'organization_id' => $organization->id]);
        $url = "/api/reports/invoice/{$invoice->id}/pdf";

        Sanctum::actingAs($owner);
        $this->get($url)->assertOk();

        foreach ([$this->tutor, User::factory()->professional()->create()] as $user) {
            Sanctum::actingAs($user);
            $this->getJson($url)->assertForbidden();
        }
    }

    private function html(Invoice $invoice): string
    {
        return view('pdfs.invoice', app(InvoicePdfService::class)->viewData($invoice->fresh()))->render();
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeInvoice(array $attributes = []): Invoice
    {
        return Invoice::create($attributes + [
            'professional_id' => $this->vet->id, 'client_id' => $this->tutor->id,
            'invoice_number' => 'INV-1', 'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(10)->toDateString(),
            // Formato antigo (`price`) e atual (`unit_price`).
            'items' => [
                ['description' => 'Consulta', 'quantity' => 1, 'price' => 150],
                ['description' => 'Curativo', 'quantity' => 2, 'unit_price' => 25, 'total' => 50],
            ],
            'subtotal' => 200, 'discount' => 0, 'tax' => 0, 'total' => 200, 'status' => 'pending',
        ]);
    }
}
