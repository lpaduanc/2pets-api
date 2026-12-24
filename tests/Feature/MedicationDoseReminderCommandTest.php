<?php

namespace Tests\Feature;

use App\Enums\DoseStatus;
use App\Enums\NotificationChannel;
use App\Enums\NotificationType;
use App\Models\MedicationDose;
use App\Models\Pet;
use App\Models\PetMedication;
use App\Models\Prescription;
use App\Models\Reminder;
use App\Models\User;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\InAppNotification;
use App\Services\Medication\MedicationDoseLedger;
use App\Services\Notification\NotificationService;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** `reminders:medication-doses`: um aviso por dose, na hora dela. */
class MedicationDoseReminderCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $tutor;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();

        // 08h03 em São Paulo.
        $this->travelTo('2027-03-10 11:03:00');
        $this->tutor = User::factory()->tutor()->create();
        $this->pet = Pet::factory()->create(['user_id' => $this->tutor->id, 'name' => 'Bella']);
    }

    public function test_due_dose_sends_one_notice_with_the_contract_text(): void
    {
        $medication = $this->medication();

        $this->runCommand();
        $this->travel(5)->minutes();
        $this->runCommand();

        $data = $this->tutor->notifications()->sole()->data;
        $this->assertSame('medication_reminder', $data['type']);
        $this->assertSame('Hora do remédio de Bella', $data['title']);
        $this->assertSame('Amoxicilina, 1 comprimido', $data['message']);
        $this->assertSame("/tutor/pets/{$this->pet->id}/health#medications", $data['action_url']);
        $this->assertEquals(['pet_id' => $this->pet->id, 'medication_id' => $medication->id, 'scheduled_at' => '2027-03-10T11:00:00Z'], $data['data']);
        $this->assertNotNull(MedicationDose::sole()->notified_at);
    }

    public function test_each_dose_has_its_own_notice(): void
    {
        $this->medication(['dosage' => '']);

        $this->runCommand();
        $this->travel(8)->hours();
        $this->runCommand();

        $this->assertSame(2, $this->tutor->notifications()->count());
        $this->assertSame('Amoxicilina', $this->tutor->notifications()->first()->data['message']);
    }

    public function test_push_goes_out_and_email_does_not(): void
    {
        $this->assertSame([NotificationChannel::PUSH], app(NotificationService::class)->getDefaultChannels(NotificationType::MEDICATION_REMINDER));
        Notification::fake();
        $this->medication();

        $this->runCommand();

        Notification::assertSentTo($this->tutor, InAppNotification::class, fn ($notification, array $channels): bool => $channels === ['database', FcmChannel::class]);
        Notification::assertCount(1);
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_notice_window_is_thirty_minutes(): void
    {
        $this->medication();

        $this->travelTo('2027-03-10 10:59:59');
        $this->runCommand();
        $this->travelTo('2027-03-10 11:30:00');
        $this->runCommand();
        $this->assertNoNotice();

        $this->travelTo('2027-03-10 11:29:59');
        $this->runCommand();
        $this->assertSame(1, $this->tutor->notifications()->count());
    }

    public function test_last_night_dose_is_sent_after_local_midnight(): void
    {
        $this->medication(['first_dose_time' => '23:55', 'end_date' => '2027-03-10']);

        $this->travelTo('2027-03-11 03:05:00');
        $this->runCommand();

        $this->assertSame(1, $this->tutor->notifications()->count());
    }

    public function test_recorded_dose_is_not_announced_and_the_undone_one_is(): void
    {
        $medication = $this->medication();
        $dose = CarbonImmutable::parse('2027-03-10 11:00:00');
        $ledger = app(MedicationDoseLedger::class);
        $ledger->record($medication, $dose, DoseStatus::GIVEN, $this->tutor);
        $this->runCommand();
        $this->assertNoNotice();

        $ledger->undo($medication, $dose);
        $this->runCommand();
        $this->runCommand();
        $this->assertSame(1, $this->tutor->notifications()->count());
    }

    public function test_only_one_execution_can_claim_a_dose(): void
    {
        $medication = $this->medication();
        $dose = CarbonImmutable::parse('2027-03-10 11:00:00');
        $ledger = app(MedicationDoseLedger::class);

        $this->assertTrue($ledger->claimNotice($medication, $dose));
        $this->assertFalse($ledger->claimNotice($medication, $dose));
        $this->runCommand();
        $this->assertNoNotice();
    }

    public function test_stopped_medications_deleted_pets_and_inactive_tutors_are_silent(): void
    {
        $this->medication(['active' => false]);
        $this->medication(['reminders_enabled' => false]);
        $this->medication(['start_date' => '2027-03-01', 'end_date' => '2027-03-09']);
        $this->medication(['start_date' => '2027-03-11']);
        $this->medication()->delete();

        $deletedPet = Pet::factory()->create(['user_id' => $this->tutor->id]);
        $this->medication(['pet_id' => $deletedPet->id]);
        $deletedPet->delete();

        $deletedTutor = User::factory()->tutor()->create();
        $this->medication(['pet_id' => Pet::factory()->create(['user_id' => $deletedTutor->id])->id]);
        $deletedTutor->delete();

        $deactivated = User::factory()->tutor()->create();
        $deactivated->forceFill(['deactivated_at' => now()])->save();
        $this->medication(['pet_id' => Pet::factory()->create(['user_id' => $deactivated->id])->id]);

        $this->runCommand();

        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame(0, MedicationDose::count());
    }

    public function test_failure_in_one_does_not_stop_the_others(): void
    {
        $failing = User::factory()->tutor()->create();
        $this->medication(['pet_id' => Pet::factory()->create(['user_id' => $failing->id])->id]);
        $this->medication();
        Event::listen(NotificationSending::class, function (NotificationSending $event) use ($failing): void {
            if ($event->notifiable->is($failing)) {
                throw new \Error('falha simulada');
            }
        });

        $this->runCommand();

        $this->assertSame(1, $this->tutor->notifications()->count());
    }

    public function test_new_schedule_is_followed_and_the_history_stays(): void
    {
        $medication = $this->medication();
        $this->runCommand();
        $medication->update(['first_dose_time' => '10:00', 'dose_interval_hours' => 12]);

        $this->travelTo('2027-03-10 13:00:00');
        $this->runCommand();
        $this->travelTo('2027-03-10 19:00:00');
        $this->runCommand();

        $this->assertSame(
            ['2027-03-10 11:00:00', '2027-03-10 13:00:00'],
            MedicationDose::query()->orderBy('scheduled_at')->get()->map(fn (MedicationDose $dose): string => $dose->scheduled_at->toDateTimeString())->all(),
        );
    }

    public function test_daily_prescription_reminder_stops_only_for_the_item_followed_dose_by_dose(): void
    {
        $prescription = Prescription::create([
            'pet_id' => $this->pet->id, 'professional_id' => User::factory()->professional()->create()->id,
            'prescription_date' => '2027-03-10', 'standalone_reason' => 'remote_orientation',
        ]);
        $followed = $prescription->items()->create(['position' => 1, 'commercial_name' => 'Com lembrete']);
        $other = $prescription->items()->create(['position' => 2, 'commercial_name' => 'Sem lembrete']);
        $this->medication(['prescription_item_id' => $followed->id]);
        $this->medication(['prescription_item_id' => $other->id, 'reminders_enabled' => false]);
        foreach ([$followed, $other] as $item) {
            $this->dailyReminder($item->commercial_name, ['prescription_item_id' => $item->id]);
        }
        $this->dailyReminder('Avulso', null);

        $this->artisan('reminders:health')->assertSuccessful();

        $titles = $this->tutor->notifications()->get()->map(fn ($notification): string => $notification->data['title'])->all();
        $this->assertEqualsCanonicalizing(['Sem lembrete', 'Avulso'], $titles);
    }

    private function runCommand(): void
    {
        $this->artisan('reminders:medication-doses')->assertSuccessful();
    }

    private function assertNoNotice(): void
    {
        $this->assertSame(0, $this->tutor->notifications()->count());
    }

    /** @param  array<string, mixed>|null  $metadata */
    private function dailyReminder(string $title, ?array $metadata): void
    {
        Reminder::create([
            'user_id' => $this->tutor->id, 'pet_id' => $this->pet->id, 'type' => 'medication', 'title' => $title,
            'description' => 'Administrar.', 'due_date' => BusinessClock::today(), 'reminder_date' => BusinessClock::today(),
            'status' => 'pending', 'metadata' => $metadata,
        ]);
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
