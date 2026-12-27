<?php

namespace App\Services\Insights\Business;

use App\Enums\AppointmentStatus;
use App\Enums\SaleKind;
use App\Enums\SaleStatus;
use App\Models\Appointment;
use App\Models\SaleItem;
use App\Models\Service;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Serviços realizados: atendimento concluído + serviço vendido no balcão. Item de venda ligado a
 * um atendimento já contado fica de fora, senão a mesma consulta valeria por duas.
 */
final class BusinessServicesInsight
{
    public const WINDOW_DAYS = 30;

    private const TOP_LIMIT = 5;

    private const RISING_LIMIT = 2;

    /** De 3 para 6 é +100% e não quer dizer nada. */
    private const RISING_MIN_COUNT = 10;

    /**
     * @param  list<int>  $professionalIds
     * @return array{top: list<array{name: string, count: int}>, rising: list<array{name: string, count: int, change_percent: int}>, days: int}
     */
    public function collect(array $professionalIds, CarbonImmutable $today): array
    {
        $rows = $this->countsPerService($professionalIds, $today);

        return [
            'top' => $rows->filter(fn (object $row): bool => (int) $row->current > 0)->take(self::TOP_LIMIT)
                ->map(fn (object $row): array => ['name' => (string) $row->name, 'count' => (int) $row->current])->values()->all(),
            'rising' => $this->rising($rows),
            'days' => self::WINDOW_DAYS,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return list<array{name: string, count: int, change_percent: int}>
     */
    private function rising(\Illuminate\Support\Collection $rows): array
    {
        return $rows
            ->filter(fn (object $row): bool => (int) $row->current >= self::RISING_MIN_COUNT)
            ->map(fn (object $row): array => [
                'name' => (string) $row->name,
                'count' => (int) $row->current,
                'change_percent' => BusinessInsightMath::changePercent((float) $row->current, (float) $row->previous) ?? 0,
            ])
            ->filter(fn (array $row): bool => $row['change_percent'] > 0)
            ->sortByDesc('change_percent')->take(self::RISING_LIMIT)->values()->all();
    }

    /**
     * @param  list<int>  $professionalIds
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function countsPerService(array $professionalIds, CarbonImmutable $today): \Illuminate\Support\Collection
    {
        $end = $today->addDay()->toDateString();
        $middle = $today->addDay()->subDays(self::WINDOW_DAYS)->toDateString();
        $start = $today->addDay()->subDays(self::WINDOW_DAYS * 2)->toDateString();

        $counts = DB::query()
            ->fromSub($this->appointments($professionalIds, $start, $end)->unionAll($this->counterSales($professionalIds, $start, $end)), 'performed')
            ->groupBy('service_id')
            ->selectRaw(
                'service_id, COALESCE(SUM(quantity) FILTER (WHERE performed_on >= ?), 0) AS current,
                 COALESCE(SUM(quantity) FILTER (WHERE performed_on < ?), 0) AS previous',
                [$middle, $middle]
            );

        // Soma antes de buscar o nome: juntar com `services` primeiro lia o catálogo de todas as clínicas.
        return DB::query()
            ->fromSub($counts, 'counts')
            ->join('services', 'services.id', '=', 'counts.service_id')
            ->select('services.name', 'counts.current', 'counts.previous')
            ->orderByDesc('current')->orderBy('services.name')
            ->get();
    }

    /** @param  list<int>  $professionalIds */
    private function appointments(array $professionalIds, string $start, string $end): Builder
    {
        return Appointment::query()
            ->whereIn('professional_id', $professionalIds)
            ->whereNotNull('service_id')
            ->where('appointment_date', '>=', $start)->where('appointment_date', '<', $end)
            ->where('status', AppointmentStatus::COMPLETED->value)
            ->selectRaw('service_id, appointment_date::date AS performed_on, 1 AS quantity')
            ->toBase();
    }

    /** @param  list<int>  $professionalIds */
    private function counterSales(array $professionalIds, string $start, string $end): Builder
    {
        return SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('appointments', 'appointments.id', '=', 'sale_items.appointment_id')
            ->whereNull('sales.deleted_at')
            ->whereIn('sales.professional_id', $professionalIds)
            ->where('sales.kind', SaleKind::SALE->value)
            ->where('sales.status', SaleStatus::PAID->value)
            // `sold_at` é instante UTC; o dia da venda é o de Brasília.
            ->where('sales.sold_at', '>=', BusinessClock::instantOf(CarbonImmutable::parse($start, BusinessClock::timezone())))
            ->where('sales.sold_at', '<', BusinessClock::instantOf(CarbonImmutable::parse($end, BusinessClock::timezone())))
            ->where('sale_items.sellable_type', Service::class)
            ->whereRaw('NOT COALESCE(appointments.service_id = sale_items.sellable_id AND appointments.status = ?, false)', [AppointmentStatus::COMPLETED->value])
            ->selectRaw("sale_items.sellable_id AS service_id, (sales.sold_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date AS performed_on, sale_items.quantity", [BusinessClock::timezone()])
            ->toBase();
    }
}
