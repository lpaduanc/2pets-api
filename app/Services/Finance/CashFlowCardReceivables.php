<?php

namespace App\Services\Finance;

use App\Enums\FinancialEntryStatus;
use App\Enums\ReceivableStatus;
use App\Models\Receivable;
use App\Models\User;
use App\Services\Commercial\CommercialScopeResolver;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Cartão na projeção de caixa — docs/gap-petflow/PLANO.md, 1.1.
 *
 * O saldo da conta (`AccountBalanceService`) recebe o BRUTO do cartão no dia da venda (decisão de
 * 2026-10-29). Para projetar caixa isso adianta dinheiro que a adquirente ainda não depositou e
 * ignora a taxa. Aqui saem as duas correções, sem mexer no saldo:
 *  - parcela que ainda vai cair (data prevista ≥ hoje): o bruto sai do saldo de partida e o LÍQUIDO
 *    entra no mês do depósito;
 *  - parcela já depositada: só a taxa da adquirente sai do saldo (o banco recebeu o líquido).
 *
 * A taxa da ANTECIPAÇÃO é uma despesa paga, que o saldo já desconta (`AccountLedgerQuery`). Na
 * parcela antecipada que ainda vai cair ela volta ao saldo de partida e sai do depósito do mês:
 * é dele que a adquirente a desconta, no mesmo dia.
 *
 * Parcela pendente com data vencida conta como depositada: quem não usa a conciliação nunca a
 * marca como recebida, e tratá-la como "a receber" derrubaria o saldo para sempre. O total dela
 * que está no saldo volta em `unconfirmed_net`, para a tela avisar.
 *
 * Só se tira do saldo o que ENTROU nele: recebimento sem conta, em conta inativa ou anterior ao
 * saldo inicial nunca foi somado.
 */
final class CashFlowCardReceivables
{
    private const STATUSES = [ReceivableStatus::PENDING, ReceivableStatus::ANTICIPATED, ReceivableStatus::SETTLED];

    public function __construct(private readonly CommercialScopeResolver $scope) {}

    /**
     * @param  list<int>  $accountIds  as contas somadas no saldo de partida
     * @return array{in_transit_gross: Money, fees: Money, unconfirmed_net: Money, upcoming: Collection<string, Money>}
     */
    public function forProjection(User $user, array $accountIds, CarbonImmutable $today): array
    {
        $groups = $this->groups($user, $accountIds, $today);
        $upcoming = $groups->where('is_upcoming', true);
        $deposited = $groups->where('is_upcoming', false);

        return [
            'in_transit_gross' => Money::sum($upcoming->where('in_balance', true)->pluck('gross'))
                ->minus(Money::sum($upcoming->pluck('booked_anticipation_fee'))),
            'fees' => Money::sum($deposited->where('in_balance', true)->pluck('card_fee')),
            'unconfirmed_net' => Money::sum($deposited->where('in_balance', true)->where('status', ReceivableStatus::PENDING)->pluck('net')),
            'upcoming' => $upcoming->groupBy('month')->map(fn (Collection $group): Money => Money::sum($group->pluck('net'))),
        ];
    }

    /**
     * Somado no banco: a clínica com anos de cartão tem dezenas de milhares de parcelas.
     *
     * @param  list<int>  $accountIds
     * @return Collection<int, array{status: ReceivableStatus, is_upcoming: bool, in_balance: bool, month: string, gross: Money, card_fee: Money, booked_anticipation_fee: Money, net: Money}>
     */
    private function groups(User $user, array $accountIds, CarbonImmutable $today): Collection
    {
        return $this->scope->scopeQuery(Receivable::query(), $user)
            ->join('sale_receipts', 'sale_receipts.id', '=', 'receivables.sale_receipt_id')
            ->leftJoin('financial_accounts as counted_accounts', function (JoinClause $join) use ($accountIds): void {
                $join->on('counted_accounts.id', '=', 'sale_receipts.account_id')->whereIn('counted_accounts.id', $accountIds);
            })
            ->leftJoin('receivable_anticipations', 'receivable_anticipations.id', '=', 'receivables.anticipation_id')
            ->leftJoin('receivable_anticipation_items', function (JoinClause $join): void {
                $join->on('receivable_anticipation_items.receivable_anticipation_id', '=', 'receivables.anticipation_id')
                    ->on('receivable_anticipation_items.receivable_id', '=', 'receivables.id');
            })
            // Só a despesa PAGA: com a baixa estornada, a taxa está nos lançamentos em aberto.
            ->leftJoin('financial_entries as fee_entries', function (JoinClause $join): void {
                $join->on('fee_entries.id', '=', 'receivable_anticipations.financial_entry_id')
                    ->where('fee_entries.status', FinancialEntryStatus::PAID->value)
                    ->whereNull('fee_entries.deleted_at');
            })
            ->leftJoin('financial_accounts as fee_accounts', function (JoinClause $join) use ($accountIds): void {
                $join->on('fee_accounts.id', '=', 'fee_entries.account_id')->whereIn('fee_accounts.id', $accountIds);
            })
            ->whereIn('receivables.status', array_column(self::STATUSES, 'value'))
            ->toBase()
            ->selectRaw('receivables.status AS status, receivables.expected_date AS expected_date')
            ->selectRaw(
                '(counted_accounts.id IS NOT NULL AND sale_receipts.received_at <= ?
                    AND (counted_accounts.opening_balance_date IS NULL OR sale_receipts.received_at >= counted_accounts.opening_balance_date)) AS in_balance',
                [Carbon::now()],
            )
            ->selectRaw('SUM(receivables.gross_amount) AS gross, SUM(receivables.fee_amount) AS card_fee')
            ->selectRaw('SUM(CASE WHEN fee_entries.id IS NULL THEN 0 ELSE COALESCE(receivable_anticipation_items.fee_amount, 0) END) AS anticipation_fee')
            ->selectRaw(
                'SUM(CASE WHEN fee_accounts.id IS NOT NULL AND fee_entries.paid_at <= ?
                    AND (fee_accounts.opening_balance_date IS NULL OR fee_entries.paid_at >= fee_accounts.opening_balance_date)
                    THEN COALESCE(receivable_anticipation_items.fee_amount, 0) ELSE 0 END) AS booked_anticipation_fee',
                [Carbon::now()],
            )
            ->groupByRaw('1, 2, 3')
            ->get()
            ->map(fn (object $row): array => $this->group($row, $today));
    }

    /** @return array{status: ReceivableStatus, is_upcoming: bool, in_balance: bool, month: string, gross: Money, card_fee: Money, booked_anticipation_fee: Money, net: Money} */
    private function group(object $row, CarbonImmutable $today): array
    {
        $status = ReceivableStatus::from($row->status);
        $expected = CarbonImmutable::parse($row->expected_date);
        $gross = Money::of($row->gross);

        return [
            'status' => $status,
            'is_upcoming' => $status !== ReceivableStatus::SETTLED && $expected->greaterThanOrEqualTo($today),
            'in_balance' => (bool) $row->in_balance,
            'month' => $expected->format('Y-m'),
            'gross' => $gross,
            'card_fee' => Money::of($row->card_fee),
            'booked_anticipation_fee' => Money::of($row->booked_anticipation_fee),
            'net' => $gross->minus($row->card_fee)->minus($row->anticipation_fee),
        ];
    }
}
