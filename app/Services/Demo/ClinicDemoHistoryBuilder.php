<?php

namespace App\Services\Demo;

use App\Enums\AppointmentStatus;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Service;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Monta o ano de histórico: agenda dia a dia e, para cada atendimento concluído, a venda paga pelo
 * fluxo real do PDV (`ClinicDemoCounter`). Semente fixa: rodar de novo dá o mesmo resultado.
 */
final class ClinicDemoHistoryBuilder
{
    private const SEED = 47;

    private const FUTURE_DAYS = 8;

    private const MISSED_PERCENT = 8;

    public function __construct(
        private readonly ClinicDemoClients $clients,
        private readonly ClinicDemoCounter $counter,
    ) {}

    /**
     * @param  float  $scale  fração do volume (os testes usam um movimento bem menor)
     * @return array{clients: int, appointments: int, sales: int}
     */
    public function build(Organization $clinic, float $scale = 1.0): array
    {
        mt_srand(self::SEED);

        try {
            return activity()->withoutLogs(fn (): array => DB::transaction(fn (): array => $this->run($clinic, $scale)));
        } finally {
            Carbon::setTestNow();
            mt_srand();
        }
    }

    /** @return array{clients: int, appointments: int, sales: int} */
    private function run(Organization $clinic, float $scale): array
    {
        $firstMonth = BusinessClock::today()->startOfMonth()->subMonths(count(ClinicDemoHistory::MONTHLY_APPOINTMENTS) - 1);
        $team = OrganizationMember::query()->where('organization_id', $clinic->id)->where('is_active', true)->orderBy('id')->get();
        $services = Service::query()->where('organization_id', $clinic->id)->active()
            ->whereIn('name', array_keys(ClinicDemoHistory::SERVICE_WEIGHTS))->get()->keyBy('name');
        abort_if($team->isEmpty() || $services->isEmpty(), 422, 'A clínica precisa de equipe e dos serviços de demonstração.');

        $clients = $this->clients->create($clinic, $firstMonth);
        $this->counter->start($clinic, $team, $firstMonth);
        $slots = $this->slots($firstMonth, $scale);
        $sales = 0;

        foreach ($slots as $start) {
            $appointment = $this->appointment($clinic, $team, $services, $clients, $firstMonth, $start);

            if ($appointment['status'] === AppointmentStatus::COMPLETED->value) {
                $this->counter->sell($appointment);
                $sales++;
            }
        }

        $this->counter->finish();

        return ['clients' => count($clients), 'appointments' => count($slots), 'sales' => $sales];
    }

    /**
     * Inícios em hora de parede, em ordem. O volume do mês é repartido por todos os dias dele, e
     * só depois o futuro é cortado — assim o mês em curso não concentra o mês inteiro.
     *
     * @return list<CarbonImmutable>
     */
    private function slots(CarbonImmutable $firstMonth, float $scale): array
    {
        $limit = BusinessClock::today()->addDays(self::FUTURE_DAYS);
        $volumes = ClinicDemoHistory::MONTHLY_APPOINTMENTS;
        $volumes[] = end($volumes);
        $slots = [];

        foreach ($volumes as $index => $volume) {
            $month = $firstMonth->addMonths($index);
            $openDays = array_values(array_filter(range(0, $month->daysInMonth - 1), fn (int $day): bool => ! $month->addDays($day)->isSunday()));

            for ($i = 0; $i < $volume * $scale; $i++) {
                $slots[] = $month->addDays($openDays[mt_rand(0, count($openDays) - 1)])->setTime($this->pick(ClinicDemoHistory::HOUR_WEIGHTS), mt_rand(0, 5) * 10);
            }
        }

        $slots = array_filter($slots, fn (CarbonImmutable $slot): bool => $slot->lessThan($limit));
        sort($slots);

        return $slots;
    }

    /**
     * @param  Collection<int, OrganizationMember>  $team
     * @param  Collection<string, Service>  $services
     * @param  list<array{id: int, pet_id: int, from: int, until: int}>  $clients
     * @return array<string, mixed>
     */
    private function appointment(Organization $clinic, Collection $team, Collection $services, array $clients, CarbonImmutable $firstMonth, CarbonImmutable $start): array
    {
        $monthIndex = ($start->year - $firstMonth->year) * 12 + $start->month - $firstMonth->month;
        $active = array_values(array_filter($clients, fn (array $client): bool => $client['from'] <= $monthIndex && $client['until'] >= $monthIndex));
        $client = $active[mt_rand(0, count($active) - 1)];
        $service = $services->get($this->pick($this->serviceWeights($services, $start)));
        $member = $team[mt_rand(0, $team->count() - 1)];
        $createdAt = BusinessClock::instantOf($start->subDays(mt_rand(1, 9)))->min(CarbonImmutable::now());
        $status = $this->status($start->addMinutes((int) $service->duration));

        $row = [
            'professional_id' => $member->user_id, 'organization_id' => $clinic->id,
            'client_id' => $client['id'], 'pet_id' => $client['pet_id'], 'service_id' => $service->id,
            'appointment_date' => $start->toDateString(), 'appointment_time' => $start->format('H:i:s'),
            'duration' => $service->duration, 'type' => $service->category, 'status' => $status, 'price' => $service->price,
            'notes' => ClinicDemoHistory::NOTE, 'booking_source' => 'professional', 'requires_confirmation' => false,
            'completed_at' => $status === AppointmentStatus::COMPLETED->value ? BusinessClock::instantOf($start->addMinutes((int) $service->duration)) : null,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ];

        return $row + ['id' => DB::table('appointments')->insertGetId($row), 'member_id' => $member->id, 'start' => $start];
    }

    private function status(CarbonImmutable $end): string
    {
        if ($end->greaterThan(BusinessClock::wallNow())) {
            return AppointmentStatus::CONFIRMED->value;
        }

        if (mt_rand(1, 100) <= self::MISSED_PERCENT) {
            return mt_rand(0, 2) === 0 ? AppointmentStatus::NO_SHOW->value : AppointmentStatus::CANCELLED->value;
        }

        return AppointmentStatus::COMPLETED->value;
    }

    /**
     * @param  Collection<string, Service>  $services
     * @return array<string, int>
     */
    private function serviceWeights(Collection $services, CarbonImmutable $start): array
    {
        $isRecent = $start->greaterThan(BusinessClock::today()->subDays(30));
        $weights = [];

        foreach (ClinicDemoHistory::SERVICE_WEIGHTS as $name => [$weight, $growth]) {
            if ($services->has($name)) {
                $weights[$name] = (int) round($weight * 10 * ($isRecent ? $growth : 1));
            }
        }

        return $weights;
    }

    /** @param  array<array-key, int>  $weights */
    private function pick(array $weights): int|string
    {
        $draw = mt_rand(1, array_sum($weights));

        foreach ($weights as $key => $weight) {
            $draw -= $weight;

            if ($draw <= 0) {
                return $key;
            }
        }

        return array_key_last($weights);
    }
}
