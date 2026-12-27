<?php

namespace App\Services\Commercial;

use App\Enums\CashMovementType;
use App\Enums\FinancialEntryStatus;
use App\Enums\FinancialNature;
use App\Models\FinancialEntry;
use App\Models\SaleReturn;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * As linhas que compõem o saldo de uma conta, de três livros — contratos docs/gap-simplesvet/02 e 04:
 *  1. `cash_register_movements`: tudo o que passou pelo caixa;
 *  2. `financial_entries` pagos (no todo ou em parte) com conta: a despesa paga pelo banco, a
 *     receita avulsa recebida nele;
 *  3. `financial_transfers`: sai de uma conta, entra na outra.
 *
 * O mesmo dinheiro nunca entra duas vezes:
 *  - baixa em dinheiro espelhada na gaveta (`FinancialEntryCashMirror`): vale o LANÇAMENTO, e o
 *    movimento espelhado fica de fora. O estorno da baixa limpa o lançamento, mas não desfaz o
 *    movimento, que é append-only;
 *  - venda, fatura e encargo de crediário (`COUNTED_BY_CASH_REGISTER`): vale o movimento do caixa;
 *  - devolução em dinheiro: vale o movimento; sem caixa aberto não há movimento, e vale o lançamento.
 *
 * Linha anterior à data do saldo inicial fica de fora: o saldo inicial JÁ a contém.
 */
final class AccountLedgerQuery
{
    /** Referências de lançamento cujo dinheiro já está em `cash_register_movements`. */
    private const COUNTED_BY_CASH_REGISTER = ['sale', 'sale_cancellation', 'sale_payment_reversal', 'invoice', 'invoice_refund', 'client_credit_payment'];

    private const SALE_RETURN = 'sale_return';

    /**
     * Colunas: `source`, `source_id`, `account_id`, `occurred_at`, `type`, `description`,
     * `payment_method_id`, `amount` (com sinal).
     *
     * @param  list<int>  $accountIds
     */
    public function lines(array $accountIds, \DateTimeInterface $until): Builder
    {
        $lines = $this->cashMovements()
            ->unionAll($this->paidEntries())
            ->unionAll($this->transfers('from_account_id', 'transfer_out', '-amount'))
            ->unionAll($this->transfers('to_account_id', 'transfer_in', 'amount'));

        return DB::query()->fromSub($lines, 'ledger')
            ->join('financial_accounts', 'financial_accounts.id', '=', 'ledger.account_id')
            ->whereIn('ledger.account_id', $accountIds)
            ->where('ledger.occurred_at', '<=', $until)
            ->where(fn (Builder $query) => $query->whereNull('financial_accounts.opening_balance_date')
                ->orWhereColumn('ledger.occurred_at', '>=', 'financial_accounts.opening_balance_date'))
            ->select('ledger.*');
    }

    private function cashMovements(): Builder
    {
        $outgoing = array_filter(CashMovementType::cases(), fn (CashMovementType $type): bool => $type->signFor() < 0);
        $placeholders = implode(',', array_fill(0, count($outgoing), '?'));

        return DB::table('cash_register_movements')
            ->whereNotNull('account_id')
            ->where(fn (Builder $query) => $query->whereNull('reference_type')->orWhere('reference_type', '!=', FinancialEntry::class))
            ->selectRaw("'movement' AS source, id AS source_id, account_id, occurred_at, type, description, payment_method_id")
            ->selectRaw("CASE WHEN type IN ({$placeholders}) THEN -amount ELSE amount END AS amount", array_column($outgoing, 'value'));
    }

    private function paidEntries(): Builder
    {
        return DB::table('financial_entries')
            ->whereNotNull('account_id')
            ->whereNotNull('paid_at')
            ->whereNull('deleted_at')
            ->whereIn('status', [FinancialEntryStatus::PAID->value, FinancialEntryStatus::PARTIALLY_PAID->value])
            ->where(fn (Builder $query) => $query->whereNull('reference_type')->orWhereNotIn('reference_type', self::COUNTED_BY_CASH_REGISTER))
            ->whereNotExists(fn (Builder $query) => $query->from('cash_register_movements')
                ->where('financial_entries.reference_type', self::SALE_RETURN)
                ->where('cash_register_movements.reference_type', SaleReturn::class)
                ->whereColumn('cash_register_movements.reference_id', 'financial_entries.reference_id'))
            ->selectRaw("'entry' AS source, id AS source_id, account_id, paid_at AS occurred_at, nature AS type, description, payment_method_id")
            ->selectRaw('CASE WHEN nature = ? THEN -paid_amount ELSE paid_amount END AS amount', [FinancialNature::EXPENSE->value]);
    }

    private function transfers(string $accountColumn, string $type, string $amount): Builder
    {
        return DB::table('financial_transfers')
            ->selectRaw("'{$type}' AS source, id AS source_id, {$accountColumn} AS account_id, occurred_at, '{$type}' AS type")
            ->selectRaw("COALESCE(description, '') AS description, CAST(NULL AS BIGINT) AS payment_method_id, {$amount} AS amount");
    }
}
