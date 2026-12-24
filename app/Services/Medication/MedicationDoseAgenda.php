<?php

namespace App\Services\Medication;

use App\DataTransferObjects\MedicationDoseItem;
use App\Models\MedicationDose;
use App\Models\PetMedication;
use App\Models\User;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Doses de um dia (de São Paulo) dos pets do tutor: as calculadas e as já registradas. */
final class MedicationDoseAgenda
{
    /** @return Collection<int, MedicationDoseItem> */
    public function forDay(User $tutor, string $date): Collection
    {
        $from = CarbonImmutable::parse($date, BusinessClock::timezone())->startOfDay();
        $until = $from->addDay();

        return $this->medicationsOf($tutor, $from->utc(), $until->utc())
            ->flatMap(fn (PetMedication $medication): array => $this->itemsOf($medication, $from, $until))
            ->sortBy([
                fn (MedicationDoseItem $a, MedicationDoseItem $b): int => $a->scheduledAt <=> $b->scheduledAt,
                fn (MedicationDoseItem $a, MedicationDoseItem $b): int => $a->medication->pet->name <=> $b->medication->pet->name,
                fn (MedicationDoseItem $a, MedicationDoseItem $b): int => $a->medication->name <=> $b->medication->name,
                fn (MedicationDoseItem $a, MedicationDoseItem $b): int => $a->medication->id <=> $b->medication->id,
            ])
            ->values();
    }

    /** @return Collection<int, PetMedication> */
    private function medicationsOf(User $tutor, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        return PetMedication::query()
            ->withDoseReminders()
            ->whereHas('pet', fn (Builder $pet) => $pet->where('user_id', $tutor->id))
            ->with([
                'pet',
                'doses' => fn ($doses) => $doses->recorded()
                    ->where('scheduled_at', '>=', $from)
                    ->where('scheduled_at', '<', $until)
                    ->with('recorder'),
            ])
            ->get()
            ->toBase();
    }

    /**
     * O registro entra mesmo fora da agenda atual: mudar o horário não apaga o que já foi dado.
     *
     * @return list<MedicationDoseItem>
     */
    private function itemsOf(PetMedication $medication, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $items = [];

        foreach ($medication->doseSchedule()?->between($from, $until) ?? [] as $scheduledAt) {
            $items[$scheduledAt->getTimestamp()] = new MedicationDoseItem($medication, $scheduledAt);
        }

        /** @var MedicationDose $dose */
        foreach ($medication->doses as $dose) {
            $items[$dose->scheduled_at->getTimestamp()] = new MedicationDoseItem($medication, $dose->scheduled_at, $dose);
        }

        return array_values($items);
    }
}
