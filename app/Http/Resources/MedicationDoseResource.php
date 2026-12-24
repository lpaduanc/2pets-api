<?php

namespace App\Http\Resources;

use App\DataTransferObjects\MedicationDoseItem;
use App\Support\BusinessClock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read MedicationDoseItem $resource
 */
class MedicationDoseResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $medication = $this->resource->medication;
        $dose = $this->resource->dose;

        return [
            'medication_id' => $medication->id,
            'name' => $medication->name,
            'dosage' => $medication->dosage ?: null,
            'pet' => [
                'id' => $medication->pet->id,
                'name' => $medication->pet->name,
                'image' => $medication->pet->image_url,
            ],
            'scheduled_at' => $this->resource->scheduledAt->toIso8601ZuluString(),
            'local_time' => $this->resource->scheduledAt->setTimezone(BusinessClock::timezone())->format('H:i'),
            'status' => $this->resource->status()->value,
            'recorded_at' => $dose?->recorded_at?->toIso8601ZuluString(),
            'recorded_by' => $dose?->recorder?->name,
        ];
    }
}
