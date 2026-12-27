<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Pet;
use App\Models\Professional;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Lembretes de 24 h e 2 h, em hora de Brasília. */
class AppointmentReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $tutor;

    protected function setUp(): void
    {
        parent::setUp();
        // Segunda, 22:00 em Brasília; em UTC já é terça, 01:00.
        $this->travelTo(Carbon::parse('2026-12-29 01:00:00', 'UTC'));
        $this->tutor = User::factory()->tutor()->create();
    }

    private function appointment(string $date, ?string $time, string $status = 'scheduled'): Appointment
    {
        $professional = User::factory()->professional()->create();
        Professional::factory()->create(['user_id' => $professional->id, 'business_name' => 'Clínica Sol']);

        return Appointment::create([
            'professional_id' => $professional->id, 'client_id' => $this->tutor->id,
            'pet_id' => Pet::factory()->create(['user_id' => $this->tutor->id])->id,
            'appointment_date' => $date, 'appointment_time' => $time, 'duration' => 30,
            'type' => 'consultation', 'status' => $status, 'booking_source' => 'professional',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function remindersAfterRunning(): array
    {
        $this->artisan('notifications:send')->assertSuccessful();

        return $this->tutor->notifications()->get()->pluck('data')->all();
    }

    #[DataProvider('dueAppointments')]
    public function test_reminder_is_sent_at_the_right_time(string $date, ?string $time, string $status, string $type, string $when): void
    {
        $this->appointment($date, $time, $status);

        $reminders = $this->remindersAfterRunning();

        $this->assertCount(1, $reminders);
        $this->assertSame($type, $reminders[0]['type']);
        $this->assertSame('/tutor/appointments', $reminders[0]['action_url']);
        $this->assertStringContainsString("Clínica Sol em {$when}.", $reminders[0]['message']);
    }

    /** @return array<string, array{string, ?string, string, string, string}> */
    public static function dueAppointments(): array
    {
        return [
            '24h, marcado pela clínica' => ['2026-12-29', '22:00', 'scheduled', 'appointment_reminder_24h', '29/12/2026 às 22:00'],
            '24h, já confirmado' => ['2026-12-29', '22:00', 'confirmed', 'appointment_reminder_24h', '29/12/2026 às 22:00'],
            '2h, na virada do dia' => ['2026-12-29', '00:00', 'confirmed', 'appointment_reminder_2h', '29/12/2026 às 00:00'],
            'antigo, com a hora só na data' => ['2026-12-29 22:05:00', null, 'scheduled', 'appointment_reminder_24h', '29/12/2026 às 22:05'],
        ];
    }

    #[DataProvider('notDueAppointments')]
    public function test_no_reminder_when_it_is_not_due(string $date, ?string $time, string $status): void
    {
        $this->appointment($date, $time, $status);

        $this->assertSame([], $this->remindersAfterRunning());
    }

    /** @return array<string, array{string, ?string, string}> */
    public static function notDueAppointments(): array
    {
        return [
            '24h contadas em UTC' => ['2026-12-30', '01:00', 'scheduled'],
            'ainda sem resposta da clínica' => ['2026-12-29', '22:00', 'pending'],
            'cancelado' => ['2026-12-29', '22:00', 'cancelled'],
            'sem hora' => ['2026-12-29', null, 'scheduled'],
        ];
    }

    public function test_reminder_is_not_repeated_but_a_rescheduled_visit_gets_a_new_one(): void
    {
        $appointment = $this->appointment('2026-12-29', '22:05');
        $this->appointment('2026-12-29', '22:00');

        $this->assertCount(2, $this->remindersAfterRunning());

        $this->travel(10)->minutes();
        $this->assertCount(2, $this->remindersAfterRunning());

        $appointment->update(['appointment_time' => '22:15']);
        $this->assertCount(3, $this->remindersAfterRunning());
    }
}
