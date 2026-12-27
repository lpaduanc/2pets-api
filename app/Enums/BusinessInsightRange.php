<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

/** Período do gráfico de faturamento do Business Insight; o mês corrente sempre entra. */
enum BusinessInsightRange: string
{
    case LAST_6_MONTHS = '6m';
    case LAST_12_MONTHS = '12m';
    case THIS_YEAR = 'ytd';

    public function firstMonth(CarbonImmutable $today): CarbonImmutable
    {
        $month = $today->startOfMonth();

        return match ($this) {
            self::LAST_6_MONTHS => $month->subMonths(5),
            self::LAST_12_MONTHS => $month->subMonths(11),
            self::THIS_YEAR => $month->startOfYear(),
        };
    }
}
