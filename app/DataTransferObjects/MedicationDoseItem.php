<?php

namespace App\DataTransferObjects;

use App\Enums\DoseStatus;
use App\Models\MedicationDose;
use App\Models\PetMedication;
use Carbon\CarbonImmutable;

/** Uma dose na agenda do tutor: o horário calculado e, se houver, o registro. */
final readonly class MedicationDoseItem
{
    public function __construct(
        public PetMedication $medication,
        public CarbonImmutable $scheduledAt,
        public ?MedicationDose $dose = null,
    ) {}

    public function status(): DoseStatus
    {
        return $this->dose?->status ?? DoseStatus::PENDING;
    }
}
