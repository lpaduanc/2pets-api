<?php

namespace Tests\Feature\Insights;

use App\Models\Appointment;
use App\Models\Availability;
use App\Models\Organization;
use App\Models\Review;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReceipt;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Commercial\Concerns\BuildsCounterFixtures;
use Tests\TestCase;

class BusinessInsightsTest extends TestCase
{
    use BuildsCounterFixtures;
    use RefreshDatabase;

    private const URL = '/api/professional/business-insights';

    private Service $bath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClinic();
        // Sem perfil profissional o papel de dono não é reconhecido pelo painel nem por aqui.
        $this->owner->assignRole('clinic_owner');
        $this->bath = $this->makeService(['name' => 'Banho']);
        Carbon::setTestNow('2026-06-20 15:00:00');
    }

    public function test_empty_clinic_gets_null_instead_of_made_up_numbers(): void
    {
        $data = $this->insights();

        $this->assertSame('0.00', $data['revenue']['current']);
        $this->assertNull($data['revenue']['change_percent']);
        $this->assertNull($data['occupancy']['percent']);
        $this->assertNull($data['peak_hours']);
        $this->assertNull($data['rating']['average']);
        $this->assertSame([], $data['services']['top']);
        $this->assertCount(6, $data['revenue']['months']);
    }

    public function test_revenue_compares_the_same_days_and_ignores_reversed_and_other_clinics(): void
    {
        $this->sale('2026-06-10 15:00', 150.50);
        $this->sale('2026-05-10 15:00', 100);
        $this->sale('2026-05-25 15:00', 900); // depois do dia 20: fora da comparação, dentro do mês
        $this->sale('2026-06-11 15:00', 70, reversed: true);
        $this->sale('2026-06-12 15:00', 5000, by: User::factory()->professional()->create(), clinic: Organization::factory()->create());
        // 23h30 de 31/05 em Brasília já é 1º de junho em UTC.
        $this->sale('2026-06-01 02:30', 10);

        $revenue = $this->insights('12m')['revenue'];

        $this->assertSame('150.50', $revenue['current']);
        $this->assertSame('100.00', $revenue['previous']);
        $this->assertSame(51, $revenue['change_percent']);
        $this->assertCount(12, $revenue['months']);
        $this->assertSame(['month' => '2026-05', 'total' => '1010.00'], $revenue['months'][10]);
    }

    public function test_clients_services_agenda_rating_and_stock(): void
    {
        Availability::create(['professional_id' => $this->groomer->id, 'day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '18:00', 'is_active' => true]);
        foreach (range(1, 12) as $i) {
            $this->appointment('2026-06-08', $i <= 9 ? '14:00' : '09:00');
        }
        $this->appointment('2026-06-08', '15:00', status: 'cancelled');
        $this->appointment('2025-10-01', '09:00', client: User::factory()->create());
        // A venda do atendimento não conta o serviço outra vez; a avulsa conta.
        $this->sale('2026-06-08 18:00', 60, service: $this->bath, appointment: Appointment::where('status', 'completed')->latest('id')->skip(1)->first());
        $this->sale('2026-06-09 18:00', 60, service: $this->bath);
        Review::create(['professional_id' => $this->owner->id, 'client_id' => $this->tutor->id, 'rating' => 4, 'comment' => 'Bom atendimento', 'is_visible' => true]);
        $this->makeProduct(['name' => 'Vacina', 'stock_quantity' => 1, 'min_stock' => 5]);
        $this->makeProduct(['name' => 'Sem mínimo', 'stock_quantity' => 0]);

        $data = $this->insights();

        $this->assertSame(['new' => 1, 'total' => 2, 'inactive' => 1], array_intersect_key($data['clients'], ['new' => 0, 'total' => 0, 'inactive' => 0]));
        $this->assertSame([['name' => 'Banho', 'count' => 13]], $data['services']['top']);
        // 12 × 60 min em 4 segundas de 10 h (25/05, 01, 08 e 15/06).
        $this->assertSame(30, $data['occupancy']['percent']);
        $this->assertSame(75, $data['peak_hours']['share_percent']);
        $this->assertTrue($data['peak_hours']['start_hour'] <= 14 && $data['peak_hours']['end_hour'] > 14);
        $this->assertEquals(['average' => 4.0, 'count' => 1], $data['rating']);
        $this->assertSame(['count' => 1, 'names' => ['Vacina']], $data['low_stock']);
    }

    public function test_requires_login_and_a_known_range(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs($this->owner, 'sanctum')->getJson(self::URL.'?range=99y')->assertUnprocessable();
    }

    /** @return array<string, mixed> */
    private function insights(string $range = '6m'): array
    {
        return $this->actingAs($this->owner, 'sanctum')->getJson(self::URL.'?range='.$range)->assertOk()->json('data');
    }

    private function appointment(string $date, string $time, string $status = 'completed', ?User $client = null): Appointment
    {
        return Appointment::create([
            'professional_id' => $this->groomer->id, 'client_id' => ($client ?? $this->tutor)->id, 'pet_id' => $this->pet->id, 'service_id' => $this->bath->id,
            'appointment_date' => $date, 'appointment_time' => $time, 'duration' => 60, 'type' => 'grooming', 'status' => $status,
        ]);
    }

    private function sale(string $at, float $amount, bool $reversed = false, ?User $by = null, ?Organization $clinic = null, ?Service $service = null, ?Appointment $appointment = null): void
    {
        $by ??= $this->receptionist;
        $sale = Sale::create([
            'organization_id' => ($clinic ?? $this->clinic)->id, 'professional_id' => $by->id, 'client_id' => $this->tutor->id, 'created_by' => $by->id,
            'number' => Sale::count() + 1, 'kind' => 'sale', 'status' => 'paid', 'subtotal' => $amount, 'total' => $amount, 'paid_amount' => $amount, 'sold_at' => $at,
        ]);
        $receipt = $sale->receipts()->create(['payment_method_id' => $this->paymentMethodId($this->owner, 'cash'), 'amount' => $amount, 'net_amount' => $amount, 'installments' => 1, 'received_at' => $at, 'received_by' => $by->id]);
        SaleReceipt::whereKey($receipt->id)->update(['reversed_at' => $reversed ? $at : null]);

        if ($service !== null) {
            SaleItem::create(['sale_id' => $sale->id, 'sellable_type' => Service::class, 'sellable_id' => $service->id, 'appointment_id' => $appointment?->id, 'description' => $service->name, 'quantity' => 1, 'unit_price' => $amount, 'total' => $amount]);
        }
    }
}
