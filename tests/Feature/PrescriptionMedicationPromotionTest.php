<?php

namespace Tests\Feature;

use App\Enums\VetAccessLevel;
use App\Models\Pet;
use App\Models\PetMedication;
use App\Models\PetVetAccess;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * `POST /api/prescriptions/{id}/items/{itemId}/promote-to-medication` — doc de domínio
 * docs/atendimento-veterinario/02-receituario-dominio.md §5.2. SEMPRE ação explícita do
 * tutor: nunca automática, nunca do profissional.
 */
class PrescriptionMedicationPromotionTest extends TestCase
{
    use RefreshDatabase;

    private User $professional;

    private User $tutor;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->professional = User::factory()->professional()->create();
        $this->tutor = User::factory()->tutor()->create();
        $this->pet = Pet::factory()->create(['user_id' => $this->tutor->id]);

        PetVetAccess::create([
            'pet_id' => $this->pet->id,
            'veterinarian_id' => $this->professional->id,
            'granted_by' => $this->tutor->id,
            'access_level' => VetAccessLevel::WRITE,
            'status' => PetVetAccess::STATUS_ACCEPTED,
            'is_active' => true,
            'granted_at' => now(),
            'responded_at' => now(),
        ]);
    }

    public function test_tutor_can_promote_an_issued_continuous_use_item(): void
    {
        $item = $this->createIssuedItem(['is_continuous_use' => true]);

        Sanctum::actingAs($this->tutor);

        $this->postJson($this->promoteUrl($item))
            ->assertCreated()
            ->assertJsonPath('data.pet_id', $this->pet->id)
            ->assertJsonPath('data.prescribed_by', $this->professional->id);

        $this->assertDatabaseHas('pet_medications', [
            'pet_id' => $this->pet->id,
            'prescribed_by' => $this->professional->id,
            'active' => true,
        ]);
    }

    public function test_the_professional_who_wrote_it_cannot_promote_it(): void
    {
        $item = $this->createIssuedItem(['is_continuous_use' => true]);

        Sanctum::actingAs($this->professional);

        $this->postJson($this->promoteUrl($item))->assertStatus(403);
    }

    public function test_a_stranger_cannot_promote_someone_elses_item(): void
    {
        $item = $this->createIssuedItem(['is_continuous_use' => true]);

        Sanctum::actingAs(User::factory()->tutor()->create());

        $this->postJson($this->promoteUrl($item))->assertStatus(403);
    }

    public function test_an_item_not_marked_as_continuous_use_cannot_be_promoted(): void
    {
        $item = $this->createIssuedItem(['is_continuous_use' => false]);

        Sanctum::actingAs($this->tutor);

        $this->postJson($this->promoteUrl($item))->assertStatus(422);
        $this->assertDatabaseCount('pet_medications', 0);
    }

    public function test_treatment_with_days_gets_interval_and_an_inclusive_end(): void
    {
        // 22h de 10/03 em São Paulo.
        $this->travelTo('2027-03-11 01:00:00');
        $item = $this->createIssuedItem(['duration_text' => '7 dias', 'frequency' => 'tid', 'dose_value' => 10]);

        Sanctum::actingAs($this->tutor);

        $data = $this->postJson($this->promoteUrl($item))->assertCreated()
            ->assertJsonPath('data.dose_interval_hours', 8)
            ->assertJsonPath('data.first_dose_time', null)
            ->assertJsonPath('data.reminders_enabled', false)
            ->assertJsonPath('data.next_dose_at', null)
            ->assertJsonPath('data.prescription_item_id', $item->id)
            ->assertJsonPath('data.dosage', '10 mg')
            ->json('data');
        $this->assertStringStartsWith('2027-03-10', $data['start_date']);
        $this->assertStringStartsWith('2027-03-16', $data['end_date']);
    }

    public function test_continuous_use_has_no_end_and_unlisted_interval_stays_empty(): void
    {
        $item = $this->createIssuedItem([
            'is_continuous_use' => true, 'duration_text' => '30 dias', 'frequency' => 'every_x_hours', 'frequency_custom_hours' => 36,
        ]);

        Sanctum::actingAs($this->tutor);

        $this->postJson($this->promoteUrl($item))->assertCreated()
            ->assertJsonPath('data.end_date', null)
            ->assertJsonPath('data.dose_interval_hours', null)
            ->assertJsonPath('data.dosage', '0,1 mg');
    }

    public function test_item_without_dose_or_frequency_and_with_a_long_name_can_be_promoted(): void
    {
        $item = $this->createIssuedItem([
            'is_continuous_use' => true, 'commercial_name' => str_repeat('ã', 255), 'dose_value' => null, 'frequency' => null,
        ]);

        Sanctum::actingAs($this->tutor);

        $this->postJson($this->promoteUrl($item))->assertCreated();
    }

    public function test_promoting_twice_returns_the_same_medication_until_it_is_archived(): void
    {
        $item = $this->createIssuedItem(['is_continuous_use' => true]);

        Sanctum::actingAs($this->tutor);

        $first = $this->postJson($this->promoteUrl($item))->assertCreated()->json('data.id');
        $this->postJson($this->promoteUrl($item))->assertOk()->assertJsonPath('data.id', $first);
        $this->assertDatabaseCount('pet_medications', 1);

        PetMedication::sole()->delete();
        $this->assertNotSame($first, $this->postJson($this->promoteUrl($item))->assertCreated()->json('data.id'));
    }

    public function test_a_not_yet_issued_item_cannot_be_promoted(): void
    {
        $prescription = Prescription::create([
            'pet_id' => $this->pet->id,
            'professional_id' => $this->professional->id,
            'prescription_date' => now()->toDateString(),
            'standalone_reason' => 'remote_orientation',
        ]);
        $item = $prescription->items()->create([
            'position' => 1,
            'commercial_name' => 'Levotiroxina',
            'is_continuous_use' => true,
        ]);

        Sanctum::actingAs($this->tutor);

        $this->postJson($this->promoteUrl($item))->assertStatus(404);
    }

    public function test_an_item_of_a_cancelled_prescription_cannot_be_promoted(): void
    {
        $item = $this->createIssuedItem(['is_continuous_use' => true]);
        $item->prescription->forceFill(['canceled_at' => now(), 'canceled_reason' => 'Dose errada'])->save();
        Sanctum::actingAs($this->tutor);

        $this->postJson($this->promoteUrl($item))->assertUnprocessable();
        $this->assertDatabaseCount('pet_medications', 0);
    }

    /** "10.000 mg" se lê dez mil em português. */
    public function test_prescription_pdf_prints_the_dose_in_brazilian_format(): void
    {
        $whole = $this->createIssuedItem(['dose_value' => 10]);
        $half = $this->createIssuedItem(['dose_value' => 2.5]);

        $html = fn (PrescriptionItem $item): string => view('pdfs.prescription', [
            'prescription' => Prescription::with(['professional.professional', 'pet.user', 'items'])->find($item->prescription_id),
        ])->render();

        $this->assertStringContainsString('<td>10 mg</td>', $html($whole));
        $this->assertStringNotContainsString('10.000', $html($whole));
        $this->assertStringContainsString('<td>2,5 mg</td>', $html($half));
    }

    /**
     * @param  array<string, mixed>  $itemOverrides
     */
    private function createIssuedItem(array $itemOverrides): PrescriptionItem
    {
        $prescription = Prescription::create([
            'pet_id' => $this->pet->id,
            'professional_id' => $this->professional->id,
            'prescription_date' => now()->toDateString(),
            'standalone_reason' => 'continuous_medication_renewal',
        ]);
        // `issued_at` fica fora de `$fillable` de propósito (só `PrescriptionLifecycleService`
        // grava essa coluna) — o teste simula o estado "já emitida" diretamente.
        $prescription->forceFill(['issued_at' => now()])->save();

        return $prescription->items()->create(array_merge([
            'position' => 1,
            'commercial_name' => 'Levotiroxina',
            'dose_value' => 0.1,
            'dose_unit' => 'mg',
            'frequency' => 'sid',
        ], $itemOverrides));
    }

    private function promoteUrl(PrescriptionItem $item): string
    {
        return "/api/prescriptions/{$item->prescription_id}/items/{$item->id}/promote-to-medication";
    }
}
