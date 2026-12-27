<?php

namespace App\Services\Insights\Business;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** Ocupação da agenda e janela mais procurada. Agenda e disponibilidade são hora de parede. */
final class BusinessAgendaInsight
{
    public const OCCUPANCY_DAYS = 30;

    public const PEAK_DAYS = 90;

    private const PEAK_WINDOW_HOURS = 3;

    /** Com poucos horários marcados, "pico" seria coincidência. */
    private const PEAK_MIN_APPOINTMENTS = 10;

    /**
     * Minutos marcados ÷ minutos de agenda aberta. `null` quando ninguém cadastrou horário.
     *
     * @param  list<int>  $professionalIds
     * @return array{percent: ?int, days: int}
     */
    public function occupancy(array $professionalIds, CarbonImmutable $today): array
    {
        $from = $today->subDays(self::OCCUPANCY_DAYS);
        $booked = (float) $this->appointments($professionalIds, $from, $today)->sum('duration');
        $percent = BusinessInsightMath::percent($booked, $this->openMinutes($professionalIds, $from));

        return ['percent' => $percent === null ? null : min(100, $percent), 'days' => self::OCCUPANCY_DAYS];
    }

    /**
     * @param  list<int>  $professionalIds
     * @return array{start_hour: int, end_hour: int, share_percent: ?int, days: int}|null
     */
    public function peakHours(array $professionalIds, CarbonImmutable $today): ?array
    {
        $byHour = $this->appointments($professionalIds, $today->subDays(self::PEAK_DAYS), $today)
            ->whereNotNull('appointment_time')
            ->selectRaw('EXTRACT(HOUR FROM appointment_time)::int AS hour, COUNT(*) AS total')
            ->groupBy('hour')
            ->toBase()->pluck('total', 'hour');

        if ($byHour->sum() < self::PEAK_MIN_APPOINTMENTS) {
            return null;
        }

        $windows = collect(range(0, 24 - self::PEAK_WINDOW_HOURS))->mapWithKeys(fn (int $start): array => [
            $start => collect(range($start, $start + self::PEAK_WINDOW_HOURS - 1))->sum(fn (int $hour): int => (int) $byHour->get($hour, 0)),
        ]);
        $start = (int) $windows->search($windows->max());

        return [
            'start_hour' => $start,
            'end_hour' => $start + self::PEAK_WINDOW_HOURS,
            'share_percent' => BusinessInsightMath::percent((float) $windows->max(), (float) $byHour->sum()),
            'days' => self::PEAK_DAYS,
        ];
    }

    /** @param  list<int>  $professionalIds */
    private function appointments(array $professionalIds, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Appointment::query()
            ->whereIn('professional_id', $professionalIds)
            ->whereNotIn('status', [AppointmentStatus::CANCELLED->value, AppointmentStatus::NO_SHOW->value])
            ->where('appointment_date', '>=', $from->toDateString())
            ->where('appointment_date', '<', $to->toDateString());
    }

    /** @param  list<int>  $professionalIds */
    private function openMinutes(array $professionalIds, CarbonImmutable $from): float
    {
        $minutesByWeekday = Availability::query()
            ->whereIn('professional_id', $professionalIds)
            ->where('is_active', true)
            ->selectRaw('day_of_week, SUM(EXTRACT(EPOCH FROM (end_time - start_time)) / 60) AS minutes')
            ->groupBy('day_of_week')
            ->toBase()->pluck('minutes', 'day_of_week');

        return (float) collect(range(0, self::OCCUPANCY_DAYS - 1))
            ->sum(fn (int $offset): float => (float) $minutesByWeekday->get($from->addDays($offset)->dayOfWeek, 0));
    }
}
