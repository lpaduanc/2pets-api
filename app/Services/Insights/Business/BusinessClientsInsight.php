<?php

namespace App\Services\Insights\Business;

use App\Enums\AppointmentStatus;
use App\Enums\SaleKind;
use App\Enums\SaleStatus;
use App\Models\Appointment;
use App\Models\Sale;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Clientes novos e sem retorno, pela primeira e pela última visita. Visita é atendimento que
 * aconteceu ou compra: agendamento futuro ou cancelado não conta como retorno.
 */
final class BusinessClientsInsight
{
    public const INACTIVE_AFTER_MONTHS = 6;

    /**
     * @param  list<int>  $professionalIds
     * @return array{new: int, new_previous: int, change_percent: ?int, total: int, inactive: int, inactive_after_months: int}
     */
    public function collect(array $professionalIds, CarbonImmutable $today): array
    {
        $month = $today->startOfMonth();
        $previousMonth = $month->subMonth();

        $row = DB::query()->fromSub($this->visitsPerClient($professionalIds, $today), 'clients')->selectRaw(
            'COUNT(*) AS total,
             COUNT(*) FILTER (WHERE first_visit >= ?) AS new_clients,
             COUNT(*) FILTER (WHERE first_visit BETWEEN ? AND ?) AS new_previous,
             COUNT(*) FILTER (WHERE last_visit < ?) AS inactive',
            [
                $month->toDateString(),
                $previousMonth->toDateString(), $today->subMonthNoOverflow()->toDateString(),
                $today->subMonthsNoOverflow(self::INACTIVE_AFTER_MONTHS)->toDateString(),
            ]
        )->first();

        return [
            'new' => (int) $row->new_clients,
            'new_previous' => (int) $row->new_previous,
            'change_percent' => BusinessInsightMath::changePercent((float) $row->new_clients, (float) $row->new_previous),
            'total' => (int) $row->total,
            'inactive' => (int) $row->inactive,
            'inactive_after_months' => self::INACTIVE_AFTER_MONTHS,
        ];
    }

    /** @param  list<int>  $professionalIds */
    private function visitsPerClient(array $professionalIds, CarbonImmutable $today): \Illuminate\Database\Query\Builder
    {
        $appointments = Appointment::query()
            ->whereIn('professional_id', $professionalIds)
            ->whereNotNull('client_id')
            ->whereNotIn('status', [AppointmentStatus::CANCELLED->value, AppointmentStatus::NO_SHOW->value])
            ->where('appointment_date', '<', $today->addDay()->toDateString())
            ->selectRaw('client_id, appointment_date::date AS visited_on');

        $sales = Sale::query()
            ->whereIn('professional_id', $professionalIds)
            ->whereNotNull('client_id')
            ->where('kind', SaleKind::SALE->value)
            ->where('status', '!=', SaleStatus::CANCELLED->value)
            ->whereNotNull('sold_at')
            ->selectRaw("client_id, (sold_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date AS visited_on", [BusinessClock::timezone()]);

        return DB::query()
            ->fromSub($appointments->toBase()->unionAll($sales->toBase()), 'visits')
            ->groupBy('client_id')
            ->selectRaw('client_id, MIN(visited_on) AS first_visit, MAX(visited_on) AS last_visit');
    }
}
