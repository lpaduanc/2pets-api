<?php

namespace Tests\Feature;

use App\Models\MedicationDose;
use App\Models\Pet;
use App\Models\PetMedication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** `GET`/`POST /api/me/medication-doses`. */
class MedicationDoseAgendaTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/me/medication-doses';

    private User $tutor;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();

        // 22h30 de 10/03 em São Paulo: em UTC já é dia 11.
        $this->travelTo('2027-03-11 01:30:00');
        $this->tutor = User::factory()->tutor()->create(['name' => 'Ana']);
        $this->pet = Pet::factory()->create(['user_id' => $this->tutor->id, 'name' => 'Bella']);
        Sanctum::actingAs($this->tutor);
    }

    public function test_today_is_the_business_day_and_the_item_has_the_contract_shape(): void
    {
        $medication = $this->medication(['first_dose_time' => '23:00', 'dose_interval_hours' => 24, 'start_date' => '2027-03-09']);

        $this->getJson(self::URL)->assertOk()->assertExactJson(['data' => [[
            'medication_id' => $medication->id,
            'name' => 'Amoxicilina',
            'dosage' => '1 comprimido',
            'pet' => ['id' => $this->pet->id, 'name' => 'Bella', 'image' => $this->pet->fresh()->image_url],
            'scheduled_at' => '2027-03-11T02:00:00Z',
            'local_time' => '23:00',
            'status' => 'pending',
            'recorded_at' => null,
            'recorded_by' => null,
        ]]]);
    }

    public function test_date_goes_from_seven_days_ago_to_seven_days_ahead(): void
    {
        $this->medication(['start_date' => '2027-03-01']);

        $this->getJson(self::URL.'?date=2027-03-03')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson(self::URL.'?date=2027-03-17')->assertOk()->assertJsonCount(3, 'data');
        foreach (['2027-03-02', '2027-03-18', '10/03/2027'] as $invalid) {
            $this->getJson(self::URL."?date={$invalid}")->assertJsonValidationErrorFor('date');
        }
    }

    public function test_only_running_medications_of_the_tutors_pets_ordered_by_time_pet_and_name(): void
    {
        $alfa = Pet::factory()->create(['user_id' => $this->tutor->id, 'name' => 'Alfa']);
        $daily = ['dose_interval_hours' => 24];
        $this->medication([...$daily, 'name' => 'B']);
        $this->medication([...$daily, 'name' => 'A']);
        $this->medication([...$daily, 'name' => 'Z', 'pet_id' => $alfa->id]);
        $this->medication([...$daily, 'name' => 'Cedo', 'first_dose_time' => '07:00']);
        $this->medication([...$daily, 'reminders_enabled' => false]);
        $this->medication([...$daily, 'active' => false]);
        $this->medication([...$daily, 'end_date' => '2027-03-09', 'start_date' => '2027-03-01']);
        $this->medication([...$daily, 'start_date' => '2027-03-11']);
        $this->medication($daily)->delete();
        $this->medication([...$daily, 'pet_id' => Pet::factory()->create()->id]);
        $gone = Pet::factory()->create(['user_id' => $this->tutor->id]);
        $this->medication([...$daily, 'pet_id' => $gone->id]);
        $gone->delete();

        $names = collect($this->getJson(self::URL)->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Cedo', 'Z', 'A', 'B'], $names);
    }

    public function test_give_skip_and_undo(): void
    {
        $medication = $this->medication();

        $this->record($medication, '2027-03-10T11:00:00.000Z', 'given')->assertOk()
            ->assertJsonPath('data.status', 'given')
            ->assertJsonPath('data.local_time', '08:00')
            ->assertJsonPath('data.recorded_at', '2027-03-11T01:30:00Z')
            ->assertJsonPath('data.recorded_by', 'Ana');

        $this->travel(5)->minutes();
        // Mesmo instante com outro fuso; repetir não muda a hora do registro.
        $this->record($medication, '2027-03-10T08:00:00-03:00', 'given')->assertOk()->assertJsonPath('data.recorded_at', '2027-03-11T01:30:00Z');
        $this->record($medication, '2027-03-10T11:00:00Z', 'skipped')->assertOk()->assertJsonPath('data.recorded_at', '2027-03-11T01:35:00Z');
        $this->assertSame(1, MedicationDose::count());
        $this->getJson(self::URL)->assertJsonPath('data.0.status', 'skipped');

        foreach (range(1, 2) as $repeat) {
            $this->record($medication, '2027-03-10T11:00:00Z', 'pending')->assertOk()
                ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.recorded_at', null)->assertJsonPath('data.recorded_by', null);
        }
    }

    public function test_undoing_a_dose_never_recorded_creates_nothing(): void
    {
        $this->record($this->medication(), '2027-03-10T11:00:00Z', 'pending')->assertOk()->assertJsonPath('data.status', 'pending');

        $this->assertSame(0, MedicationDose::count());
    }

    public function test_someone_elses_archived_or_unknown_medication_is_not_found(): void
    {
        $foreign = $this->medication(['pet_id' => Pet::factory()->create()->id]);
        $archived = $this->medication();
        $archived->delete();

        $this->record($foreign, '2027-03-10T11:00:00Z', 'given')->assertNotFound();
        $this->record($archived, '2027-03-10T11:00:00Z', 'given')->assertNotFound();
        $this->postJson(self::URL, ['medication_id' => 999999, 'scheduled_at' => '2027-03-10T11:00:00Z', 'status' => 'given'])->assertNotFound();
        $this->assertSame(0, MedicationDose::count());
    }

    public function test_time_outside_the_schedule_or_the_window_is_rejected(): void
    {
        $medication = $this->medication(['start_date' => '2027-02-01', 'dose_interval_hours' => 4]);

        // 00:00 de 03/03 é o primeiro horário listado pelo GET; 20:00 de 02/03 já não é.
        $this->record($medication, '2027-03-03T03:00:00Z', 'given')->assertOk();
        $this->record($medication, '2027-03-02T23:00:00Z', 'given')->assertJsonValidationErrors(['scheduled_at' => 'últimos 7 dias']);
        $this->record($medication, '2027-03-11T11:00:00Z', 'given')->assertOk();
        $this->record($medication, '2027-03-11T15:00:00Z', 'given')->assertJsonValidationErrors(['scheduled_at' => '12 horas']);
        $this->record($medication, '2027-03-10T11:30:00Z', 'given')->assertJsonValidationErrors(['scheduled_at' => 'não é uma dose']);
        $this->record($medication, '2027-03-10T11:30:00Z', 'pending')->assertJsonValidationErrorFor('scheduled_at');
    }

    public function test_invalid_payload_answers_in_portuguese(): void
    {
        $this->postJson(self::URL, ['scheduled_at' => 'x', 'status' => 'talvez'])->assertStatus(422)->assertJsonValidationErrors([
            'medication_id' => 'Informe a medicação.',
            'scheduled_at' => 'Informe a data e a hora da dose.',
            'status' => 'Informe se a dose foi dada',
        ]);
    }

    public function test_new_schedule_applies_to_open_doses_and_keeps_the_recorded_ones(): void
    {
        $medication = $this->medication(['dose_interval_hours' => 24]);
        $this->record($medication, '2027-03-10T11:00:00Z', 'given')->assertOk();

        $medication->update(['first_dose_time' => '09:00']);

        $doses = collect($this->getJson(self::URL)->json('data'))->pluck('status', 'local_time')->all();
        $this->assertSame(['08:00' => 'given', '09:00' => 'pending'], $doses);

        $this->record($medication, '2027-03-10T11:00:00Z', 'skipped')->assertOk();
        $this->record($medication, '2027-03-10T11:00:00Z', 'pending')->assertOk();
        $this->record($medication, '2027-03-10T11:00:00Z', 'pending')->assertOk();
        $this->record($medication, '2027-03-10T11:00:00Z', 'given')->assertStatus(422);
        $this->getJson(self::URL)->assertJsonCount(1, 'data');
    }

    public function test_ended_medication_only_accepts_changes_to_what_was_recorded(): void
    {
        $medication = $this->medication();
        $this->record($medication, '2027-03-10T11:00:00Z', 'given')->assertOk();
        $medication->update(['active' => false]);

        $this->record($medication, '2027-03-10T11:00:00Z', 'skipped')->assertOk();
        $this->record($medication, '2027-03-10T19:00:00Z', 'given')->assertStatus(422);
    }

    public function test_listing_does_not_query_per_medication(): void
    {
        $this->medication();
        $one = $this->queriesOfListing();
        foreach (range(1, 4) as $i) {
            $medication = $this->medication(['pet_id' => Pet::factory()->create(['user_id' => $this->tutor->id])->id]);
            $this->record($medication, '2027-03-10T11:00:00Z', 'given')->assertOk();
        }

        // Uma consulta a mais, no total, para os autores dos registros.
        $this->assertLessThanOrEqual($one + 1, $this->queriesOfListing());
    }

    public function test_requires_authentication(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL)->assertUnauthorized();
    }

    private function queriesOfListing(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(self::URL)->assertOk();

        return count(DB::getQueryLog());
    }

    private function record(PetMedication $medication, string $scheduledAt, string $status): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL, ['medication_id' => $medication->id, 'scheduled_at' => $scheduledAt, 'status' => $status]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function medication(array $attributes = []): PetMedication
    {
        return PetMedication::create([
            'pet_id' => $this->pet->id, 'name' => 'Amoxicilina', 'dosage' => '1 comprimido', 'frequency' => '',
            'start_date' => '2027-03-10', 'active' => true, 'dose_interval_hours' => 8, 'first_dose_time' => '08:00',
            'reminders_enabled' => true, ...$attributes,
        ]);
    }
}
