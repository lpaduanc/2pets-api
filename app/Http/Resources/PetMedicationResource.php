<?php

namespace App\Http\Resources;

use App\Models\PetMedication;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Os atributos do model, como a rota sempre devolveu, mais a próxima dose calculada.
 *
 * @mixin PetMedication
 */
class PetMedicationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...$this->resource->attributesToArray(),
            'next_dose_at' => $this->nextDoseAt()?->toIso8601ZuluString(),
        ];
    }
}
