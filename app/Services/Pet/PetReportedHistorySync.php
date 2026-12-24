<?php

namespace App\Services\Pet;

use App\Models\Pet;
use App\Models\PetMedication;
use App\Models\Vaccination;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Grava as vacinas e medicações que vêm junto do cadastro do pet.
 *
 * O formulário reenvia a lista inteira a cada edição, então só entra o que o pet ainda não tem.
 * Item ausente ou diferente nunca apaga nem altera o histórico: dose nova é registro novo.
 */
final class PetReportedHistorySync
{
    /** @param  list<array<string, mixed>>|null  $vaccines */
    public function addVaccines(Pet $pet, ?array $vaccines, int $authorId): void
    {
        if (empty($vaccines)) {
            return;
        }

        $this->serializeWrites($pet);
        $known = Vaccination::query()->where('pet_id', $pet->id)->get()
            ->mapWithKeys(fn (Vaccination $vaccination): array => [
                $this->key($vaccination->vaccine_name, $vaccination->application_date->toDateString()) => true,
            ])->all();

        foreach ($this->onlyNew($vaccines, $known, $this->vaccineKey(...)) as $vaccine) {
            Vaccination::create([
                'pet_id' => $pet->id,
                'professional_id' => $authorId,
                'vaccine_name' => trim($vaccine['name']),
                'application_date' => $vaccine['applied_date'],
                // No multipart a lista chega como JSON em texto, fora do middleware que troca '' por null.
                'next_dose_date' => ($vaccine['next_dose_date'] ?? null) ?: null,
                'dose_number' => 1,
            ]);
        }
    }

    /** @param  list<array<string, mixed>>|null  $medications */
    public function addMedications(Pet $pet, ?array $medications): void
    {
        if (empty($medications)) {
            return;
        }

        $this->serializeWrites($pet);
        $known = PetMedication::query()->where('pet_id', $pet->id)->active()->get()
            ->mapWithKeys(fn (PetMedication $medication): array => [
                $this->key($medication->name, $medication->dosage, $medication->frequency) => true,
            ])->all();

        foreach ($this->onlyNew($medications, $known, $this->medicationKey(...)) as $medication) {
            PetMedication::create([
                'pet_id' => $pet->id,
                'name' => trim($medication['name']),
                'dosage' => $medication['dosage'] ?? '',
                'frequency' => $medication['frequency'] ?? '',
                'start_date' => BusinessClock::todayString(),
                'active' => true,
            ]);
        }
    }

    /** Dois salvamentos simultâneos (toque duplo) leriam a mesma lista e gravariam em dobro. */
    private function serializeWrites(Pet $pet): void
    {
        Pet::query()->whereKey($pet->id)->lockForUpdate()->value('id');
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, true>  $known
     * @param  callable(array<string, mixed>): ?string  $keyOf  nulo = item incompleto, ignorado
     * @return list<array<string, mixed>>
     */
    private function onlyNew(array $items, array $known, callable $keyOf): array
    {
        $new = [];

        foreach ($items as $item) {
            $key = $keyOf($item);

            if ($key === null || isset($known[$key])) {
                continue;
            }

            $known[$key] = true;
            $new[] = $item;
        }

        return $new;
    }

    /** @param  array<string, mixed>  $vaccine */
    private function vaccineKey(array $vaccine): ?string
    {
        if (empty($vaccine['name']) || empty($vaccine['applied_date'])) {
            return null;
        }

        return $this->key($vaccine['name'], CarbonImmutable::parse($vaccine['applied_date'])->toDateString());
    }

    /** @param  array<string, mixed>  $medication */
    private function medicationKey(array $medication): ?string
    {
        if (empty($medication['name'])) {
            return null;
        }

        return $this->key($medication['name'], $medication['dosage'] ?? '', $medication['frequency'] ?? '');
    }

    private function key(?string ...$parts): string
    {
        return implode('|', array_map(fn (?string $part): string => Str::lower(trim((string) $part)), $parts));
    }
}
