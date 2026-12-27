<?php

namespace App\Services\Insights\Business;

final class BusinessInsightMath
{
    /** `null` = sem base de comparação; `0` afirmaria "não mudou". */
    public static function changePercent(float $current, float $previous): ?int
    {
        if ($previous <= 0.0) {
            return null;
        }

        return (int) round((($current - $previous) / $previous) * 100);
    }

    public static function percent(float $part, float $whole): ?int
    {
        if ($whole <= 0.0) {
            return null;
        }

        return (int) round($part / $whole * 100);
    }
}
