<?php

namespace App\Services\Booking\Agenda;

use App\Http\Resources\AgendaAppointmentResource;
use App\Models\Appointment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Lista paginada da agenda: período, profissionais, serviços, situação e "só recorrentes". */
final class AgendaListQuery
{
    private const DEFAULT_PER_PAGE = 20;

    public function __construct(private readonly AgendaTeam $team) {}

    /** @param  array<string, mixed>  $filters  validados por `AgendaListRequest` */
    public function paginate(User $user, array $filters): LengthAwarePaginator
    {
        $order = $filters['order'] ?? 'asc';
        $professionalIds = $this->professionalIds($user, $filters['professional_ids'] ?? []);

        return Appointment::query()
            ->with([...AgendaAppointmentResource::RELATIONS, 'invoice:id,appointment_id'])
            ->whereIn('professional_id', $professionalIds)
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->where('appointment_date', '>=', CarbonImmutable::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->where('appointment_date', '<', CarbonImmutable::parse($to)->startOfDay()->addDay()))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['recurring'] ?? false, fn ($query) => $query->whereNotNull('series_id'))
            ->when($filters['services'] ?? [], fn ($query, array $labels) => AgendaServiceLabels::filter($query, $labels, $professionalIds))
            ->orderBy('appointment_date', $order)
            ->orderBy('appointment_time', $order)
            // Desempate: sem ele, horários iguais podem repetir ou sumir entre as páginas.
            ->orderBy('id', $order)
            ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE));
    }

    /**
     * @param  list<int|string>  $requested
     * @return list<int>
     */
    private function professionalIds(User $user, array $requested): array
    {
        $allowed = $this->team->listableIds($user);

        return $requested === [] ? $allowed : array_values(array_intersect($allowed, array_map('intval', $requested)));
    }
}
