<?php

namespace App\Services\Insights\Business;

use App\Enums\BusinessInsightRange;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Services\Dashboard\ProfessionalScopeResolver;
use App\Support\BusinessClock;

/**
 * `GET professional/business-insights` — a tela Business Insight inteira. Só número calculado do
 * banco: o que não dá para calcular vem `null` e a tela diz isso, nunca um valor de exemplo.
 *
 * Mesmo recorte de pessoas do painel: o dono vê a equipe, os demais veem o próprio.
 */
final class BusinessInsightsService
{
    private const LOW_STOCK_NAMES = 3;

    public function __construct(
        private readonly ProfessionalScopeResolver $scope,
        private readonly BusinessRevenueInsight $revenue,
        private readonly BusinessClientsInsight $clients,
        private readonly BusinessAgendaInsight $agenda,
        private readonly BusinessServicesInsight $services,
    ) {}

    /** @return array<string, mixed> */
    public function build(User $user, BusinessInsightRange $range): array
    {
        $ids = $this->scope->resolve($user)->professionalIds;
        $today = BusinessClock::today();

        return [
            'revenue' => $this->revenue->monthToDate($ids, $today) + ['months' => $this->revenue->byMonth($ids, $range, $today)],
            'clients' => $this->clients->collect($ids, $today),
            'occupancy' => $this->agenda->occupancy($ids, $today),
            'peak_hours' => $this->agenda->peakHours($ids, $today),
            'services' => $this->services->collect($ids, $today),
            'rating' => $this->rating($ids),
            'low_stock' => $this->lowStock($ids),
            'range' => $range->value,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  list<int>  $professionalIds
     * @return array{average: ?float, count: int}
     */
    private function rating(array $professionalIds): array
    {
        $row = Review::query()->whereIn('professional_id', $professionalIds)->where('is_visible', true)
            ->selectRaw('AVG(rating) AS average, COUNT(*) AS total')->toBase()->first();

        return ['average' => $row->average === null ? null : round((float) $row->average, 1), 'count' => (int) $row->total];
    }

    /**
     * Só produto com mínimo definido: sem ele, todo item zerado viraria alerta.
     *
     * @param  list<int>  $professionalIds
     * @return array{count: int, names: list<string>}
     */
    private function lowStock(array $professionalIds): array
    {
        $query = Product::query()->whereIn('professional_id', $professionalIds)->where('is_active', true)->where('min_stock', '>', 0)->lowStock();

        return [
            'count' => (clone $query)->count(),
            'names' => $query->orderByRaw('stock_quantity / min_stock')->orderBy('name')->limit(self::LOW_STOCK_NAMES)->pluck('name')->all(),
        ];
    }
}
