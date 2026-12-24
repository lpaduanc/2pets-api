<?php

namespace Tests\Feature;

use App\Enums\NotificationChannel;
use App\Enums\NotificationType;
use App\Models\NotificationPreference;
use App\Models\Pet;
use App\Models\PetDeworming;
use App\Models\Reminder;
use App\Models\ReminderPreference;
use App\Models\User;
use App\Models\Vaccination;
use App\Notifications\DewormingReminderNotification;
use App\Notifications\InAppNotification;
use App\Notifications\Support\FrontendRoute;
use App\Notifications\VaccineOverdueNotification;
use App\Notifications\VaccineReminderNotification;
use App\Support\BusinessClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** `reminders:health` — vacina, vermífugo e lembretes pendentes/adiados. */
class HealthReminderCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $tutor;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tutor = User::factory()->tutor()->create();
        $this->pet = Pet::factory()->create(['user_id' => $this->tutor->id, 'name' => 'Bella']);
    }

    public function test_vaccine_due_in_seven_days_sends_one_email_and_one_in_app_notice(): void
    {
        $this->vaccination(7);

        $this->runCommand();

        $data = $this->tutor->notifications()->sole()->data;
        $this->assertSame(NotificationType::VACCINATION_DUE->value, $data['type']);
        $this->assertSame(FrontendRoute::TUTOR_HEALTH, $data['action_url']);
        $this->assertSame(['Vacina de Bella vence em 7 dias - 2pets'], $this->sentSubjects());
    }

    public function test_running_twice_does_not_repeat_any_notice(): void
    {
        $this->vaccination(7);
        $this->vaccination(0, ['vaccine_name' => 'Raiva']);
        $this->deworming(7);

        $this->runCommand();
        $this->runCommand();

        $this->assertSame(3, $this->tutor->notifications()->count());
        $this->assertCount(3, $this->sentSubjects());
        $this->assertSame(3, Reminder::where('status', 'sent')->count());
    }

    public function test_missed_day_is_recovered_with_the_real_number_of_days(): void
    {
        $this->vaccination(1);

        $this->runCommand();

        $this->assertSame(['Vacina de Bella vence em 1 dia - 2pets'], $this->sentSubjects());
    }

    public function test_days_before_preference_defines_the_window(): void
    {
        $this->preference('vaccination', 3);
        $this->preference('deworming', 90);
        $this->vaccination(4);
        $this->deworming(90);

        $this->runCommand();
        $this->assertSame(['deworming'], Reminder::pluck('type')->all());

        $this->travel(1)->days();
        $this->runCommand();
        $this->assertEqualsCanonicalizing(['deworming', 'vaccination'], Reminder::pluck('type')->all());
    }

    public function test_default_window_is_seven_days_and_does_not_create_preferences(): void
    {
        $this->vaccination(8);
        $this->deworming(8);

        $this->runCommand();

        $this->assertSame(0, Reminder::count());
        $this->assertSame(0, ReminderPreference::count());
    }

    public function test_due_day_is_a_second_and_last_notice(): void
    {
        $this->vaccination(2);

        $this->runCommand();
        $this->travel(2)->days();
        $this->runCommand();
        $this->runCommand();
        $this->travel(1)->days();
        $this->runCommand();

        $subjects = $this->sentSubjects();
        $this->assertCount(2, $subjects);
        $this->assertStringStartsWith('URGENTE', $subjects[1]);
        $this->assertSame(2, $this->tutor->notifications()->count());
    }

    public function test_due_day_without_previous_notice_sends_only_the_due_day_one(): void
    {
        $this->vaccination(0);

        $this->runCommand();

        $this->assertCount(1, $this->sentSubjects());
        $this->assertStringStartsWith('URGENTE', $this->sentSubjects()[0]);
    }

    public function test_business_day_is_used_when_utc_is_already_tomorrow(): void
    {
        // 22h de 10/03 em São Paulo = 01h de 11/03 em UTC.
        $this->travelTo('2027-03-11 01:00:00');
        $this->vaccination(0);

        $this->runCommand();

        $this->assertSame('2027-03-10', Reminder::sole()->due_date->toDateString());
    }

    public function test_only_the_latest_dose_counts(): void
    {
        $this->vaccination(7, ['application_date' => BusinessClock::today()->subYear()]);
        $this->vaccination(365);
        $this->deworming(7, ['applied_date' => BusinessClock::today()->subMonths(3)]);
        $this->deworming(90);

        $this->runCommand();

        $this->assertSame(0, Reminder::count());
    }

    public function test_duplicated_record_of_the_same_dose_does_not_repeat_the_notice(): void
    {
        $this->vaccination(7);
        $this->deworming(7);
        $this->runCommand();

        $this->vaccination(7);
        $this->vaccination(7, ['vaccine_name' => ' v10 ']);
        $this->deworming(7);
        $this->runCommand();

        $this->assertSame(2, Reminder::count());
    }

    public function test_changed_next_dose_date_is_a_new_notice(): void
    {
        $vaccination = $this->vaccination(5);
        $this->runCommand();

        $vaccination->update(['next_dose_date' => BusinessClock::today()->addDays(6)]);
        $this->runCommand();

        $this->assertSame(2, Reminder::count());
    }

    public function test_deleted_dose_or_pet_is_ignored(): void
    {
        $this->vaccination(7)->delete();
        $deletedPet = Pet::factory()->create(['user_id' => $this->tutor->id]);
        $this->vaccination(7, ['pet_id' => $deletedPet->id]);
        $this->deworming(7, ['pet_id' => $deletedPet->id]);
        $this->reminder(['pet_id' => $deletedPet->id]);
        $deletedPet->delete();

        $this->runCommand();

        $this->assertSame(0, $this->tutor->notifications()->count());
    }

    public function test_deleted_tutor_does_not_stop_the_others(): void
    {
        $gone = User::factory()->tutor()->create();
        $orphan = Pet::factory()->create(['user_id' => $gone->id]);
        $this->vaccination(7, ['pet_id' => $orphan->id]);
        $this->reminder(['pet_id' => $orphan->id, 'user_id' => $gone->id]);
        $gone->delete();
        $this->vaccination(7);

        $this->runCommand();

        $this->assertSame(1, $this->tutor->notifications()->count());
    }

    public function test_deactivated_account_receives_nothing_and_keeps_the_notice_for_later(): void
    {
        $this->vaccination(7);
        $this->reminder();
        $this->tutor->forceFill(['deactivated_at' => now()])->save();
        $this->runCommand();

        $this->assertSame(0, $this->tutor->notifications()->count());
        $this->assertSame([], $this->sentSubjects());

        $this->tutor->forceFill(['deactivated_at' => null])->save();
        $this->runCommand();
        $this->assertSame(2, $this->tutor->notifications()->count());
    }

    public function test_email_opt_out_keeps_only_the_in_app_notice(): void
    {
        foreach ([NotificationType::VACCINATION_DUE, NotificationType::DEWORMING_REMINDER] as $type) {
            NotificationPreference::create([
                'user_id' => $this->tutor->id,
                'notification_type' => $type->value,
                'channel' => NotificationChannel::EMAIL->value,
                'enabled' => false,
            ]);
        }
        $this->vaccination(7);
        $this->deworming(7);

        $this->runCommand();

        $this->assertSame([], $this->sentSubjects());
        $this->assertSame(2, $this->tutor->notifications()->count());
    }

    public function test_each_notice_uses_its_own_email(): void
    {
        Notification::fake();
        $this->vaccination(7);
        $this->vaccination(0, ['vaccine_name' => 'Raiva']);
        $this->deworming(7);

        $this->runCommand();

        Notification::assertSentToTimes($this->tutor, VaccineReminderNotification::class, 1);
        Notification::assertSentToTimes($this->tutor, VaccineOverdueNotification::class, 1);
        Notification::assertSentToTimes($this->tutor, DewormingReminderNotification::class, 1);
        Notification::assertSentToTimes($this->tutor, InAppNotification::class, 3);
    }

    public function test_failure_in_one_record_does_not_stop_the_others_or_the_next_steps(): void
    {
        $failing = User::factory()->tutor()->create();
        $failingPet = Pet::factory()->create(['user_id' => $failing->id]);
        $this->vaccination(7, ['pet_id' => $failingPet->id]);
        $this->vaccination(7);
        $this->deworming(7);
        $this->reminder(['user_id' => $failing->id, 'pet_id' => $failingPet->id]);
        $this->reminder();

        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Notifications\Events\NotificationSending::class,
            function ($event) use ($failing): void {
                if ($event->notifiable->is($failing)) {
                    throw new \Error('falha simulada');
                }
            },
        );

        $this->artisan('reminders:health');

        $this->assertSame(3, $this->tutor->notifications()->count());
        $this->assertSame(0, $failing->notifications()->count());
    }

    public function test_pending_backlog_is_not_sent_and_same_item_doses_become_one_notice(): void
    {
        $yesterday = BusinessClock::today()->subDay();
        $this->reminder(['due_date' => $yesterday, 'reminder_date' => $yesterday]);
        foreach (range(1, 3) as $dose) {
            $this->reminder(['metadata' => ['prescription_item_id' => 10]]);
        }
        $this->reminder(['metadata' => ['prescription_item_id' => 11]]);
        $tomorrow = BusinessClock::today()->addDay();
        $this->reminder(['due_date' => $tomorrow, 'reminder_date' => $tomorrow, 'metadata' => ['prescription_item_id' => 10]]);

        $this->runCommand();
        $this->runCommand();

        $this->assertSame(2, $this->tutor->notifications()->count());
        $this->assertSame(4, Reminder::where('status', 'sent')->count());
        $this->assertSame(2, Reminder::where('status', 'pending')->count());
        $this->assertSame(NotificationType::MEDICATION_REMINDER->value, $this->tutor->notifications()->first()->data['type']);
    }

    public function test_expired_snooze_is_sent_once_in_the_same_run_even_after_the_due_date(): void
    {
        $past = BusinessClock::today()->subDays(3);
        $this->reminder(['status' => 'snoozed', 'snoozed_until' => now()->subHour(), 'due_date' => $past, 'reminder_date' => $past]);
        $this->reminder(['status' => 'snoozed', 'snoozed_until' => now()->addHour()]);

        $this->runCommand();
        $this->runCommand();

        $this->assertSame(1, $this->tutor->notifications()->count());
        $this->assertSame(1, Reminder::where('status', 'snoozed')->count());
    }

    public function test_every_reminder_type_including_unknown_can_be_sent(): void
    {
        foreach (['vaccination', 'medication', 'checkup', 'deworming', 'grooming', 'desconhecido'] as $type) {
            $this->reminder(['type' => $type]);
        }

        $this->runCommand();

        $this->assertSame(6, $this->tutor->notifications()->count());
        $this->assertSame(0, Reminder::where('status', 'pending')->count());
    }

    private function runCommand(): void
    {
        $this->artisan('reminders:health')->assertSuccessful();
    }

    /** @return list<string> */
    private function sentSubjects(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn ($message): string => $message->getOriginalMessage()->getSubject())
            ->values()
            ->all();
    }

    private function preference(string $type, int $daysBefore): void
    {
        ReminderPreference::create(['user_id' => $this->tutor->id, 'type' => $type, 'days_before' => $daysBefore]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function vaccination(int $daysUntilDue, array $attributes = []): Vaccination
    {
        return Vaccination::create([
            'pet_id' => $this->pet->id,
            'professional_id' => $this->tutor->id,
            'vaccine_name' => 'V10',
            'application_date' => BusinessClock::today()->subDays(20),
            'next_dose_date' => BusinessClock::today()->addDays($daysUntilDue),
            'dose_number' => 1,
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function deworming(int $daysUntilDue, array $attributes = []): PetDeworming
    {
        return PetDeworming::create([
            'pet_id' => $this->pet->id,
            'product_name' => 'Drontal',
            'applied_date' => BusinessClock::today()->subDays(20),
            'next_date' => BusinessClock::today()->addDays($daysUntilDue),
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function reminder(array $attributes = []): Reminder
    {
        return Reminder::create([
            'user_id' => $this->tutor->id,
            'pet_id' => $this->pet->id,
            'type' => 'medication',
            'title' => 'Medicação: Amoxicilina',
            'description' => 'Administrar Amoxicilina.',
            'due_date' => BusinessClock::today(),
            'reminder_date' => BusinessClock::today(),
            'status' => 'pending',
            ...$attributes,
        ]);
    }
}
