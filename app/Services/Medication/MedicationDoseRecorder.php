<?php

namespace App\Services\Medication;

use App\DataTransferObjects\MedicationDoseItem;
use App\Enums\DoseStatus;
use App\Models\PetMedication;
use App\Models\User;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/** Registra (dada/pulada) ou desfaz uma dose da agenda do tutor. */
final class MedicationDoseRecorder
{
    public const MAX_PAST_DAYS = 7;

    private const MAX_FUTURE_HOURS = 12;

    public function __construct(private readonly MedicationDoseLedger $ledger) {}

    public function record(User $tutor, int $medicationId, CarbonImmutable $scheduledAt, DoseStatus $status): MedicationDoseItem
    {
        $medication = PetMedication::query()
            ->whereHas('pet', fn (Builder $pet) => $pet->where('user_id', $tutor->id))
            ->with('pet')
            ->findOrFail($medicationId);

        $this->assertInsideWindow($scheduledAt);
        $this->assertKnownDose($medication, $scheduledAt, $status);

        if ($status === DoseStatus::PENDING) {
            $this->ledger->undo($medication, $scheduledAt);
        }

        if ($status !== DoseStatus::PENDING) {
            $this->ledger->record($medication, $scheduledAt, $status, $tutor);
        }

        return new MedicationDoseItem($medication, $scheduledAt, $this->ledger->find($medication, $scheduledAt));
    }

    /** O passado conta em dias de calendário, como o `GET`: toda dose listada pode ser registrada. */
    private function assertInsideWindow(CarbonImmutable $scheduledAt): void
    {
        if ($scheduledAt->gt(now()->addHours(self::MAX_FUTURE_HOURS))) {
            $this->reject('Esta dose ainda está longe: registre a partir de 12 horas antes do horário.');
        }

        if ($scheduledAt->lt(BusinessClock::now()->startOfDay()->subDays(self::MAX_PAST_DAYS))) {
            $this->reject('Só é possível registrar doses dos últimos 7 dias.');
        }
    }

    private function assertKnownDose(PetMedication $medication, CarbonImmutable $scheduledAt, DoseStatus $status): void
    {
        $isInAgenda = $medication->active && $medication->doseSchedule()?->includes($scheduledAt) === true;

        if ($isInAgenda) {
            return;
        }

        $dose = $this->ledger->find($medication, $scheduledAt);
        // Desfazer duas vezes a mesma dose fora da agenda precisa responder igual.
        $isKnown = $status === DoseStatus::PENDING ? $dose !== null : $dose?->status !== null;

        if (! $isKnown) {
            $this->reject('Este horário não é uma dose da agenda desta medicação.');
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['scheduled_at' => $message]);
    }
}
