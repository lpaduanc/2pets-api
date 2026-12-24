<?php

namespace Tests\Unit\Medication;

use App\Support\Medication\DoseSchedule;
use App\Support\Medication\TreatmentDuration;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Horários em UTC: São Paulo é UTC-3 em 2027. */
class DoseScheduleTest extends TestCase
{
    public function test_night_dose_falls_on_the_next_utc_day(): void
    {
        $schedule = DoseSchedule::make('2027-03-10', '23:00', 24);

        $this->assertSame(['2027-03-11T02:00:00Z'], $this->localDay($schedule, '2027-03-10'));
        $this->assertSame(['2027-03-12T02:00:00Z'], $this->localDay($schedule, '2027-03-11'));
    }

    public function test_interval_crossing_midnight(): void
    {
        $schedule = DoseSchedule::make('2027-03-10', '20:00', 8);

        $this->assertSame(['2027-03-10T23:00:00Z'], $this->localDay($schedule, '2027-03-10'));
        $this->assertSame(
            ['2027-03-11T07:00:00Z', '2027-03-11T15:00:00Z', '2027-03-11T23:00:00Z'],
            $this->localDay($schedule, '2027-03-11'),
        );
    }

    public function test_every_other_day(): void
    {
        $schedule = DoseSchedule::make('2027-03-10', '08:00', 48);

        $this->assertSame(['2027-03-10T11:00:00Z'], $this->localDay($schedule, '2027-03-10'));
        $this->assertSame([], $this->localDay($schedule, '2027-03-11'));
        $this->assertSame(['2027-03-12T11:00:00Z'], $this->localDay($schedule, '2027-03-12'));
    }

    public function test_end_date_is_inclusive_until_the_end_of_the_local_day(): void
    {
        $schedule = DoseSchedule::make('2027-03-10', '23:00', 12, '2027-03-11');

        $this->assertCount(2, $this->localDay($schedule, '2027-03-11'));
        $this->assertSame([], $this->localDay($schedule, '2027-03-12'));
        $this->assertNull($schedule->nextAfter($this->utc('2027-03-12 02:00:00')));
        $this->assertFalse($schedule->includes($this->utc('2027-03-12 14:00:00')));
    }

    public function test_midnight_dose_does_not_belong_to_the_day_before(): void
    {
        $schedule = DoseSchedule::make('2027-03-10', '12:00', 12, '2027-03-10');

        $this->assertSame(['2027-03-10T15:00:00Z'], $this->localDay($schedule, '2027-03-10'));
        $this->assertNull($schedule->nextAfter($this->utc('2027-03-10 15:00:00')));
    }

    public function test_future_start_has_no_dose_before_the_first_one(): void
    {
        $schedule = DoseSchedule::make('2027-03-20', '08:00', 8);

        $this->assertSame([], $this->localDay($schedule, '2027-03-19'));
        $this->assertFalse($schedule->includes($this->utc('2027-03-20 03:00:00')));
        $this->assertNull($schedule->dueWithin($this->utc('2027-03-20 10:59:59'), 30));
        $this->assertSame('2027-03-20T11:00:00Z', $schedule->nextAfter($this->utc('2027-03-01 00:00:00'))->toIso8601ZuluString());
    }

    public function test_daily_dose_keeps_its_wall_time_after_the_old_daylight_saving(): void
    {
        // Início no horário de verão de 2018 (UTC-2).
        $schedule = DoseSchedule::make('2018-12-01', '08:00', 24);

        $this->assertSame('2018-12-01T10:00:00Z', $schedule->nextAfter($this->utc('2018-11-01'))->toIso8601ZuluString());
        $this->assertSame(['2027-03-10T11:00:00Z'], $this->localDay($schedule, '2027-03-10'));
    }

    public function test_due_window_is_open_at_the_start_and_closed_at_the_end(): void
    {
        $schedule = DoseSchedule::make('2027-03-10', '08:00', 8);

        $this->assertNull($schedule->dueWithin($this->utc('2027-03-10 10:59:59'), 30));
        $this->assertNotNull($schedule->dueWithin($this->utc('2027-03-10 11:00:00'), 30));
        $this->assertNotNull($schedule->dueWithin($this->utc('2027-03-10 11:29:59'), 30));
        $this->assertNull($schedule->dueWithin($this->utc('2027-03-10 11:30:00'), 30));
    }

    public function test_last_dose_of_the_treatment_is_still_due_after_midnight(): void
    {
        $schedule = DoseSchedule::make('2027-03-10', '23:50', 24, '2027-03-10');

        $this->assertSame('2027-03-11T02:50:00Z', $schedule->dueWithin($this->utc('2027-03-11 03:05:00'), 30)?->toIso8601ZuluString());
    }

    public function test_only_exact_doses_are_included(): void
    {
        $schedule = DoseSchedule::make('2027-03-10', '08:00', 6);

        $this->assertTrue($schedule->includes($this->utc('2027-03-10 17:00:00')));
        $this->assertFalse($schedule->includes($this->utc('2027-03-10 17:01:00')));
        $this->assertFalse($schedule->includes($this->utc('2027-03-10 05:00:00')));
    }

    #[DataProvider('durations')]
    public function test_treatment_duration(?string $text, ?int $days): void
    {
        $this->assertSame($days, TreatmentDuration::days($text));
    }

    /** @return array<string, array{?string, ?int}> */
    public static function durations(): array
    {
        return [
            'dias' => ['7 dias', 7],
            'um dia' => ['1 dia', 1],
            'por' => ['Por 10 (dez) dias, com alimento', 10],
            'faixa' => ['7 a 10 dias', null],
            'intervalo' => ['a cada 2 dias', null],
            'alternado' => ['1 dia sim, outro não', null],
            'zero' => ['0 dias', null],
            'semanas' => ['2 semanas', null],
            'gigante' => ['99999999999999999999 dias', null],
            'texto' => ['até reavaliação', null],
            'vazio' => [null, null],
        ];
    }

    /** @return list<string> */
    private function localDay(DoseSchedule $schedule, string $day): array
    {
        $from = CarbonImmutable::parse($day, 'America/Sao_Paulo');

        return array_map(
            fn (CarbonImmutable $dose): string => $dose->toIso8601ZuluString(),
            $schedule->between($from, $from->addDay()),
        );
    }

    private function utc(string $instant): CarbonImmutable
    {
        return CarbonImmutable::parse($instant, 'UTC');
    }
}
