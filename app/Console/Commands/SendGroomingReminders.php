<?php

namespace App\Console\Commands;

use App\Services\Reminder\GroomingReminderService;
use Illuminate\Console\Command;

class SendGroomingReminders extends Command
{
    protected $signature = 'reminders:grooming';

    protected $description = 'Lembra o tutor do próximo banho no intervalo que ele costuma manter';

    public function handle(GroomingReminderService $service): int
    {
        $this->info("Lembretes de banho enviados: {$service->sendDue()}");

        return Command::SUCCESS;
    }
}
