<?php

namespace App\Services\Booking\Agenda;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Opções dos filtros da agenda e o catálogo da equipe para agendar por um colega. */
final class AgendaFilterOptions
{
    public function __construct(private readonly AgendaTeam $team) {}

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $professionals = $this->team->professionals($user);
        $catalog = $this->catalog($user, $professionals->pluck('id')->push($user->id)->unique());

        return [
            'professionals' => $professionals,
            'services' => $this->serviceLabels($catalog, $this->team->listableIds($user)),
            'catalog' => $catalog,
            'manages_team' => $this->team->managesTeam($user),
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function catalog(User $user, Collection $professionalIds): Collection
    {
        $organizationId = $user->activeOrganizationId();

        return Service::query()
            ->where('active', true)
            ->whereNull('system_key')
            ->where(fn (Builder $query) => $query
                ->whereIn('professional_id', $professionalIds)
                ->when($organizationId, fn (Builder $q) => $q->orWhere('organization_id', $organizationId)))
            ->orderBy('name')
            ->get(['id', 'professional_id', 'name', 'category', 'duration', 'price'])
            ->map(fn (Service $service): array => [
                'id' => $service->id,
                'professional_id' => $service->professional_id,
                'name' => $service->name,
                'category' => $service->category,
                'duration' => $service->duration,
                'price' => (float) $service->price,
            ]);
    }

    /**
     * Nomes sem repetição, mais o tipo dos agendamentos sem serviço do catálogo — sem ele, esses
     * horários não teriam filtro que os mostrasse.
     *
     * @param  list<int>  $professionalIds
     * @return Collection<int, array{name: string, category: ?string}>
     */
    private function serviceLabels(Collection $catalog, array $professionalIds): Collection
    {
        $appointments = Appointment::query()->whereIn('professional_id', $professionalIds);
        $untitled = AgendaServiceLabels::withoutService($appointments, AgendaServiceLabels::usedBy($professionalIds)->keys())
            ->distinct()
            ->pluck('type')
            ->map(fn (?string $type): array => ['name' => AgendaServiceLabels::typeLabel($type), 'category' => $type]);

        return $catalog
            ->map(fn (array $service): array => ['name' => trim($service['name']), 'category' => $service['category']])
            ->concat($untitled)
            ->unique(fn (array $service): string => mb_strtolower($service['name']))
            ->sortBy(fn (array $service): string => mb_strtolower($service['name']))
            ->values();
    }
}
