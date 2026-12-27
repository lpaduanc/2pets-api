<?php

namespace App\Services\Finance;

use App\Enums\FinancialNature;
use App\Models\FinancialAccount;
use App\Models\FinancialEntry;
use App\Models\User;
use App\Services\Commercial\AccountBalanceService;
use App\Services\Commercial\CommercialScopeResolver;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Fluxo de caixa projetado — contrato docs/gap-simplesvet/02-financeiro-plano-de-contas-dre.md.
 *
 * Projeta o futuro a partir de `due_date` de lançamentos EM ABERTO e das parcelas de cartão que a
 * adquirente ainda vai depositar (docs/gap-petflow/PLANO.md, 1.1), calculado em query — sem job
 * nem scheduler (o Docker do projeto não sobe `schedule:work`).
 *
 * Ponto de partida (`opening_balance`): saldo das contas (`AccountBalanceService`) menos o cartão
 * que está nele mas ainda não foi depositado e menos as taxas — ver `CashFlowCardReceivables`.
 * A venda no cartão nasce como lançamento PAGO, então nunca aparece também em `openEntries`.
 */
final class CashFlowProjectionService
{
    public function __construct(
        private readonly CommercialScopeResolver $scope,
        private readonly AccountBalanceService $balances,
        private readonly CashFlowCardReceivables $cardReceivables,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function project(User $user, int $months = 12): array
    {
        $today = \App\Support\BusinessClock::today();
        $accounts = $this->scope->scopeQuery(FinancialAccount::query(), $user)->active()->get();
        $accountsBalance = Money::sum($this->balances->balancesFor($accounts));
        $card = $this->cardReceivables->forProjection($user, $accounts->modelKeys(), $today);
        $opening = $accountsBalance->minus($card['in_transit_gross'])->minus($card['fees']);
        $buckets = $this->buckets($this->openEntries($user, $today, $months), $card['upcoming'], $opening, $today, $months);

        return [
            'opening_balance' => $opening->toFloat(),
            'accounts_balance' => $accountsBalance->toFloat(),
            'card' => [
                'in_transit_gross' => $card['in_transit_gross']->toFloat(),
                'fees' => $card['fees']->toFloat(),
                'unconfirmed_net' => $card['unconfirmed_net']->toFloat(),
                // Parcela que cai depois do último mês mostrado: não some sem aviso.
                'beyond_horizon_net' => Money::sum($card['upcoming']->except(array_column($buckets, 'month')))->toFloat(),
            ],
            'months' => $buckets,
        ];
    }

    /**
     * @param  Collection<int, FinancialEntry>  $entries
     * @param  Collection<string, Money>  $cardByMonth
     * @return list<array<string, mixed>>
     */
    private function buckets(Collection $entries, Collection $cardByMonth, Money $running, CarbonImmutable $today, int $months): array
    {
        $buckets = [];

        foreach (range(0, $months - 1) as $offset) {
            $month = $today->addMonthsNoOverflow($offset)->format('Y-m');
            $ofMonth = $entries->filter(fn (FinancialEntry $entry): bool => $entry->due_date->format('Y-m') === $month);
            $card = $cardByMonth->get($month, Money::zero());
            $revenue = $this->outstanding($ofMonth, FinancialNature::REVENUE)->plus($card);
            $expense = $this->outstanding($ofMonth, FinancialNature::EXPENSE);
            $net = $revenue->minus($expense);
            $running = $running->plus($net);

            $buckets[] = [
                'expected_revenue' => $revenue->toFloat(),
                'card_receivables' => $card->toFloat(),
                'expected_expense' => $expense->toFloat(),
                'net' => $net->toFloat(),
                'month' => $month,
                'projected_balance' => $running->toFloat(),
            ];
        }

        return $buckets;
    }

    /**
     * @return Collection<int, FinancialEntry>
     */
    private function openEntries(User $user, CarbonImmutable $today, int $months): Collection
    {
        return $this->scope->scopeQuery(FinancialEntry::query(), $user)
            ->openOrPartial()
            ->whereBetween('due_date', [$today->toDateString(), $today->addMonthsNoOverflow($months)->toDateString()])
            ->get();
    }

    /**
     * Saldo que falta baixar — baixa parcial só entra pelo que resta.
     *
     * @param  Collection<int, FinancialEntry>  $entries
     */
    private function outstanding(Collection $entries, FinancialNature $nature): Money
    {
        return Money::sum($entries->where('nature', $nature)
            ->map(fn (FinancialEntry $entry): Money => Money::of($entry->net_amount)->minus($entry->paid_amount ?? 0)));
    }
}
