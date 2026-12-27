<?php

namespace App\Services\Commercial;

use App\Enums\CashMovementType;
use App\Enums\FinancialNature;
use App\Models\FinancialAccount;
use App\Models\PaymentMethod;
use App\Support\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Saldo de conta — contrato docs/gap-simplesvet/04-contas-bancarias-conciliacao-cartoes.md.
 *
 * O saldo é SEMPRE derivado, nunca uma coluna: saldo inicial + movimentos até a data de corte.
 * Uma coluna `balance` mutável desanda no primeiro movimento que falhar no meio de uma
 * transação e nunca mais bate com o extrato — ver a nota da migration.
 *
 * O que conta como movimento (caixa, lançamentos pagos, transferências) e como o mesmo dinheiro
 * não entra duas vezes está em `AccountLedgerQuery` — a única fonte do saldo e do extrato.
 *
 * `sale_receipts` NÃO é somada de propósito: todo recebimento que entra em caixa já vira um
 * `cash_register_movements` de tipo `sale_receipt` (`SaleService::mirrorReceiptInCashRegister`).
 */
final class AccountBalanceService
{
    public function __construct(private readonly AccountLedgerQuery $ledger) {}

    /** Saldo da conta na data informada (inclusive). Sem data, saldo de agora. */
    public function balance(FinancialAccount $account, ?\DateTimeInterface $at = null): float
    {
        return $this->balancesFor([$account], $at)[$account->id];
    }

    /**
     * Saldo de várias contas de uma vez, para a listagem com a coluna "Saldo". Evita o N+1 que
     * chamar `balance()` num `map()` produziria — a tela lista todas as contas da clínica.
     *
     * @param  iterable<FinancialAccount>  $accounts
     * @return array<int, float> chave = account_id
     */
    public function balancesFor(iterable $accounts, ?\DateTimeInterface $at = null): array
    {
        $accounts = collect($accounts);
        $cutoff = $at === null ? Carbon::now() : Carbon::instance($at)->endOfDay();

        $totals = $this->ledger->lines($accounts->pluck('id')->all(), $cutoff)
            ->groupBy('ledger.account_id')
            ->select('ledger.account_id')
            ->selectRaw('SUM(ledger.amount) AS total')
            ->pluck('total', 'account_id');

        return $accounts->mapWithKeys(fn (FinancialAccount $account): array => [
            $account->id => Money::of($account->opening_balance)->plus($totals[$account->id] ?? 0)->toFloat(),
        ])->all();
    }

    /**
     * Extrato: as linhas que compõem o saldo, com saldo acumulado a cada movimento. É o que a
     * tela de conta mostra quando se clica no saldo — sem isso, "R$ 4.312,80" é um número sem
     * explicação.
     *
     * @return array<int, array<string, mixed>>
     */
    public function statement(FinancialAccount $account, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $running = Money::of($this->balance($account, Carbon::instance($from)->subDay()));
        $lines = $this->ledger->lines([$account->id], Carbon::instance($to)->endOfDay())
            ->where('ledger.occurred_at', '>=', Carbon::instance($from)->startOfDay())
            ->orderBy('ledger.occurred_at')
            ->orderBy('ledger.source')
            ->orderBy('ledger.source_id')
            ->get();
        $methods = $this->methodNames($lines);

        return $lines->map(function (object $line) use (&$running, $methods): array {
            $running = $running->plus($line->amount);

            return [
                // Ids de livros diferentes se repetem; o prefixo mantém a linha única na lista.
                'id' => $line->source === 'movement' ? (int) $line->source_id : "{$line->source}-{$line->source_id}",
                'occurred_at' => Carbon::parse($line->occurred_at)->toIso8601String(),
                'type' => $line->type,
                'type_label' => $this->label($line),
                'description' => $line->description === '' ? $this->label($line) : $line->description,
                'payment_method' => $methods[$line->payment_method_id] ?? null,
                'amount' => Money::of($line->amount)->toFloat(),
                'balance_after' => $running->toFloat(),
            ];
        })->all();
    }

    /**
     * @param  Collection<int, object>  $lines
     * @return Collection<int, string>
     */
    private function methodNames(Collection $lines): Collection
    {
        return PaymentMethod::query()->whereIn('id', $lines->pluck('payment_method_id')->filter()->unique())->pluck('name', 'id');
    }

    private function label(object $line): string
    {
        return match ($line->source) {
            'entry' => FinancialNature::from($line->type) === FinancialNature::EXPENSE ? 'Despesa paga' : 'Receita recebida',
            'transfer_out' => 'Transferência enviada',
            'transfer_in' => 'Transferência recebida',
            default => CashMovementType::from($line->type)->label(),
        };
    }
}
