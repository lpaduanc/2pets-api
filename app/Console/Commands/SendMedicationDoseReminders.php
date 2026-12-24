<?php

namespace App\Console\Commands;

use App\Services\Reminder\MedicationDoseReminderService;
use Illuminate\Console\Command;

class SendMedicationDoseReminders extends Command
{
    protected $signature = 'reminders:medication-doses';

    protected $description = 'Avisa o tutor na hora de cada dose de remédio com lembrete ligado';

    public function handle(MedicationDoseReminderService $service): int
    {
        $this->info("Avisos de dose enviados: {$service->sendDue()}");

        return Command::SUCCESS;
    }
}
