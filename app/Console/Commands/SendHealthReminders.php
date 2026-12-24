<?php

namespace App\Console\Commands;

use App\Services\Reminder\HealthDueReminderService;
use App\Services\Reminder\HealthReminderService;
use Closure;
use Illuminate\Console\Command;
use Throwable;

class SendHealthReminders extends Command
{
    protected $signature = 'reminders:health';

    protected $description = 'Envia os lembretes de saúde (vacina, vermífugo, medicação e adiados)';

    public function handle(HealthDueReminderService $dueReminders, HealthReminderService $reminders): int
    {
        $results = [
            $this->runStep('Vacinas', fn (): int => $dueReminders->sendVaccinations()),
            $this->runStep('Vermífugos', fn (): int => $dueReminders->sendDewormings()),
            $this->runStep('Pendentes e adiados', fn (): int => $reminders->sendDue()),
        ];

        return in_array(false, $results, true) ? Command::FAILURE : Command::SUCCESS;
    }

    /** Uma etapa que quebra não pode impedir as seguintes; o código de saída denuncia a falha. */
    private function runStep(string $label, Closure $step): bool
    {
        try {
            $this->info("{$label}: {$step()} aviso(s) enviado(s)");

            return true;
        } catch (Throwable $exception) {
            report($exception);
            $this->error("{$label}: {$exception->getMessage()}");

            return false;
        }
    }
}
