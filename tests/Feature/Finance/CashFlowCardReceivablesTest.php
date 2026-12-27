<?php

namespace Tests\Feature\Finance;

use App\Models\AcquirerSettlement;
use App\Models\FinancialAccount;
use App\Models\PaymentMethod;
use App\Models\Receivable;
use App\Models\SaleReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Commercial\Concerns\BuildsCounterFixtures;
use Tests\TestCase;

/**
 * Cartão no fluxo de caixa projetado (docs/gap-petflow/PLANO.md, 1.1). Base: golden `mdr-01`,
 * R$ 100,00 em 3x a 2,99% vendidos em 01/10/2026 → líquidos 32,34 (02/11), 32,33 (30/11) e
 * 32,34 (30/12), Σ 97,01; conta com saldo inicial de R$ 1.000,00.
 */
class CashFlowCardReceivablesTest extends TestCase
{
    use BuildsCounterFixtures;
    use RefreshDatabase;

    private PaymentMethod $credit;

    private FinancialAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClinic();
        Carbon::setTestNow('2026-10-01 13:00:00');

        $this->bank = $this->account('Banco');
        $this->credit = PaymentMethod::findOrFail($this->paymentMethodId($this->owner, 'credit_card'));
        $this->credit->update([
            'max_installments' => 12, 'fee_percent' => '2.9900', 'fee_fixed' => '0.00',
            'settlement_days' => 30, 'default_account_id' => $this->bank->id,
        ]);
        // Troco zero: o suprimento de abertura não entra na conta do banco nem confunde a soma.
        $this->openRegisterFor($this->receptionist, 0);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_installments_leave_the_opening_balance_and_land_net_in_their_month(): void
    {
        $this->payCard(3);

        $data = $this->cashFlow();

        $this->assertMoney(1100.00, $data['accounts_balance']);
        $this->assertMoney(100.00, $data['card']['in_transit_gross']);
        $this->assertMoney(1000.00, $data['opening_balance']);
        $this->assertMoney(0, $this->month($data, '2026-10')['card_receivables']);
        $this->assertMoney(64.67, $this->month($data, '2026-11')['card_receivables']);
        $this->assertMoney(64.67, $this->month($data, '2026-11')['expected_revenue']);
        $this->assertMoney(1064.67, $this->month($data, '2026-11')['projected_balance']);
        $this->assertMoney(1097.01, $this->month($data, '2026-12')['projected_balance']);
    }

    public function test_past_due_installment_counts_as_deposited_net_of_the_fee_and_is_flagged(): void
    {
        $this->payCard(3);
        Carbon::setTestNow('2026-11-10 13:00:00');

        $data = $this->cashFlow();

        // A 1ª (33,34 − 1,00) já caiu: no saldo fica o líquido; as outras duas seguem a receber.
        $this->assertMoney(1.00, $data['card']['fees']);
        $this->assertMoney(66.66, $data['card']['in_transit_gross']);
        $this->assertMoney(32.34, $data['card']['unconfirmed_net']);
        $this->assertMoney(1032.34, $data['opening_balance']);
        $this->assertMoney(1097.01, $this->month($data, '2026-12')['projected_balance']);
    }

    public function test_installment_due_today_is_still_to_be_received(): void
    {
        $this->payCard(3);
        Carbon::setTestNow('2026-11-02 13:00:00');

        $data = $this->cashFlow();

        $this->assertMoney(1000.00, $data['opening_balance']);
        $this->assertMoney(64.67, $this->month($data, '2026-11')['card_receivables']);
    }

    public function test_reconciled_installment_is_confirmed_even_before_its_expected_date(): void
    {
        $receipt = $this->payCard(3);
        $first = $receipt->receivables()->orderBy('installment_number')->first();
        $settlement = AcquirerSettlement::create([
            'organization_id' => $this->clinic->id, 'professional_id' => $this->owner->id,
            'payment_method_id' => $this->credit->id, 'deposit_date' => '2026-10-01', 'description' => 'Depósito',
            'gross_amount' => '32.34', 'fee_amount' => '0.00', 'net_amount' => '32.34',
        ]);
        $first->update(['status' => 'settled', 'settled_at' => now(), 'acquirer_settlement_id' => $settlement->id]);

        $data = $this->cashFlow();

        $this->assertMoney(1032.34, $data['opening_balance']);
        $this->assertMoney(0, $data['card']['unconfirmed_net']);
        $this->assertMoney(1097.01, $this->month($data, '2026-12')['projected_balance']);
    }

    public function test_anticipation_moves_the_money_and_discounts_its_fee(): void
    {
        $receipt = $this->payCard(3);
        $this->actingAs($this->owner, 'sanctum')->postJson('/api/professional/receivables/anticipations', [
            'receivable_ids' => $receipt->receivables()->pluck('id')->all(),
            'anticipated_at' => '2026-10-01', 'mode' => 'fixed_rate', 'rate' => '10', 'account_id' => $this->bank->id,
        ])->assertSuccessful();

        $data = $this->cashFlow();

        // A taxa (9,70) já saiu do saldo como despesa paga; na projeção sai do depósito, uma vez só.
        $this->assertMoney(1090.30, $data['accounts_balance']);
        $this->assertMoney(1000.00, $data['opening_balance']);
        // 97,01 − 9,70 de antecipação, tudo em outubro; nada sobra nos meses seguintes.
        $this->assertMoney(87.31, $this->month($data, '2026-10')['card_receivables']);
        $this->assertMoney(0, $this->month($data, '2026-11')['card_receivables']);
        $this->assertMoney(1087.31, $this->month($data, '2026-12')['projected_balance']);
    }

    public function test_receipt_outside_the_balance_is_not_subtracted_from_it(): void
    {
        $this->credit->update(['default_account_id' => null]);
        $this->payCard(3);

        $data = $this->cashFlow();

        $this->assertMoney(1000.00, $data['accounts_balance']);
        $this->assertMoney(1000.00, $data['opening_balance']);
        $this->assertMoney(1097.01, $this->month($data, '2026-12')['projected_balance']);

        // Vencida e fora do saldo: não há o que avisar, ela não foi contada como recebida.
        Carbon::setTestNow('2026-11-10 13:00:00');
        $this->assertMoney(0, $this->cashFlow()['card']['unconfirmed_net']);
    }

    public function test_cancelled_installments_are_ignored(): void
    {
        $this->payCard(3);
        Receivable::query()->update(['status' => 'cancelled']);

        $data = $this->cashFlow();

        $this->assertMoney(0, $data['card']['in_transit_gross']);
        $this->assertMoney(0, $this->month($data, '2026-11')['card_receivables']);
    }

    public function test_installments_after_the_last_month_are_reported(): void
    {
        $this->payCard(3);

        $data = $this->cashFlow(2);

        $this->assertMoney(1064.67, $this->month($data, '2026-11')['projected_balance']);
        $this->assertMoney(32.34, $data['card']['beyond_horizon_net']);
    }

    public function test_another_clinics_installments_stay_out(): void
    {
        $this->payCard(3);
        $other = \App\Models\Organization::factory()->petshop()->create();
        $stranger = \App\Models\User::factory()->professional()->create();
        Receivable::query()->update(['organization_id' => $other->id, 'professional_id' => $stranger->id]);

        $this->assertMoney(0, $this->month($this->cashFlow(), '2026-11')['card_receivables']);
    }

    private function account(string $name): FinancialAccount
    {
        return FinancialAccount::create([
            'organization_id' => $this->clinic->id, 'professional_id' => $this->owner->id,
            'name' => $name, 'type' => 'checking', 'opening_balance' => 1000, 'opening_balance_date' => '2026-01-01',
        ]);
    }

    private function payCard(int $installments): SaleReceipt
    {
        $service = $this->makeService(['price' => 100]);
        $this->actingAs($this->receptionist, 'sanctum');
        $saleId = $this->postJson('/api/professional/sales', ['kind' => 'sale'])->assertCreated()->json('data.id');
        $this->postJson("/api/professional/sales/{$saleId}/items", ['sellable_type' => 'service', 'sellable_id' => $service->id])->assertCreated();

        return SaleReceipt::findOrFail($this->postJson("/api/professional/sales/{$saleId}/receipts", [
            'payment_method_id' => $this->credit->id, 'amount' => 100, 'installments' => $installments,
        ])->assertCreated()->json('data.id'));
    }

    /** @return array<string, mixed> */
    private function cashFlow(int $months = 6): array
    {
        return $this->actingAs($this->owner, 'sanctum')
            ->getJson("/api/professional/reports/cash-flow?months={$months}")->assertOk()->json('data');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function month(array $data, string $month): array
    {
        return collect($data['months'])->firstWhere('month', $month);
    }

    private function assertMoney(float $expected, float|int $actual): void
    {
        $this->assertSame(number_format($expected, 2, '.', ''), number_format($actual, 2, '.', ''));
    }
}
