<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Availability;
use App\Models\BlockedTime;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Pet;
use App\Models\Professional;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** "Próximo horário livre" da página pública, e a agenda em hora de Brasília por trás dele. */
class PublicNextSlotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Segunda, 12:20 em Brasília (15:20 UTC).
        $this->travelTo(Carbon::parse('2026-12-28 15:20:00', 'UTC'));
    }

    private function professional(string $category = 'consultation', ?int $organizationId = null): User
    {
        $user = User::factory()->professional()->create();
        Professional::factory()->create(['user_id' => $user->id]);
        Service::create([
            'professional_id' => $user->id, 'organization_id' => $organizationId, 'name' => 'Consulta',
            'category' => $category, 'duration' => 30, 'price' => 150, 'active' => true,
        ]);

        return $user;
    }

    private function opens(User $user, int $weekday, string $from, string $to, ?int $organizationId = null): void
    {
        Availability::create([
            'professional_id' => $user->id, 'organization_id' => $organizationId, 'day_of_week' => $weekday,
            'start_time' => $from, 'end_time' => $to, 'slot_duration' => 30, 'buffer_time' => 0, 'is_active' => true,
        ]);
    }

    private function appointment(User $user, string $time): Appointment
    {
        $tutor = User::factory()->tutor()->create();

        return Appointment::create([
            'professional_id' => $user->id, 'client_id' => $tutor->id,
            'pet_id' => Pet::factory()->create(['user_id' => $tutor->id])->id,
            'appointment_date' => '2026-12-28', 'appointment_time' => $time, 'duration' => 30,
            'type' => 'consultation', 'status' => 'scheduled', 'booking_source' => 'professional',
        ]);
    }

    private function assertNextSlot(User $user, ?string $expected): void
    {
        $this->getJson("/api/public/professionals/{$user->id}/next-slot")
            ->assertOk()->assertExactJson(['data' => ['starts_at' => $expected]]);
    }

    public function test_visitor_sees_the_first_slot_still_ahead_in_brasilia_time(): void
    {
        $user = $this->professional();
        $this->opens($user, 1, '08:00', '18:00');

        $this->assertNextSlot($user, '2026-12-28T12:30');
    }

    public function test_slot_taken_by_the_clinic_itself_is_skipped(): void
    {
        $user = $this->professional();
        $this->opens($user, 1, '08:00', '18:00');
        $this->appointment($user, '12:30');

        $this->assertNextSlot($user, '2026-12-28T13:00');
    }

    /** O bloqueio é gravado como instante: 15h UTC são 12h em Brasília. */
    public function test_blocked_period_is_skipped_at_the_right_hour(): void
    {
        $user = $this->professional();
        $this->opens($user, 1, '08:00', '18:00');
        BlockedTime::create([
            'professional_id' => $user->id, 'start_datetime' => '2026-12-28 15:00:00', 'end_datetime' => '2026-12-28 17:00:00',
        ]);

        $this->assertNextSlot($user, '2026-12-28T14:00');
    }

    public function test_moves_to_the_next_working_day_when_today_is_over(): void
    {
        $user = $this->professional();
        $this->opens($user, 1, '08:00', '12:00');
        $this->opens($user, 3, '09:00', '12:00');

        $this->assertNextSlot($user, '2026-12-30T09:00');
    }

    public function test_team_shows_the_earliest_slot_of_any_member(): void
    {
        $owner = $this->professional('boarding');
        $organization = Organization::factory()->create();
        $late = $this->professional('consultation', $organization->id);
        $early = $this->professional('consultation', $organization->id);
        foreach ([[$owner, 'owner'], [$late, 'veterinarian'], [$early, 'veterinarian']] as [$user, $role]) {
            OrganizationMember::create([
                'organization_id' => $organization->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true, 'hire_date' => '2026-01-01',
            ]);
        }
        $this->opens($late, 1, '16:00', '18:00', $organization->id);
        $this->opens($early, 1, '15:00', '18:00', $organization->id);

        $this->assertNextSlot($owner, '2026-12-28T15:00');
    }

    public function test_without_schedule_or_bookable_service_there_is_no_slot(): void
    {
        $this->assertNextSlot($this->professional(), null);

        $boarding = $this->professional('boarding');
        $this->opens($boarding, 1, '08:00', '18:00');
        $this->assertNextSlot($boarding, null);
    }

    public function test_hidden_profile_has_no_slot_to_reveal(): void
    {
        $user = $this->professional();
        $user->forceFill(['registration_status' => 'pending'])->save();

        $this->getJson("/api/public/professionals/{$user->id}/next-slot")->assertNotFound();
    }

    /** O horário anunciado precisa ser aceito: antes, tudo até 3h à frente era "passado". */
    public function test_announced_slot_can_be_booked_and_records_the_time(): void
    {
        $user = $this->professional();
        $this->opens($user, 1, '08:00', '18:00');
        $tutor = User::factory()->tutor()->create();
        Sanctum::actingAs($tutor);

        $this->postJson('/api/public/booking', [
            'professional_id' => $user->id,
            'service_id' => Service::where('professional_id', $user->id)->value('id'),
            'pet_id' => Pet::factory()->create(['user_id' => $tutor->id])->id,
            'appointment_date' => '2026-12-28T12:30:00.000000Z',
        ])->assertCreated();

        $appointment = Appointment::where('client_id', $tutor->id)->sole();
        $this->assertSame('12:30', $appointment->appointment_time->format('H:i'));
        $this->assertNextSlot($user, '2026-12-28T13:00');
    }
}
