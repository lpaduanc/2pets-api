<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Models\Appointment;
use App\Models\Pet;
use App\Models\Reminder;
use App\Models\Service;
use App\Models\User;
use App\Support\BusinessClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** `reminders:grooming` — próximo banho no ritmo do tutor. */
class GroomingReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $tutor;

    private Pet $pet;

    private User $groomer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tutor = User::factory()->tutor()->create();
        $this->pet = Pet::factory()->create(['user_id' => $this->tutor->id, 'name' => 'Bella']);
        $this->groomer = User::factory()->professional()->create();
        $this->service = Service::create([
            'professional_id' => $this->groomer->id, 'name' => 'Banho', 'category' => 'grooming',
            'duration' => 60, 'price' => 80, 'active' => true,
        ]);
    }

    public function test_reminds_three_days_before_the_usual_interval_with_rebooking_link(): void
    {
        // Ritmo de 15 dias: 12 dias depois do último = 3 dias antes do próximo.
        foreach ([12, 27, 42] as $daysAgo) {
            $this->grooming($daysAgo);
        }

        $this->artisan('reminders:grooming')->assertSuccessful();

        $data = $this->tutor->notifications()->sole()->data;
        $this->assertSame(NotificationType::GROOMING_DUE->value, $data['type']);
        $this->assertSame(
            "/tutor/agendar/{$this->groomer->id}?service=service-{$this->service->id}&pet={$this->pet->id}",
            $data['action_url'],
        );
    }

    public function test_single_grooming_uses_the_default_interval(): void
    {
        $this->grooming(26);
        $this->artisan('reminders:grooming');
        $this->assertSame(0, Reminder::count());

        $this->travel(1)->days();
        $this->artisan('reminders:grooming');
        $this->assertSame(1, Reminder::count());
    }

    public function test_one_long_gap_does_not_change_the_rhythm(): void
    {
        foreach ([12, 27, 42, 102] as $daysAgo) {
            $this->grooming($daysAgo);
        }

        $this->artisan('reminders:grooming');

        $this->assertSame(1, Reminder::count());
    }

    public function test_reminds_only_once_per_grooming(): void
    {
        $this->grooming(27);

        $this->artisan('reminders:grooming');
        $this->artisan('reminders:grooming');

        $this->assertSame(1, $this->tutor->notifications()->count());
    }

    public function test_stays_quiet_when_the_next_one_is_already_booked(): void
    {
        $this->grooming(27);
        $this->grooming(-5, 'pending');

        $this->artisan('reminders:grooming');

        $this->assertSame(0, Reminder::count());
    }

    public function test_cancelled_future_grooming_does_not_silence_the_reminder(): void
    {
        $this->grooming(27);
        $this->grooming(-5, 'cancelled');

        $this->artisan('reminders:grooming');

        $this->assertSame(1, Reminder::count());
    }

    public function test_does_not_chase_a_tutor_long_after_the_due_date(): void
    {
        $this->grooming(60);

        $this->artisan('reminders:grooming');

        $this->assertSame(0, Reminder::count());
    }

    private function grooming(int $daysAgo, string $status = 'completed'): Appointment
    {
        return Appointment::create([
            'professional_id' => $this->groomer->id,
            'client_id' => $this->tutor->id,
            'pet_id' => $this->pet->id,
            'service_id' => $this->service->id,
            'appointment_date' => BusinessClock::today()->subDays($daysAgo),
            'appointment_time' => '10:00:00',
            'duration' => 60,
            'type' => 'grooming',
            'status' => $status,
        ]);
    }
}
