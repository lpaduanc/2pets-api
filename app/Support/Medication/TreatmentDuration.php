<?php

namespace App\Support\Medication;

/**
 * Dias de tratamento escritos na receita ("7 dias", "por 10 (dez) dias").
 *
 * Só aceita texto sem ambiguidade: um término errado calaria os avisos no meio do tratamento.
 * "7 a 10 dias", "a cada 2 dias" ou "1 dia sim, outro não" devolvem `null`, e o término fica para o tutor informar.
 */
final class TreatmentDuration
{
    private const PATTERN = '/^\s*(?:por|durante)?\s*(\d{1,3})\s*(?:\(\D*\)\s*)?dias?\b(?!\s+sim)\D*$/iu';

    public static function days(?string $durationText): ?int
    {
        if (preg_match(self::PATTERN, (string) $durationText, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] ?: null;
    }
}
