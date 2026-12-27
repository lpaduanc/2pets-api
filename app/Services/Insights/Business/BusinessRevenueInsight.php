<?php

namespace App\Services\Insights\Business;

use App\Enums\BusinessInsightRange;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Services\Finance\FinancialOverviewService;
use App\Support\BusinessClock;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Faturamento = dinheiro que entrou: fatura paga + recebimento de venda, a mesma soma do painel.
 */
final class BusinessRevenueInsight
{
    public function __construct(private readonly FinancialOverviewService $financial) {}

    /**
     * O mês em curso é comparado com os MESMOS dias do mês anterior: contra o mês cheio, todo
     * começo de mês pareceria uma queda.
     *
     * @param  list<int>  $professionalIds
     * @return array{current: string, previous: string, change_percent: ?int}
     */
    public function monthToDate(array $professionalIds, CarbonImmutable $today): array
    {
        $current = $this->total($professionalIds, $today->startOfMonth(), $today);
        $previous = $this->total($professionalIds, $today->startOfMonth()->subMonth(), $today->subMonthNoOverflow());

        return [
            'current' => $current->toString(),
            'previous' => $previous->toString(),
            'change_percent' => BusinessInsightMath::changePercent($current->toFloat(), $previous->toFloat()),
        ];
    }

    /**
     * @param  list<int>  $professionalIds
     * @return list<array{month: string, total: string}>
     */
    public function byMonth(array $professionalIds, BusinessInsightRange $range, CarbonImmutable $today): array
    {
        $months = [];

        for ($month = $range->firstMonth($today); $month->lessThanOrEqualTo($today); $month = $month->addMonth()) {
            $months[] = [
                'month' => $month->format('Y-m'),
                'total' => $this->total($professionalIds, $month, $month->endOfMonth())->toString(),
            ];
        }

        return $months;
    }

    /** @param  list<int>  $professionalIds */
    private function total(array $professionalIds, CarbonImmutable $firstDay, CarbonImmutable $lastDay): Money
    {
        $invoices = Invoice::query()
            ->whereIn('professional_id', $professionalIds)
            ->where('status', InvoiceStatus::PAID->value)
            ->whereRaw('COALESCE(payment_date, issue_date) BETWEEN ? AND ?', [$firstDay->toDateString(), $lastDay->toDateString()])
            ->sum('total');

        // `received_at` é instante UTC; o dia do recebimento é o de Brasília.
        $sales = $this->financial->saleReceiptsTotal(
            $professionalIds,
            BusinessClock::instantOf($firstDay->startOfDay()),
            BusinessClock::instantOf($lastDay->endOfDay()),
        );

        return Money::of((string) $invoices)->plus(Money::of($sales));
    }
}
