<?php

namespace Tests\Feature;

use App\Models\Pet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Número do RG Animal (SinPatinhas) no cadastro do pet. */
class PetAnimalRegistryNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_tutor_saves_and_reads_the_number(): void
    {
        [$tutor, $pet] = $this->tutorWithPet();

        $this->actingAs($tutor, 'sanctum')
            ->putJson("/api/pets/{$pet->id}", ['animal_registry_number' => 'BR-123456'])
            ->assertOk();

        $this->getJson("/api/pets/{$pet->id}")
            ->assertOk()
            ->assertJsonPath('data.animal_registry_number', 'BR-123456');
    }

    public function test_tutor_can_clear_the_number(): void
    {
        [$tutor, $pet] = $this->tutorWithPet(['animal_registry_number' => 'BR-123456']);

        $this->actingAs($tutor, 'sanctum')
            ->putJson("/api/pets/{$pet->id}", ['animal_registry_number' => ''])
            ->assertOk();

        $this->assertNull($pet->refresh()->animal_registry_number);
    }

    public function test_rejects_number_longer_than_the_column(): void
    {
        [$tutor, $pet] = $this->tutorWithPet();

        $this->actingAs($tutor, 'sanctum')
            ->putJson("/api/pets/{$pet->id}", ['animal_registry_number' => str_repeat('9', 51)])
            ->assertJsonValidationErrorFor('animal_registry_number');
    }

    public function test_public_card_never_exposes_the_number(): void
    {
        [, $pet] = $this->tutorWithPet(['animal_registry_number' => 'BR-123456']);

        $response = $this->getJson("/api/public/pet-card/{$pet->public_id}")->assertOk();

        $this->assertStringNotContainsString('BR-123456', $response->getContent());
    }

    /** @return array{User, Pet} */
    private function tutorWithPet(array $attributes = []): array
    {
        $tutor = User::factory()->create(['role' => 'tutor']);

        return [$tutor, Pet::factory()->create(['user_id' => $tutor->id, ...$attributes])];
    }
}
