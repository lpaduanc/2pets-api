<?php

namespace Tests\Feature;

use App\Models\Pet;
use App\Models\PetMedication;
use App\Models\User;
use App\Models\Vaccination;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Vacinas, medicações e microchip enviados junto com o cadastro do pet. */
class PetNestedHistorySyncTest extends TestCase
{
    use RefreshDatabase;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();

        $tutor = User::factory()->tutor()->create();
        $this->pet = Pet::factory()->create(['user_id' => $tutor->id, 'microchip_number' => '981000000000001']);
        $this->actingAs($tutor, 'sanctum');
    }

    public function test_saving_the_pet_again_does_not_duplicate_the_history(): void
    {
        $payload = [
            'vaccines' => [['name' => 'V10', 'applied_date' => '2026-01-05']],
            'medications' => [['name' => 'Apoquel', 'dosage' => '5 mg', 'frequency' => '1x ao dia'], ['name' => 'Ômega 3']],
        ];

        $this->save($payload);
        $this->save($payload);
        $this->save([
            'vaccines' => [['name' => ' v10 ', 'applied_date' => '2026-01-05T00:00:00Z']],
            'medications' => [['name' => 'APOQUEL', 'dosage' => '5 MG', 'frequency' => ' 1x ao dia'], ['name' => 'ômega 3', 'dosage' => null]],
        ]);

        $this->assertSame(1, Vaccination::count());
        $this->assertSame(2, PetMedication::count());
    }

    public function test_repeated_items_in_one_payload_create_one_record_on_store_and_update(): void
    {
        $nested = [
            'vaccines' => [['name' => 'V10', 'applied_date' => '2026-01-05'], ['name' => 'v10', 'applied_date' => '2026-01-05']],
            'medications' => [['name' => 'Apoquel'], ['name' => 'apoquel ']],
        ];

        $this->save($nested);
        $this->postJson('/api/pets', ['name' => 'Rex', 'species' => 'dog', 'gender' => 'male', ...$nested])->assertCreated();

        $this->assertSame(2, Vaccination::count());
        $this->assertSame(2, PetMedication::count());
    }

    public function test_multipart_list_with_empty_next_dose_is_saved_once(): void
    {
        $payload = [
            '_method' => 'PUT',
            'vaccines' => json_encode([['name' => ' V10 ', 'applied_date' => '2026-01-05', 'next_dose_date' => '']]),
            'medications' => json_encode([['name' => 'Apoquel', 'dosage' => '', 'frequency' => '']]),
        ];

        foreach (range(1, 2) as $attempt) {
            $this->post("/api/pets/{$this->pet->id}", $payload, ['Accept' => 'application/json'])->assertOk();
        }

        $this->assertSame('V10', Vaccination::sole()->vaccine_name);
        $this->assertNull(Vaccination::sole()->next_dose_date);
        $this->assertSame(1, PetMedication::count());
    }

    public function test_different_data_still_creates_a_new_record(): void
    {
        $this->save([
            'vaccines' => [['name' => 'V10', 'applied_date' => '2026-01-05']],
            'medications' => [['name' => 'Apoquel', 'dosage' => '5 mg']],
        ]);
        $this->save([
            'vaccines' => [['name' => 'V10', 'applied_date' => '2026-02-05'], ['name' => 'Raiva', 'applied_date' => '2026-01-05']],
            'medications' => [['name' => 'Apoquel', 'dosage' => '10 mg'], ['name' => 'Apoquel', 'dosage' => '5 mg', 'frequency' => '2x ao dia']],
        ]);

        $this->assertSame(3, Vaccination::count());
        $this->assertSame(3, PetMedication::count());
    }

    public function test_deleted_vaccine_and_inactive_medication_can_be_registered_again(): void
    {
        $payload = [
            'vaccines' => [['name' => 'V10', 'applied_date' => '2026-01-05']],
            'medications' => [['name' => 'Apoquel']],
        ];
        $this->save($payload);
        Vaccination::sole()->delete();
        PetMedication::sole()->update(['active' => false]);

        $this->save($payload);

        $this->assertSame(1, Vaccination::count());
        $this->assertSame(2, PetMedication::count());
    }

    public function test_records_of_another_pet_do_not_block_the_creation(): void
    {
        $other = Pet::factory()->create(['user_id' => $this->pet->user_id]);
        Vaccination::create(['pet_id' => $other->id, 'professional_id' => $other->user_id, 'vaccine_name' => 'V10', 'application_date' => '2026-01-05', 'dose_number' => 1]);

        $this->save(['vaccines' => [['name' => 'V10', 'applied_date' => '2026-01-05']]]);

        $this->assertSame(1, $this->pet->vaccinations()->count());
    }

    public function test_empty_microchip_clears_the_field_in_json_and_multipart(): void
    {
        $this->save(['microchip_number' => null]);
        $this->assertNull($this->pet->refresh()->microchip_number);

        $this->pet->update(['microchip_number' => '981000000000001']);
        $this->post("/api/pets/{$this->pet->id}", ['_method' => 'PUT', 'microchip_number' => ''], ['Accept' => 'application/json'])->assertOk();
        $this->assertNull($this->pet->refresh()->microchip_number);
    }

    public function test_omitted_microchip_is_kept_and_two_pets_can_have_none(): void
    {
        $this->save(['name' => 'Bella']);
        $this->assertSame('981000000000001', $this->pet->refresh()->microchip_number);

        Pet::factory()->create(['user_id' => $this->pet->user_id, 'microchip_number' => null]);
        $this->save(['microchip_number' => '']);
        $this->assertNull($this->pet->refresh()->microchip_number);
    }

    /** @param  array<string, mixed>  $payload */
    private function save(array $payload): void
    {
        $this->putJson("/api/pets/{$this->pet->id}", $payload)->assertOk();
    }
}
