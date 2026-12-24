<?php

namespace App\Support\Medication;

use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Agenda de doses calculada: 1ª dose = data de início + horário; depois a cada N horas, até o fim
 * do dia de término (inclusive) ou sem fim.
 *
 * A conta é feita no horário de parede de São Paulo, não em UTC: um remédio diário iniciado no
 * horário de verão de 2018 continua às 08:00, e não às 07:00. O índice da dose sai por divisão,
 * sem percorrer a agenda desde o início.
 */
final readonly class DoseSchedule
{
    /** Intervalos que o tutor pode escolher (contrato do lembrete de remédio). */
    public const ALLOWED_INTERVAL_HOURS = [4, 6, 8, 12, 24, 48];

    private const WALL = 'UTC';

    private function __construct(
        private CarbonImmutable $firstWallTime,
        private int $intervalSeconds,
        private ?CarbonImmutable $endWallTime,
    ) {}

    public static function make(string $startDate, string $firstDoseTime, int $intervalHours, ?string $endDate = null): self
    {
        return new self(
            CarbonImmutable::parse("{$startDate} {$firstDoseTime}", self::WALL),
            $intervalHours * CarbonInterface::SECONDS_PER_MINUTE * CarbonInterface::MINUTES_PER_HOUR,
            $endDate === null ? null : CarbonImmutable::parse($endDate, self::WALL)->startOfDay()->addDay(),
        );
    }

    /** Primeira dose depois do instante. */
    public function nextAfter(CarbonInterface $instant): ?CarbonImmutable
    {
        return $this->doseAt(max(0, $this->lastIndexUpTo($instant) + 1));
    }

    /** A dose em (instante - minutos, instante]. O menor intervalo é de 4 h, então há no máximo uma. */
    public function dueWithin(CarbonInterface $instant, int $minutes): ?CarbonImmutable
    {
        $index = $this->lastIndexUpTo($instant);
        $dose = $index < 0 ? null : $this->doseAt($index);
        $windowStart = CarbonImmutable::instance($instant)->subMinutes($minutes);

        return $dose !== null && $dose->gt($windowStart) ? $dose : null;
    }

    /** @return list<CarbonImmutable> doses em [de, até) */
    public function between(CarbonInterface $from, CarbonInterface $until): array
    {
        $doses = [];
        $dose = $this->nextAfter(CarbonImmutable::instance($from)->subSecond());

        while ($dose !== null && $dose->lt($until)) {
            $doses[] = $dose;
            $dose = $this->nextAfter($dose);
        }

        return $doses;
    }

    public function includes(CarbonInterface $instant): bool
    {
        $index = $this->lastIndexUpTo($instant);

        return $index >= 0 && $this->doseAt($index)?->equalTo($instant) === true;
    }

    private function lastIndexUpTo(CarbonInterface $instant): int
    {
        $wallTime = CarbonImmutable::instance($instant)->setTimezone(BusinessClock::timezone())->shiftTimezone(self::WALL);

        return (int) floor(($wallTime->getTimestamp() - $this->firstWallTime->getTimestamp()) / $this->intervalSeconds);
    }

    private function doseAt(int $index): ?CarbonImmutable
    {
        $wallTime = $this->firstWallTime->addSeconds($index * $this->intervalSeconds);

        if ($this->endWallTime !== null && $wallTime->gte($this->endWallTime)) {
            return null;
        }

        return $wallTime->shiftTimezone(BusinessClock::timezone())->utc();
    }
}
