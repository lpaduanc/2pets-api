<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Demo\ClinicDemoHistoryBuilder;
use App\Services\Demo\ClinicDemoHistoryRemover;
use Illuminate\Console\Command;

/**
 * Um ano de movimento FICTÍCIO para uma clínica de demonstração, para telas como o Business
 * Insight terem o que calcular. `--remove` desfaz tudo o que este comando criou, e só isso.
 */
class SeedClinicDemoHistory extends Command
{
    protected $signature = 'demo:clinic-history {organization : id da clínica} {--remove : apaga o histórico de demonstração}';

    protected $description = 'Cria (ou remove) um ano de histórico fictício numa clínica de demonstração';

    public function handle(ClinicDemoHistoryBuilder $builder, ClinicDemoHistoryRemover $remover): int
    {
        if (app()->isProduction()) {
            $this->error('Dado de demonstração não entra em produção.');

            return self::FAILURE;
        }

        $clinic = Organization::findOrFail((int) $this->argument('organization'));

        if ($this->option('remove')) {
            $this->info('Removido: '.json_encode($remover->remove($clinic)));

            return self::SUCCESS;
        }

        if ($remover->exists($clinic)) {
            $this->error('Esta clínica já tem o histórico de demonstração. Rode com --remove antes de criar outro.');

            return self::FAILURE;
        }

        $this->info('Criado: '.json_encode($builder->build($clinic)));

        return self::SUCCESS;
    }
}
