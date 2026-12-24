<?php

namespace App\Models;

use App\Support\Medication\DoseSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class PetMedication extends Model
{
    use HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'pet_id',
        'name',
        'dosage',
        'frequency',
        'start_date',
        'end_date',
        'prescribed_by',
        'notes',
        'active',
        'deactivation_reason',
        'dose_interval_hours',
        'first_dose_time',
        'reminders_enabled',
        'prescription_item_id',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'active' => 'boolean',
            'dose_interval_hours' => 'integer',
            'reminders_enabled' => 'boolean',
            'prescription_item_id' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    // ──────────────────────────────────────────────
    // Relationships
    // ──────────────────────────────────────────────

    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class);
    }

    public function prescriber(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prescribed_by');
    }

    public function doses(): HasMany
    {
        return $this->hasMany(MedicationDose::class);
    }

    /** Doses futuras que o tutor já registrou: o que `nextDoseAt()` precisa pular. */
    public function upcomingRecordedDoses(): HasMany
    {
        return $this->doses()->recorded()->where('scheduled_at', '>', now());
    }

    // ──────────────────────────────────────────────
    // Dose schedule
    // ──────────────────────────────────────────────

    /** `null` enquanto faltar início, horário da 1ª dose ou intervalo. */
    public function doseSchedule(): ?DoseSchedule
    {
        if ($this->start_date === null || $this->first_dose_time === null || $this->dose_interval_hours === null) {
            return null;
        }

        return DoseSchedule::make(
            $this->start_date->toDateString(),
            $this->first_dose_time,
            $this->dose_interval_hours,
            $this->end_date?->toDateString(),
        );
    }

    /** Em lista, carregue `upcomingRecordedDoses` antes para não consultar por item. */
    public function nextDoseAt(): ?CarbonImmutable
    {
        $schedule = $this->active ? $this->doseSchedule() : null;
        $next = $schedule?->nextAfter(now());

        while ($next !== null && $this->upcomingRecordedDoses->contains(fn (MedicationDose $dose): bool => $dose->scheduled_at->equalTo($next))) {
            $next = $schedule->nextAfter($next);
        }

        return $next;
    }

    // ──────────────────────────────────────────────
    // Scopes
    // ──────────────────────────────────────────────

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }

    public function scopeContinuous($query)
    {
        return $query->where('active', true)->whereNull('end_date');
    }

    public function scopeWithDoseReminders(Builder $query): void
    {
        $query->where('active', true)->where('reminders_enabled', true);
    }
}
