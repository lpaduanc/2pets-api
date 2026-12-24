<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Pet;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Bloco `rebooking` de `GET /appointments` — "Agendar de novo" no app do tutor. */
class AppointmentRebookingTest extends TestCase
{
    use RefreshDatabase;

    private User $tutor;

    private Pet $pet;

    private User $vet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tutor = User::factory()->tutor()->create();
        $this->pet = Pet::factory()->create(['user_id' => $this->tutor->id]);
        $this->vet = User::factory()->professional()->create();
        Sanctum::actingAs($this->tutor);
    }

    public function test_self_employed_appointment_points_to_the_same_professional_and_service(): void
    {
        $service = $this->service();
        $this->appointment(['service_id' => $service->id]);

        $this->getJson('/api/appointments')->assertOk()
            ->assertJsonPath('data.0.service_name', 'Consulta Geral')
            ->assertJsonPath('data.0.rebooking', [
                'professional_id' => $this->vet->id,
                'service_key' => "service-{$service->id}",
                'pet_id' => $this->pet->id,
                'attendant_id' => null,
            ]);
    }

    public function test_clinic_appointment_points_to_the_establishment_and_keeps_who_attended(): void
    {
        $owner = User::factory()->professional()->create();
        $organization = Organization::factory()->create();
        OrganizationMember::factory()->owner()->create(['organization_id' => $organization->id, 'user_id' => $owner->id]);
        OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $this->vet->id]);
        $service = $this->service(['organization_id' => $organization->id]);
        $this->appointment(['service_id' => $service->id, 'organization_id' => $organization->id]);

        $this->getJson('/api/appointments')->assertOk()
            ->assertJsonPath('data.0.rebooking', [
                'professional_id' => $owner->id,
                'service_key' => 'Consulta Geral::consultation',
                'pet_id' => $this->pet->id,
                'attendant_id' => $this->vet->id,
            ]);
    }

    public function test_deleted_service_still_allows_rebooking_without_preselection(): void
    {
        $service = $this->service();
        $this->appointment(['service_id' => $service->id]);
        $service->delete();

        $this->getJson('/api/appointments')->assertOk()
            ->assertJsonPath('data.0.service_name', null)
            ->assertJsonPath('data.0.rebooking.professional_id', $this->vet->id)
            ->assertJsonPath('data.0.rebooking.service_key', null);
    }

    private function service(array $attributes = []): Service
    {
        return Service::create([
            'professional_id' => $this->vet->id, 'name' => 'Consulta Geral', 'category' => 'consultation',
            'duration' => 30, 'price' => 150, 'active' => true, ...$attributes,
        ]);
    }

    private function appointment(array $attributes): Appointment
    {
        return Appointment::create([
            'professional_id' => $this->vet->id, 'client_id' => $this->tutor->id, 'pet_id' => $this->pet->id,
            'appointment_date' => now()->subDays(10)->startOfDay(), 'appointment_time' => '14:30:00',
            'duration' => 30, 'type' => 'consultation', 'status' => 'completed', ...$attributes,
        ]);
    }
}
