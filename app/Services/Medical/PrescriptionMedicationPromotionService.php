<?php

namespace App\Services\Medical;

use App\Models\PetMedication;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Support\BusinessClock;
use App\Support\Medication\DoseSchedule;
use App\Support\Medication\TreatmentDuration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Promove um item de prescrição a `PetMedication` (lista de medicações do pet) — doc de
 * domínio docs/atendimento-veterinario/02-receituario-dominio.md §5.2. SEMPRE por ação
 * explícita do tutor (`PrescriptionItemPromotionController`), nunca automático: virar
 * "medicação atual" sem revisão é dado sujo que qualquer vet futuro com `PetVetAccess` lê
 * como verdade.
 *
 * Os lembretes de dose nascem desligados: a receita não diz o horário da 1ª dose, e o app não
 * sugere um.
 */
final class PrescriptionMedicationPromotionService
{
    private const NAME_MAX_LENGTH = 150;

    private const FREQUENCY_MAX_LENGTH = 100;

    /** Idempotente: o mesmo item devolve a medicação que já existe, enquanto não for arquivada. */
    public function promote(PrescriptionItem $item, Prescription $prescription): PetMedication
    {
        return DB::transaction(function () use ($item, $prescription): PetMedication {
            // Toque duplo: sem o lock, os dois pedidos não veriam a medicação um do outro.
            PrescriptionItem::query()->whereKey($item->id)->lockForUpdate()->value('id');

            return PetMedication::query()->where('prescription_item_id', $item->id)->oldest('id')->first()
                ?? $this->create($item, $prescription);
        });
    }

    private function create(PrescriptionItem $item, Prescription $prescription): PetMedication
    {
        $startDate = $this->startDate($prescription);

        return PetMedication::create([
            'pet_id' => $prescription->pet_id,
            'name' => $this->fit($item->displayName(), self::NAME_MAX_LENGTH),
            'dosage' => $item->doseLabel() ?? $item->concentration ?? '',
            'frequency' => $this->fit($item->frequencyLabel() ?? '', self::FREQUENCY_MAX_LENGTH),
            'start_date' => $startDate->toDateString(),
            'end_date' => $this->endDate($item, $startDate)?->toDateString(),
            'prescribed_by' => $prescription->professional_id,
            'notes' => $item->instructions_for_tutor,
            'active' => true,
            'dose_interval_hours' => $this->doseIntervalHours($item),
            'prescription_item_id' => $item->id,
        ]);
    }

    private function startDate(Prescription $prescription): CarbonImmutable
    {
        return $prescription->issued_at === null
            ? BusinessClock::today()
            : CarbonImmutable::instance($prescription->issued_at)->setTimezone(BusinessClock::timezone());
    }

    /** O dia de início é o primeiro dia do tratamento: "7 dias" termina 6 dias depois, inclusive. */
    private function endDate(PrescriptionItem $item, CarbonImmutable $startDate): ?CarbonImmutable
    {
        $days = $item->is_continuous_use ? null : TreatmentDuration::days($item->duration_text);

        return $days === null ? null : $startDate->addDays($days - 1);
    }

    private function doseIntervalHours(PrescriptionItem $item): ?int
    {
        $hours = $item->frequency?->intervalHours($item->frequency_custom_hours);

        return in_array($hours, DoseSchedule::ALLOWED_INTERVAL_HOURS, true) ? $hours : null;
    }

    private function fit(string $text, int $maxLength): string
    {
        return Str::limit($text, $maxLength - 1, '…');
    }
}
