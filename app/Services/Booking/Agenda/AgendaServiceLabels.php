<?php

namespace App\Services\Booking\Agenda;

use App\Enums\ServiceCategory;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Service;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * "Qual serviço é este horário?" — nome(s) do catálogo e, sem serviço, o rótulo do tipo de
 * atendimento. O filtro é por NOME porque cada profissional tem o próprio cadastro: "Banho" da Ana
 * e "Banho" do João são linhas diferentes e, na agenda, o mesmo serviço.
 *
 * A taxa do leva e traz fica de fora: ela acompanha o atendimento, não é o atendimento.
 */
final class AgendaServiceLabels
{
    public const TRANSPORT_KEY = 'pet_transport';

    /** @return list<string> */
    public static function for(Appointment $appointment): array
    {
        $names = $appointment->services
            ->map(fn ($line) => $line->service)
            ->push($appointment->service)
            ->filter(fn ($service): bool => $service !== null && $service->system_key === null)
            ->map(fn ($service): string => trim($service->name))
            ->unique(fn (string $name): string => mb_strtolower($name))
            ->values()
            ->all();

        return $names === [] ? [self::typeLabel($appointment->type)] : $names;
    }

    public static function typeLabel(?string $type): string
    {
        return ServiceCategory::tryFrom((string) $type)?->label() ?? ucfirst((string) $type);
    }

    /**
     * Serviços do catálogo já usados nos horários destes profissionais (`id => nome`). Parte dos
     * agendamentos, e não de `services`: procurar por nome lia o catálogo de todas as clínicas.
     *
     * @param  list<int>  $professionalIds
     * @return Collection<int, string>
     */
    public static function usedBy(array $professionalIds): Collection
    {
        $direct = Appointment::query()->whereIn('professional_id', $professionalIds)->whereNotNull('service_id')->distinct()->select('service_id')->toBase();
        $lines = AppointmentService::query()
            ->whereHas('appointment', fn (Builder $appointment) => $appointment->whereIn('professional_id', $professionalIds))
            ->distinct()->select('service_id')->toBase();

        return Service::query()->whereIn('id', $direct->union($lines))->whereNull('system_key')->pluck('name', 'id');
    }

    /**
     * @param  Builder<Appointment>  $query
     * @param  list<string>  $labels
     * @param  list<int>  $professionalIds
     */
    public static function filter(Builder $query, array $labels, array $professionalIds): void
    {
        $names = array_map(fn (string $label): string => mb_strtolower(trim($label)), $labels);
        $types = array_values(array_filter(
            ServiceCategory::values(),
            fn (string $type): bool => in_array(mb_strtolower(self::typeLabel($type)), $names, true),
        ));
        $used = self::usedBy($professionalIds);
        $named = $used->filter(fn (string $name): bool => in_array(mb_strtolower(trim($name)), $names, true))->keys();

        $query->where(fn (Builder $match) => $match
            ->whereIn('service_id', $named)
            ->orWhereHas('services', fn ($line) => $line->whereIn('service_id', $named))
            ->when($types, fn (Builder $q) => $q->orWhere(
                fn (Builder $untitled) => self::withoutService($untitled->whereIn('type', $types), $used->keys())
            )));
    }

    /**
     * @param  Builder<Appointment>  $query
     * @param  Collection<int, int>  $catalogIds  chaves de `usedBy()`
     * @return Builder<Appointment>
     */
    public static function withoutService(Builder $query, Collection $catalogIds): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->whereNull('service_id')->orWhereNotIn('service_id', $catalogIds))
            ->whereDoesntHave('services', fn ($line) => $line->whereIn('service_id', $catalogIds));
    }
}
