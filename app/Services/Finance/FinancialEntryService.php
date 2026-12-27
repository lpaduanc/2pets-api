<?php

namespace App\Services\Finance;

use App\DataTransferObjects\Finance\PlannedFinancialInstallment;
use App\Enums\FinancialCategoryKind;
use App\Enums\FinancialEntryStatus;
use App\Enums\FinancialNature;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FinancialEntry;
use App\Models\User;
use App\Services\Commercial\CommercialScopeResolver;
use App\Services\Finance\CostCenter\CostCenterAllocator;
use App\Services\Finance\CostCenter\FinancialEntryAllocationService;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lançamento manual (receita/despesa), parcelamento, baixa e estorno da baixa — contrato
 * docs/gap-simplesvet/02-financeiro-plano-de-contas-dre.md.
 *
 * Ponto de extensão documentado para o item 09 (comissionamento interno): fechar uma comissão
 * pode lançar despesa aqui com `reference_type = commission_settlement` via `create()` — não
 * duplique a lógica de parcelamento/baixa numa classe própria.
 */
final class FinancialEntryService
{
    private const RELATIONS = ['category', 'account', 'supplier', 'paymentMethod', 'allocations.costCenter'];

    public function __construct(
        private readonly CommercialScopeResolver $scope,
        private readonly FinancialInstallmentPlanner $planner,
        private readonly FinancialEntryCashMirror $cashMirror,
        private readonly FinancialEntrySeriesEditor $seriesEditor,
        private readonly FinancialEntrySettlementCalculator $settlementCalculator,
        private readonly FinancialEntryAllocationService $allocations,
        private readonly CostCenterAllocator $allocator,
    ) {}

    /**
     * Cria 1 lançamento avulso ou N parcelas com o mesmo `series_id`. Toda parcela nasce
     * `open`: baixa é ato separado (`settle()`).
     *
     * @param  array<string, mixed>  $data
     * @return EloquentCollection<int, FinancialEntry>
     */
    public function create(User $user, array $data): EloquentCollection
    {
        $category = $this->scope->scopeQuery(FinancialCategory::query(), $user)
            ->findOrFail((int) $data['financial_category_id']);
        $this->assertEntryCategory($category, FinancialNature::from($data['nature']));

        $resolved = $data;
        $resolved['account_id'] = $this->resolveAccountId($user, $data['account_id'] ?? null);
        // Rateio explícito (PLANO 2.4) validado uma vez; cada parcela recebe os MESMOS percentuais
        // sobre o próprio valor. Sem `allocations`, vale o padrão da categoria (observer).
        $allocations = $data['allocations'] ?? null;

        if (is_array($allocations) && $allocations !== []) {
            $this->allocator->assertValid($allocations);
        }
        $ownership = $this->scope->ownershipFor($user);

        $plan = $this->planner->plan(
            (float) $data['amount'],
            max(1, (int) ($data['installments'] ?? 1)),
            CarbonImmutable::parse($data['due_date']),
            (int) ($data['interval_days'] ?? 30),
            $ownership['organization_id'],
        );

        // Coleção do Eloquent (não a de suporte que o `map` do plano devolve): o controller chama
        // `->load()` nela para devolver as parcelas com as relações — sem isto, 500.
        return DB::transaction(fn (): EloquentCollection => new EloquentCollection($plan
            ->map(fn (PlannedFinancialInstallment $installment): FinancialEntry => $this->storeWithAllocations($ownership, $category, $resolved, $installment, $allocations))
            ->all()));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(FinancialEntry $entry, User $user, array $data): FinancialEntry
    {
        abort_if($entry->status !== FinancialEntryStatus::OPEN, 422, 'Só lançamento em aberto pode ser editado diretamente.');

        if (isset($data['financial_category_id'])) {
            $category = $this->scope->scopeQuery(FinancialCategory::query(), $user)->findOrFail((int) $data['financial_category_id']);
            $this->assertEntryCategory($category, $entry->nature);
        }

        $entry->update(collect($data)->only([
            'financial_category_id', 'supplier_id', 'payment_method_id', 'description', 'due_date', 'accrual_date', 'notes',
        ])->all());

        if (isset($data['amount'])) {
            $entry->update(['amount' => round((float) $data['amount'], 2), 'net_amount' => $this->netAmountOf($entry, (float) $data['amount'])]);
        }

        // PLANO 2.4: `allocations` presente substitui o rateio (`[]`/null = "Não rateado").
        if (array_key_exists('allocations', $data)) {
            $this->allocations->replace($entry->fresh(), $data['allocations'] ?? []);
        }

        return $entry->fresh(self::RELATIONS);
    }

    /**
     * Baixa reversível. Aceita baixa parcial: `paid_amount` é o valor DESTE pagamento e soma aos
     * anteriores. A linha é travada: duas baixas simultâneas não podem partir do mesmo saldo.
     *
     * @param  array<string, mixed>  $data
     */
    public function settle(FinancialEntry $entry, User $user, array $data): FinancialEntry
    {
        return DB::transaction(function () use ($entry, $user, $data): FinancialEntry {
            $entry = FinancialEntry::query()->lockForUpdate()->findOrFail($entry->id);
            abort_if($entry->status === FinancialEntryStatus::CANCELLED, 422, 'Lançamento cancelado não recebe baixa.');
            abort_if($entry->status === FinancialEntryStatus::PAID, 422, 'Lançamento já está totalmente pago.');

            $settlement = $this->settlementCalculator->calculate($entry, $data, $this->resolveAccountId($user, $data['account_id'] ?? $entry->account_id));
            $entry->update($settlement);
            $this->cashMirror->mirrorExpense($entry->fresh(), $user, Money::of($data['paid_amount'])->toFloat(), $settlement['paid_at']);

            return $entry->fresh(self::RELATIONS);
        });
    }

    public function unsettle(FinancialEntry $entry): FinancialEntry
    {
        abort_if($entry->status === FinancialEntryStatus::CANCELLED, 422, 'Lançamento cancelado não tem baixa para estornar.');
        $entry->update(['status' => FinancialEntryStatus::OPEN, 'paid_at' => null, 'paid_amount' => null]);

        return $entry->fresh(self::RELATIONS);
    }

    public function cancel(FinancialEntry $entry): FinancialEntry
    {
        abort_if($entry->status === FinancialEntryStatus::PAID, 422, 'Lançamento pago não pode ser cancelado; estorne a baixa primeiro.');
        $entry->update(['status' => FinancialEntryStatus::CANCELLED]);

        return $entry;
    }

    /**
     * "Editar a parcela 3 com replicar para as próximas" — delega a `FinancialEntrySeriesEditor`
     * (concern próprio, ver a classe para a regra completa).
     *
     * @param  array<string, mixed>  $changes
     * @return Collection<int, FinancialEntry>
     */
    public function updateSeriesFrom(string $seriesId, int $fromInstallment, User $user, array $changes): Collection
    {
        return $this->seriesEditor->updateFrom($seriesId, $fromInstallment, $user, $changes);
    }

    /**
     * @param  array{organization_id: int|null, professional_id: int}  $ownership
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>|null  $allocations
     */
    private function storeWithAllocations(array $ownership, FinancialCategory $category, array $data, PlannedFinancialInstallment $installment, ?array $allocations): FinancialEntry
    {
        if ($allocations === null) {
            return $this->store($ownership, $category, $data, $installment);
        }

        $entry = $this->store($ownership, $category, $data, $installment, skipDefault: true);
        $this->allocations->replace($entry, $allocations);

        return $entry;
    }

    /**
     * @param  array{organization_id: int|null, professional_id: int}  $ownership
     * @param  array<string, mixed>  $data  já com `account_id` resolvido no escopo
     */
    private function store(array $ownership, FinancialCategory $category, array $data, PlannedFinancialInstallment $installment, bool $skipDefault = false): FinancialEntry
    {
        $entry = new FinancialEntry;
        $entry->skipDefaultAllocation = $skipDefault;
        $entry->fill([
            'financial_category_id' => $category->id,
            'account_id' => $data['account_id'],
            'supplier_id' => $data['supplier_id'] ?? null,
            'payment_method_id' => $data['payment_method_id'] ?? null,
            'description' => $data['description'],
            'nature' => $data['nature'],
            'due_date' => $installment->dueDate->toDateString(),
            'accrual_date' => $data['accrual_date'] ?? $installment->dueDate->toDateString(),
            'amount' => round($installment->amount, 2),
            'net_amount' => round($installment->amount, 2),
            'status' => FinancialEntryStatus::OPEN,
            'series_id' => $installment->seriesId,
            'installment_number' => $installment->seriesId === null ? null : $installment->number,
            'installment_total' => $installment->seriesId === null ? null : $installment->total,
            'reference_type' => 'manual',
            'notes' => $data['notes'] ?? null,
            'created_by' => $ownership['professional_id'],
        ] + $ownership)->save();

        return $entry;
    }

    private function netAmountOf(FinancialEntry $entry, float $amount): float
    {
        return round($amount - (float) $entry->discount + (float) $entry->fine + (float) $entry->interest, 2);
    }

    private function assertEntryCategory(FinancialCategory $category, FinancialNature $nature): void
    {
        abort_if($category->kind === FinancialCategoryKind::GROUP, 422, 'Categoria de grupo não recebe lançamento; escolha uma categoria-folha.');
        abort_if($category->nature !== $nature, 422, 'A natureza do lançamento não corresponde à categoria escolhida.');
    }

    private function resolveAccountId(User $user, mixed $accountId): ?int
    {
        if ($accountId === null) {
            return null;
        }

        return $this->scope->scopeQuery(FinancialAccount::query(), $user)->findOrFail((int) $accountId)->getKey();
    }
}
