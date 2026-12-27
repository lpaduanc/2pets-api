<?php

namespace Tests\Feature\Appointment;

use App\Enums\OrganizationRole;
use App\Models\Appointment;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Pet;
use App\Models\Service;
use App\Models\User;
use App\Support\BusinessClock;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Agenda única: filtros, lista paginada, semana e gestão do horário de um colega. */
class TeamAgendaTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $owner;

    private User $vet;

    private User $client;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->organization = Organization::factory()->create();
        $this->owner = $this->professional('clinic_owner');
        $this->vet = $this->professional('clinic_vet', 'vet_freelancer');
        OrganizationMember::factory()->owner()->for($this->organization, 'organization')->create(['user_id' => $this->owner->id]);
        OrganizationMember::factory()->for($this->organization, 'organization')->create(['user_id' => $this->vet->id, 'role' => OrganizationRole::VETERINARIAN->value]);
        $this->client = User::factory()->tutor()->create();
        $this->pet = Pet::factory()->create(['user_id' => $this->client->id]);
        Sanctum::actingAs($this->owner);
    }

    public function test_list_reaches_every_appointment_through_pages(): void
    {
        for ($day = 1; $day <= 23; $day++) {
            $this->appointment($this->owner, ['appointment_date' => BusinessClock::today()->addDays($day)->toDateString()]);
        }

        $first = $this->getJson('/api/professional/agenda/list?from='.BusinessClock::todayString())->assertOk();
        $second = $this->getJson('/api/professional/agenda/list?page=2&from='.BusinessClock::todayString())->assertOk();

        $this->assertSame(23, $first->json('meta.total'));
        $ids = collect($first->json('data'))->merge($second->json('data'))->pluck('id');
        $this->assertCount(23, $ids->unique());
    }

    public function test_list_filters_by_service_name_across_professionals_and_by_type_without_service(): void
    {
        $ownerBath = $this->service($this->owner, 'Banho');
        $vetBath = $this->service($this->vet, ' banho ');
        $clip = $this->service($this->owner, 'Tosa');
        $byColumn = $this->appointment($this->owner, ['service_id' => $ownerBath->id, 'type' => 'grooming']);
        $byLine = $this->appointment($this->vet, ['type' => 'grooming']);
        $byLine->services()->create(['service_id' => $vetBath->id, 'quantity' => 1, 'unit_price' => 50]);
        $other = $this->appointment($this->owner, ['service_id' => $clip->id, 'type' => 'grooming']);
        $untitled = $this->appointment($this->owner, ['type' => 'grooming']);

        $this->assertEqualsCanonicalizing([$byColumn->id, $byLine->id], $this->listIds(['services' => ['Banho']]));
        $this->assertEqualsCanonicalizing([$byColumn->id, $byLine->id, $other->id], $this->listIds(['services' => ['Banho', 'Tosa']]));
        $this->assertSame([$untitled->id], $this->listIds(['services' => ['Banho e Tosa']]));
        $this->assertSame([$byLine->id], $this->listIds(['services' => ['Banho'], 'professional_ids' => [$this->vet->id]]));
    }

    public function test_filters_merge_repeated_service_names_and_tell_who_manages(): void
    {
        $this->service($this->owner, 'Banho');
        $this->service($this->vet, 'banho');

        $response = $this->getJson('/api/professional/agenda/filters')->assertOk()->assertJsonPath('manages_team', true);

        $this->assertCount(1, $response->json('services'));
        $this->assertCount(2, $response->json('catalog'));
        $this->assertCount(2, $response->json('professionals'));

        Sanctum::actingAs($this->vet);
        $this->getJson('/api/professional/agenda/filters')->assertOk()->assertJsonPath('manages_team', false);
    }

    public function test_vet_lists_only_the_own_agenda_even_when_asking_for_a_colleague(): void
    {
        $this->appointment($this->owner);
        $own = $this->appointment($this->vet);
        Sanctum::actingAs($this->vet);

        $this->assertSame([$own->id], $this->listIds([]));
        $this->assertSame([], $this->listIds(['professional_ids' => [$this->owner->id]]));
    }

    public function test_week_brings_seven_days_and_the_service_label(): void
    {
        $bath = $this->service($this->owner, 'Banho');
        $inside = $this->appointment($this->owner, ['appointment_date' => BusinessClock::today()->addDays(6)->toDateString(), 'service_id' => $bath->id]);
        $this->appointment($this->owner, ['appointment_date' => BusinessClock::today()->addDays(7)->toDateString()]);

        $appointments = collect($this->getJson('/api/professional/agenda/day?days=7&date='.BusinessClock::todayString())->assertOk()->json('resources'))
            ->firstWhere('id', $this->owner->id)['appointments'];

        $this->assertSame([$inside->id], array_column($appointments, 'id'));
        $this->assertSame(['Banho'], $appointments[0]['service_labels']);
    }

    public function test_owner_schedules_for_a_colleague_with_the_clinic_catalog(): void
    {
        $this->appointment($this->owner); // torna o tutor cliente do dono
        $bath = $this->service($this->owner, 'Banho');

        $id = $this->postJson('/api/professional/appointments', $this->payload([
            'professional_id' => $this->vet->id,
            'services' => [['service_id' => $bath->id]],
        ]))->assertCreated()->json('data.id');

        $created = Appointment::with('services')->findOrFail($id);
        $this->assertSame($this->vet->id, $created->professional_id);
        $this->assertSame($bath->id, $created->services->first()->service_id);
    }

    public function test_vet_cannot_schedule_for_a_colleague_nor_owner_for_a_stranger(): void
    {
        $this->appointment($this->owner);
        $this->appointment($this->vet);
        $stranger = $this->professional('vet_freelancer');

        $this->postJson('/api/professional/appointments', $this->payload(['professional_id' => $stranger->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('professional_id');

        Sanctum::actingAs($this->vet);
        $this->postJson('/api/professional/appointments', $this->payload(['professional_id' => $this->owner->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('professional_id');
    }

    public function test_owner_manages_the_colleague_appointment_and_the_vet_does_not(): void
    {
        $ofVet = $this->appointment($this->vet);
        $ofOwner = $this->appointment($this->owner);

        $this->postJson("/api/professional/appointments/{$ofVet->id}/check-in")->assertOk();
        $this->putJson("/api/professional/appointments/{$ofVet->id}", ['reason' => 'Retorno'])->assertOk();
        $this->deleteJson("/api/professional/appointments/{$ofVet->id}")->assertOk();

        Sanctum::actingAs($this->vet);
        $this->postJson("/api/professional/appointments/{$ofOwner->id}/check-in")->assertNotFound();
        $this->putJson("/api/professional/appointments/{$ofOwner->id}", ['reason' => 'x'])->assertNotFound();
        $this->deleteJson("/api/professional/appointments/{$ofOwner->id}")->assertNotFound();
        $this->postJson("/api/professional/appointments/{$ofOwner->id}/confirm")->assertForbidden();
    }

    public function test_owner_of_another_clinic_does_not_reach_the_appointment(): void
    {
        $appointment = $this->appointment($this->vet);
        $outsider = $this->professional('clinic_owner');
        OrganizationMember::factory()->owner()->for(Organization::factory()->create(), 'organization')->create(['user_id' => $outsider->id]);
        Sanctum::actingAs($outsider);

        $this->putJson("/api/professional/appointments/{$appointment->id}", ['reason' => 'x'])->assertNotFound();
        $this->assertSame([], $this->listIds(['professional_ids' => [$this->vet->id]]));
    }

    public function test_new_patient_goes_to_the_colleague_and_keeps_the_services(): void
    {
        $bath = $this->service($this->owner, 'Banho', 80);
        $this->owner->assignRole('vet_freelancer');

        $id = $this->postJson('/api/professional/appointments/new-patient', [
            'professional_id' => $this->vet->id, 'tutor_cpf' => '52998224725', 'tutor_name' => 'Ana', 'pet_name' => 'Mel', 'pet_species' => 'dog',
            'appointment_date' => BusinessClock::todayString(), 'appointment_time' => '10:00', 'type' => 'grooming',
            'services' => [['service_id' => $bath->id]],
        ])->assertCreated()->json('data.appointment.id');

        $created = Appointment::with('services')->findOrFail($id);
        $this->assertSame($this->vet->id, $created->professional_id);
        $this->assertEquals(80, $created->price);
        $this->assertCount(1, $created->services);
    }

    private function professional(string ...$roles): User
    {
        $user = User::factory()->professional()->create();
        $user->syncRoles($roles);

        return $user;
    }

    private function service(User $professional, string $name, float $price = 50): Service
    {
        return Service::create(['professional_id' => $professional->id, 'organization_id' => $this->organization->id, 'name' => $name, 'category' => 'grooming', 'duration' => 30, 'price' => $price, 'active' => true]);
    }

    /** @param  array<string, mixed>  $data */
    private function appointment(User $professional, array $data = []): Appointment
    {
        return Appointment::create([
            'professional_id' => $professional->id, 'client_id' => $this->client->id, 'pet_id' => $this->pet->id,
            'appointment_date' => BusinessClock::todayString(), 'appointment_time' => '09:00', 'duration' => 30, 'type' => 'consultation', 'status' => 'scheduled', ...$data,
        ]);
    }

    /** @param  array<string, mixed>  $extra
     * @return array<string, mixed> */
    private function payload(array $extra): array
    {
        return ['client_id' => $this->client->id, 'pet_id' => $this->pet->id, 'appointment_date' => BusinessClock::todayString(), 'appointment_time' => '15:00', 'type' => 'consultation', ...$extra];
    }

    /** @param  array<string, mixed>  $filters
     * @return list<int> */
    private function listIds(array $filters): array
    {
        return array_column($this->getJson('/api/professional/agenda/list?'.http_build_query($filters))->assertOk()->json('data'), 'id');
    }
}
