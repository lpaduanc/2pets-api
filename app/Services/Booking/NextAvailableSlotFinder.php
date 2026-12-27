<?php

namespace App\Services\Booking;

use App\DataTransferObjects\Booking\AvailabilityContext;
use App\DataTransferObjects\TimeSlot;
use App\Enums\ServiceCategory;
use App\Models\Availability;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use App\Services\Organization\OrganizationTeamService;
use App\Support\BusinessClock;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * "Próximo horário livre" da página pública. Usa o mesmo cálculo do agendamento
 * (`AvailabilityService`), para nunca anunciar um horário que a tela seguinte recusaria.
 *
 * Serviços têm durações diferentes: vale o mais curto que cada pessoa oferece.
 */
final class NextAvailableSlotFinder
{
    private const SEARCH_DAYS = 14;

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly OrganizationTeamService $teamService,
    ) {}

    /** Exige `professional.services` carregado. */
    public function for(User $professional): ?Carbon
    {
        $organization = $this->teamOf($professional);
        $context = new AvailabilityContext($organization?->id);
        $members = $organization === null ? collect([$professional]) : $this->teamService->bookableMembers($organization);
        $serviceByMember = $this->shortestServices($members, $organization);
        $weekdays = $this->weekdaysByMember($serviceByMember->keys(), $context);

        for ($offset = 0; $offset < self::SEARCH_DAYS; $offset++) {
            $date = Carbon::parse(BusinessClock::todayString())->addDays($offset);
            $slot = $this->firstSlotOn($date, $serviceByMember, $weekdays, $context);

            if ($slot !== null) {
                return $slot;
            }
        }

        return null;
    }

    /** Mesma regra do `has_team` que o app usa para escolher o modo de agendamento. */
    private function teamOf(User $professional): ?Organization
    {
        $organization = $this->teamService->resolveOwnedOrganization($professional);
        $hasTeam = $organization?->members()->where('is_active', true)->count() > 1;

        return $hasTeam ? $organization : null;
    }

    /**
     * Quem só hospeda ou interna fica de fora: esses serviços são solicitados, sem horário.
     *
     * @param  Collection<int, User>  $members
     * @return Collection<int, int> id do profissional => id do serviço
     */
    private function shortestServices(Collection $members, ?Organization $organization): Collection
    {
        return $members
            ->mapWithKeys(fn (User $member): array => [$member->id => $this->shortestService($member, $organization)])
            ->filter();
    }

    private function shortestService(User $member, ?Organization $organization): ?int
    {
        return $member->professional?->services
            ->filter(fn (Service $service): bool => $service->active
                && ($organization === null || $service->organization_id === $organization->id)
                && ServiceCategory::tryFrom((string) $service->category)?->isSelfBookableByTutor() === true)
            ->sortBy('duration')
            ->first()?->id;
    }

    /**
     * Poupa consultar a agenda de quem não atende naquele dia da semana.
     *
     * @param  Collection<int, int>  $memberIds
     * @return Collection<int, Collection<int, int>>
     */
    private function weekdaysByMember(Collection $memberIds, AvailabilityContext $context): Collection
    {
        return Availability::query()
            ->whereIn('professional_id', $memberIds)
            ->where('is_active', true)
            ->when($context->organizationId !== null, fn ($query) => $query->where('organization_id', $context->organizationId))
            ->get(['professional_id', 'day_of_week'])
            ->groupBy('professional_id')
            ->map(fn (Collection $windows): Collection => $windows->pluck('day_of_week'));
    }

    private function firstSlotOn(Carbon $date, Collection $serviceByMember, Collection $weekdays, AvailabilityContext $context): ?Carbon
    {
        return $serviceByMember
            ->filter(fn (int $serviceId, int $memberId): bool => $weekdays->get($memberId)?->contains($date->dayOfWeek) ?? false)
            ->map(fn (int $serviceId, int $memberId): ?TimeSlot => $this->availability
                ->getAvailableSlots($memberId, $date, $serviceId, $context)
                ->first())
            ->filter()
            ->map(fn (TimeSlot $slot): Carbon => $slot->startTime)
            ->sort()
            ->first();
    }
}
