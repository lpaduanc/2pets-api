<?php

namespace Tests\Feature;

use App\Enums\VetAccessLevel;
use App\Models\MedicationDose;
use App\Models\Pet;
use App\Models\PetMedication;
use App\Models\PetVetAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Campos de lembrete em `/pets/{pet}/health/medications`. */
class PetMedicationReminderSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const REMINDER = [
        'dose_interval_hours' => 8,
        'first_dose_time' => '08:00',
        'reminders_enabled' => true,
        'start_date' => '2027-03-10',
    ];

    private User $tutor;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();

        // 10h em São Paulo.
        $this->travelTo('2027-03-10 13:00:00');
        $this->tutor = User::factory()->tutor()->create();
        $this->pet = Pet::factory()->create(['user_id' => $this->tutor->id]);
        Sanctum::actingAs($this->tutor);
    }

    public function test_owner_creates_with_reminders_and_reads_the_next_dose(): void
    {
        $this->postJson($this->url(), ['name' => 'Amoxicilina', ...self::REMINDER])
            ->assertCreated()
            ->assertJsonPath('data.dose_interval_hours', 8)
            ->assertJsonPath('data.first_dose_time', '08:00')
            ->assertJsonPath('data.reminders_enabled', true)
            ->assertJsonPath('data.prescription_item_id', null)
            ->assertJsonPath('data.next_dose_at', '2027-03-10T19:00:00Z');

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.0.next_dose_at', '2027-03-10T19:00:00Z');
    }

    public function test_medication_with_only_a_name_is_accepted(): void
    {
        $this->postJson($this->url(), ['name' => 'Amoxicilina', 'dosage' => null, 'frequency' => '', 'start_date' => null, 'active' => true])
            ->assertCreated()
            ->assertJsonPath('data.reminders_enabled', false)
            ->assertJsonPath('data.next_dose_at', null);

        $medication = PetMedication::sole();
        $this->assertSame('2027-03-10', $medication->start_date->toDateString());

        $this->putJson($this->url($medication), ['dosage' => null, 'frequency' => null])->assertOk();
        $this->putJson($this->url($medication), ['start_date' => null])->assertJsonValidationErrorFor('start_date');
    }

    public function test_enabling_requires_the_whole_schedule(): void
    {
        $this->postJson($this->url(), ['name' => 'Amoxicilina', 'reminders_enabled' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'dose_interval_hours' => 'Informe o intervalo',
                'first_dose_time' => 'Informe o horário',
                'start_date' => 'Informe a data de início',
            ]);
        $this->assertSame(0, PetMedication::count());

        $medication = $this->medication(self::REMINDER);
        $this->putJson($this->url($medication), ['first_dose_time' => null])->assertJsonValidationErrors(['first_dose_time' => 'Informe o horário']);
        $this->putJson($this->url($medication), ['first_dose_time' => null, 'reminders_enabled' => false])->assertOk();
    }

    public function test_invalid_values_are_rejected_in_portuguese(): void
    {
        $this->postJson($this->url(), ['name' => 'X', 'dose_interval_hours' => 5, 'first_dose_time' => '25:00', 'reminders_enabled' => 'talvez'])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'dose_interval_hours' => 'Escolha um intervalo de 4, 6, 8, 12, 24, 48 horas.',
                'first_dose_time' => 'Informe o horário no formato HH:MM.',
                'reminders_enabled' => 'Informe se os lembretes',
            ]);
    }

    public function test_prescription_item_is_read_only(): void
    {
        $this->postJson($this->url(), ['name' => 'X', 'prescription_item_id' => 99])
            ->assertCreated()->assertJsonPath('data.prescription_item_id', null);
    }

    public function test_vet_edits_the_medication_but_not_the_reminders(): void
    {
        $medication = $this->medication(self::REMINDER);
        $this->actingAsVet();

        $this->putJson($this->url($medication), ['dosage' => '2 comprimidos', ...self::REMINDER])->assertOk();

        foreach (['dose_interval_hours' => 12, 'first_dose_time' => '09:00', 'reminders_enabled' => false] as $field => $value) {
            $this->putJson($this->url($medication), [$field => $value])->assertStatus(422)->assertJsonValidationErrors([$field => 'Só o tutor']);
        }

        $this->postJson($this->url(), ['name' => 'Novo', ...self::REMINDER])->assertJsonValidationErrorFor('reminders_enabled');
        $this->postJson($this->url(), ['name' => 'Novo', 'dose_interval_hours' => null, 'first_dose_time' => null, 'reminders_enabled' => false])->assertCreated();
        $this->assertSame([8, '08:00', true], [$medication->fresh()->dose_interval_hours, $medication->fresh()->first_dose_time, $medication->fresh()->reminders_enabled]);
    }

    public function test_next_dose_skips_the_recorded_one_and_ends_with_the_treatment(): void
    {
        $medication = $this->medication([...self::REMINDER, 'end_date' => '2027-03-10']);
        $this->assertNext($medication, '2027-03-10T19:00:00Z');

        MedicationDose::create(['pet_medication_id' => $medication->id, 'scheduled_at' => '2027-03-10 19:00:00', 'status' => 'given']);
        $this->assertNext($medication, null);

        $medication->update(['end_date' => null]);
        $this->assertNext($medication, '2027-03-11T03:00:00Z');
        $this->patchJson($this->url($medication).'/deactivate')->assertOk()->assertJsonPath('data.next_dose_at', null);
    }

    public function test_listing_does_not_query_per_medication(): void
    {
        $this->medication(self::REMINDER);
        $one = $this->queriesOfListing();
        foreach (range(1, 5) as $i) {
            $this->medication(self::REMINDER);
        }

        $this->assertSame($one, $this->queriesOfListing());
    }

    public function test_changes_are_audited_with_readable_labels(): void
    {
        $medication = $this->medication();
        $this->putJson($this->url($medication), self::REMINDER)->assertOk();

        $logged = $medication->activities()->latest('id')->first()->properties['attributes'];
        $this->assertSame(8, $logged['dose_interval_hours']);
        $this->assertTrue($logged['reminders_enabled']);
    }

    private function queriesOfListing(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($this->url())->assertOk();

        return count(DB::getQueryLog());
    }

    private function assertNext(PetMedication $medication, ?string $expected): void
    {
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.0.id', $medication->id)->assertJsonPath('data.0.next_dose_at', $expected);
    }

    private function actingAsVet(): void
    {
        $vet = User::factory()->professional()->create();
        PetVetAccess::create([
            'pet_id' => $this->pet->id,
            'veterinarian_id' => $vet->id,
            'granted_by' => $this->tutor->id,
            'access_level' => VetAccessLevel::WRITE,
            'status' => PetVetAccess::STATUS_ACCEPTED,
            'is_active' => true,
            'granted_at' => now(),
            'responded_at' => now(),
        ]);
        Sanctum::actingAs($vet);
    }

    /** @param  array<string, mixed>  $attributes */
    private function medication(array $attributes = []): PetMedication
    {
        return PetMedication::create([
            'pet_id' => $this->pet->id, 'name' => 'Amoxicilina', 'dosage' => '1 comprimido', 'frequency' => '',
            'start_date' => '2027-03-10', 'active' => true, ...$attributes,
        ]);
    }

    private function url(?PetMedication $medication = null): string
    {
        return "/api/pets/{$this->pet->id}/health/medications".($medication === null ? '' : "/{$medication->id}");
    }
}
