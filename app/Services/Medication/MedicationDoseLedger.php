<?php

namespace App\Services\Medication;

use App\Enums\DoseStatus;
use App\Models\MedicationDose;
use App\Models\PetMedication;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Escrita em `medication_doses`. Cada operação garante a linha (índice único) e depois faz um
 * `UPDATE` condicional: o banco decide quem chegou primeiro, sem ler antes de gravar.
 */
final class MedicationDoseLedger
{
    /**
     * Reserva o aviso da dose. `false` quando já foi avisada ou registrada, inclusive por outra
     * execução simultânea.
     */
    public function claimNotice(PetMedication $medication, CarbonImmutable $scheduledAt): bool
    {
        $this->ensureRow($medication, $scheduledAt);

        return $this->dose($medication, $scheduledAt)
            ->whereNull('notified_at')
            ->whereNull('status')
            ->update(['notified_at' => now()]) === 1;
    }

    /** Repetir o mesmo registro mantém a hora e o autor originais. */
    public function record(PetMedication $medication, CarbonImmutable $scheduledAt, DoseStatus $status, User $author): void
    {
        $this->ensureRow($medication, $scheduledAt);

        $this->dose($medication, $scheduledAt)
            ->where(fn (Builder $changed) => $changed->whereNull('status')->orWhere('status', '!=', $status->value))
            ->update(['status' => $status->value, 'recorded_at' => now(), 'recorded_by' => $author->id]);
    }

    /** A linha fica: `notified_at` impede que a dose desfeita seja avisada de novo. */
    public function undo(PetMedication $medication, CarbonImmutable $scheduledAt): void
    {
        $this->dose($medication, $scheduledAt)
            ->update(['status' => null, 'recorded_at' => null, 'recorded_by' => null]);
    }

    public function find(PetMedication $medication, CarbonImmutable $scheduledAt): ?MedicationDose
    {
        return $this->dose($medication, $scheduledAt)->with('recorder')->first();
    }

    private function ensureRow(PetMedication $medication, CarbonImmutable $scheduledAt): void
    {
        MedicationDose::query()->insertOrIgnore([
            'pet_medication_id' => $medication->id,
            'scheduled_at' => $scheduledAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function dose(PetMedication $medication, CarbonImmutable $scheduledAt): Builder
    {
        return MedicationDose::query()
            ->where('pet_medication_id', $medication->id)
            ->where('scheduled_at', $scheduledAt);
    }
}
