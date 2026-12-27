<?php

namespace Tests\Feature\Demo;

use App\Models\Appointment;
use App\Models\Sale;
use App\Models\User;
use App\Services\Demo\ClinicDemoHistory;
use App\Services\Demo\ClinicDemoHistoryBuilder;
use App\Services\Demo\ClinicDemoHistoryRemover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Commercial\Concerns\BuildsCounterFixtures;
use Tests\TestCase;

class ClinicDemoHistoryTest extends TestCase
{
    use BuildsCounterFixtures;
    use RefreshDatabase;

    private const TABLES = ['users', 'pets', 'appointments', 'sales', 'sale_items', 'sale_receipts', 'receivables', 'cash_registers', 'cash_register_movements', 'financial_entries', 'products', 'stock_movements'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClinic();
        $this->paymentMethodId($this->owner, 'pix');

        foreach (array_keys(ClinicDemoHistory::SERVICE_WEIGHTS) as $name) {
            $this->makeService(['name' => $name, 'duration' => 30, 'price' => 100]);
        }
    }

    public function test_history_is_consistent_and_removal_restores_every_table(): void
    {
        $this->openRegisterFor($this->owner);
        $existing = Sale::create(['organization_id' => $this->clinic->id, 'professional_id' => $this->owner->id, 'client_id' => $this->tutor->id, 'number' => 1, 'kind' => 'sale', 'status' => 'open', 'created_by' => $this->owner->id]);
        $before = $this->counts();

        $created = app(ClinicDemoHistoryBuilder::class)->build($this->clinic, 0.05);

        $sales = Sale::query()->whereKeyNot($existing->id)->get();
        $this->assertGreaterThan(20, $created['sales']);
        $this->assertCount($created['sales'], $sales);
        $this->assertTrue($sales->every(fn (Sale $sale): bool => $sale->status->value === 'paid' && $sale->sold_at->isPast()));
        $this->assertGreaterThan(10, $sales->groupBy(fn (Sale $sale): string => $sale->sold_at->format('Y-m'))->count());
        $this->assertSame(0, Appointment::where('status', 'completed')->where('appointment_date', '>', now())->count());
        $this->assertSame(1, DB::table('cash_registers')->where('status', 'open')->count(), 'só o caixa que já estava aberto continua aberto');
        $this->assertFalse(Carbon::hasTestNow());

        app(ClinicDemoHistoryRemover::class)->remove($this->clinic);

        $this->assertSame($before, $this->counts());
        $this->assertNotNull($existing->fresh());
        $this->assertNotNull(User::find($this->tutor->id));
    }

    public function test_command_refuses_production_and_a_second_run(): void
    {
        DB::table('users')->insert(['name' => 'X', 'email' => "cliente001.org{$this->clinic->id}@".ClinicDemoHistory::EMAIL_DOMAIN, 'password' => 'x', 'role' => 'tutor']);
        $this->artisan('demo:clinic-history', ['organization' => $this->clinic->id])->assertFailed();

        $this->app['env'] = 'production';
        $this->artisan('demo:clinic-history', ['organization' => $this->clinic->id, '--remove' => true])->assertFailed();
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return array_combine(self::TABLES, array_map(fn (string $table): int => DB::table($table)->count(), self::TABLES));
    }
}
