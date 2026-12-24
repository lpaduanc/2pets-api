<?php

namespace App\Models;

use App\Enums\DoseStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dose avisada ou registrada. Dose sem linha aqui é só um horário calculado da agenda.
 */
class MedicationDose extends Model
{
    protected $fillable = [
        'pet_medication_id',
        'scheduled_at',
        'status',
        'recorded_at',
        'recorded_by',
        'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'immutable_datetime',
            'status' => DoseStatus::class,
            'recorded_at' => 'immutable_datetime',
            'notified_at' => 'immutable_datetime',
        ];
    }

    public function medication(): BelongsTo
    {
        return $this->belongsTo(PetMedication::class, 'pet_medication_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function scopeRecorded(Builder $query): void
    {
        $query->whereNotNull('status');
    }
}
