<?php

namespace Tests\Feature\Finance;

use App\Enums\CashMovementType;
use App\Models\CashRegisterMovement;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialEntry;
use App\Models\SaleReturn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Commercial\Concerns\BuildsCounterFixtures;
use Tests\TestCase;

/**
 * Saldo e extrato da conta somam caixa, lançamentos pagos e transferências, e o mesmo dinheiro
 * nunca entra duas vezes (docs/gap-petflow/PLANO.md, "O que falta"; contratos 02 e 04).
 */
class AccountLedgerBalanceTest extends TestCase
{
    use BuildsCounterFixtures;
    use RefreshDatabase;

    private FinancialAccount $bank;

    private FinancialAccount $drawer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClinic();
        Carbon::setTestNow('2026-10-15 13:00:00');
        $this->bank = $this->account('Banco', 'checking');
        $this->drawer = $this->account('Gaveta', 'cash');
        $this->actingAs($this->owner, 'sanctum');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_expense_and_revenue_settled_in_the_bank_move_its_balance(): void
    {
        $this->settle($this->entry('expense', 300), 300, $this->bank);
        $this->settle($this->entry('revenue', 120), 120, $this->bank);

        $this->assertBalance('820.00', $this->bank);
    }

    public function test_open_and_accountless_entries_do_not_move_any_balance(): void
    {
        $this->entry('expense', 300);
        $this->postJson("/api/professional/financial-entries/{$this->entry('expense', 50)}/settle", ['paid_amount' => 50])->assertOk();

        $this->assertBalance('1000.00', $this->bank);
    }

    public function test_partial_settlements_add_up_and_pay_the_entry(): void
    {
        $id = $this->entry('expense', 100);

        $this->settle($id, 40, $this->bank)->assertJsonPath('data.status', 'partially_paid');
        $this->assertBalance('960.00', $this->bank);

        $this->settle($id, 60, $this->bank)->assertJsonPath('data.status', 'paid')->assertJsonPath('data.paid_amount', 100);
        $this->assertBalance('900.00', $this->bank);
    }

    public function test_a_second_settlement_cannot_exceed_what_is_left(): void
    {
        $id = $this->entry('expense', 100);
        $this->settle($id, 40, $this->bank);

        $this->postJson("/api/professional/financial-entries/{$id}/settle", ['paid_amount' => 100])->assertStatus(422);
        $this->assertBalance('960.00', $this->bank);
    }

    public function test_cash_expense_mirrored_in_the_register_counts_once_through_partials_and_reversal(): void
    {
        $this->openRegisterFor($this->owner, 0);
        $this->actingAs($this->owner, 'sanctum');
        $id = $this->entry('expense', 100);

        $this->settle($id, 40, $this->drawer);
        $this->settle($id, 60, $this->drawer);

        // A gaveta registra cada saída pelo valor dela, e o saldo desce 100 uma vez só.
        $mirrored = CashRegisterMovement::where('reference_type', FinancialEntry::class)->orderBy('id')->pluck('amount')->all();
        $this->assertSame(['40.00', '60.00'], $mirrored);
        $this->assertBalance('900.00', $this->drawer);

        $this->postJson("/api/professional/financial-entries/{$id}/unsettle")->assertOk();
        $this->assertBalance('1000.00', $this->drawer);
    }

    public function test_cash_expense_without_an_open_register_still_leaves_the_account(): void
    {
        $this->settle($this->entry('expense', 30), 30, $this->drawer);

        $this->assertBalance('970.00', $this->drawer);
    }

    public function test_transfer_leaves_one_account_and_enters_the_other(): void
    {
        $this->transfer(250);

        $this->assertBalance('750.00', $this->bank);
        $this->assertBalance('1250.00', $this->drawer);
    }

    public function test_entries_whose_money_is_in_the_register_are_not_counted_again(): void
    {
        foreach (['sale', 'invoice', 'client_credit_payment'] as $reference) {
            $this->paidEntry('revenue', 80, $reference, 1);
        }

        $this->assertBalance('1000.00', $this->bank);
    }

    public function test_cash_return_counts_once_with_or_without_the_register_movement(): void
    {
        $this->paidEntry('expense', 45, 'sale_return', 7);
        $this->assertBalance('955.00', $this->bank);

        CashRegisterMovement::create([
            'cash_register_id' => $this->openRegisterFor($this->owner, 0), 'type' => CashMovementType::REFUND->value,
            'account_id' => $this->bank->id, 'amount' => 45, 'occurred_at' => now(), 'description' => 'Devolução',
            'user_id' => $this->owner->id, 'reference_type' => SaleReturn::class, 'reference_id' => 7,
        ]);
        $this->assertBalance('955.00', $this->bank);
    }

    public function test_movements_before_the_opening_balance_date_stay_out_of_balance_and_statement(): void
    {
        $this->settle($this->entry('expense', 300), 300, $this->bank, '2025-12-20');

        $this->assertBalance('1000.00', $this->bank);
        $this->assertSame([], $this->statement($this->bank, '2025-12-01', '2026-10-15'));
    }

    public function test_statement_explains_the_balance_line_by_line(): void
    {
        $this->settle($this->entry('expense', 300), 300, $this->bank, '2026-10-02');
        $this->transfer(200, '2026-10-05');
        $this->settle($this->entry('revenue', 50), 50, $this->bank, '2026-10-08');

        $lines = $this->statement($this->bank, '2026-10-03', '2026-10-15');

        // Começa do saldo da véspera (700) e termina no saldo da conta.
        $this->assertSame(['Transferência enviada', 'Receita recebida'], array_column($lines, 'type_label'));
        $this->assertEquals([-200, 50], array_column($lines, 'amount'));
        $this->assertEquals([500, 550], array_column($lines, 'balance_after'));
        $this->assertSame('Transferência enviada', $lines[0]['description']);
        $this->assertBalance('550.00', $this->bank);
    }

    public function test_cash_flow_starts_from_the_balance_after_paid_expenses(): void
    {
        $this->settle($this->entry('expense', 300), 300, $this->bank);

        $this->assertEquals(1700, $this->getJson('/api/professional/reports/cash-flow?months=2')->assertOk()->json('data.opening_balance'));
    }

    private function account(string $name, string $type): FinancialAccount
    {
        return FinancialAccount::create([
            'organization_id' => $this->clinic->id, 'professional_id' => $this->owner->id,
            'name' => $name, 'type' => $type, 'opening_balance' => 1000, 'opening_balance_date' => '2026-01-01',
        ]);
    }

    private function category(string $nature): FinancialCategory
    {
        return FinancialCategory::firstOrCreate([
            'organization_id' => $this->clinic->id, 'professional_id' => $this->owner->id,
            'name' => "Categoria {$nature}", 'nature' => $nature, 'kind' => 'entry',
        ], ['active' => true]);
    }

    private function entry(string $nature, float $amount): int
    {
        return FinancialEntry::create($this->attributes($nature, $amount) + ['status' => 'open', 'reference_type' => 'manual'])->id;
    }

    private function paidEntry(string $nature, float $amount, string $reference, int $referenceId): void
    {
        FinancialEntry::create($this->attributes($nature, $amount) + [
            'status' => 'paid', 'paid_at' => now(), 'paid_amount' => $amount, 'account_id' => $this->bank->id,
            'reference_type' => $reference, 'reference_id' => $referenceId,
        ]);
    }

    /** @return array<string, mixed> */
    private function attributes(string $nature, float $amount): array
    {
        return [
            'organization_id' => $this->clinic->id, 'professional_id' => $this->owner->id,
            'financial_category_id' => $this->category($nature)->id, 'description' => "Lançamento {$nature}", 'nature' => $nature,
            'due_date' => '2026-10-15', 'accrual_date' => '2026-10-15', 'amount' => $amount, 'net_amount' => $amount,
            'created_by' => $this->owner->id,
        ];
    }

    private function settle(int $id, float $amount, FinancialAccount $account, string $date = '2026-10-15'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/professional/financial-entries/{$id}/settle", [
            'paid_amount' => $amount, 'account_id' => $account->id, 'paid_at' => $date,
        ])->assertOk();
    }

    private function transfer(float $amount, string $date = '2026-10-15'): void
    {
        $this->postJson('/api/professional/financial-transfers', [
            'from_account_id' => $this->bank->id, 'to_account_id' => $this->drawer->id, 'amount' => $amount, 'occurred_at' => $date,
        ])->assertSuccessful();
    }

    /** @return list<array<string, mixed>> */
    private function statement(FinancialAccount $account, string $from, string $to): array
    {
        return $this->getJson("/api/professional/financial-accounts/{$account->id}/statement?from={$from}&to={$to}")->assertOk()->json('data');
    }

    private function assertBalance(string $expected, FinancialAccount $account): void
    {
        $balance = $this->getJson("/api/professional/financial-accounts/{$account->id}/balance")->assertOk()->json('data.balance');
        $this->assertSame($expected, number_format($balance, 2, '.', ''));
    }
}
