<?php

namespace App\Services\Booking\Agenda;

use App\Enums\OrganizationRole;
use App\Models\Appointment;
use App\Models\OrganizationMember;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Quem aparece na agenda e quem pode mexer nela. Fonte única da agenda da equipe.
 *
 * Gerir o horário de um colega exige as DUAS permissões (`agenda.view.any` + `agenda.manage`) na
 * mesma organização: o veterinário tem `agenda.manage`, mas só da própria agenda.
 */
final class AgendaTeam
{
    /** @return Collection<int, array{id: int, name: string, role_label: ?string}> */
    public function professionals(User $user): Collection
    {
        $organizationId = $user->activeOrganizationId();

        if ($organizationId === null) {
            return collect([['id' => $user->id, 'name' => $user->name, 'role_label' => null]]);
        }

        return $this->bookableMembers($organizationId)
            ->map(fn (OrganizationMember $member): array => [
                'id' => $member->user_id,
                'name' => $member->user->name,
                'role_label' => $member->role->label(),
            ])->values();
    }

    public function managesTeam(User $user): bool
    {
        return $user->activeOrganizationId() !== null
            && $user->hasEffectivePermission('agenda.view.any')
            && $user->hasEffectivePermission('agenda.manage');
    }

    public function canScheduleFor(User $user, int $professionalId): bool
    {
        if ($user->id === $professionalId) {
            return true;
        }

        return $this->managesTeam($user)
            && $this->bookableMembers($user->activeOrganizationId())->contains('user_id', $professionalId);
    }

    public function canManage(User $user, Appointment $appointment): bool
    {
        if ($user->id === $appointment->professional_id) {
            return true;
        }

        // Vínculo ativo, e não papel agendável: o agendamento continua gerível se o cargo mudar.
        return $this->managesTeam($user) && OrganizationMember::query()
            ->where('organization_id', $user->activeOrganizationId())
            ->where('user_id', $appointment->professional_id)
            ->where('is_active', true)
            ->exists();
    }

    /** 404 (e não 403) para não revelar que o agendamento de outra clínica existe. */
    public function findManageable(User $user, int|string $appointmentId): Appointment
    {
        $appointment = Appointment::findOrFail($appointmentId);
        abort_unless($this->canManage($user, $appointment), 404);

        return $appointment;
    }

    /**
     * Profissionais cuja lista a pessoa pode abrir: a lista traz histórico inteiro com contato dos
     * clientes, então sem `agenda.view.any` ela fica restrita à própria agenda.
     *
     * @return list<int>
     */
    public function listableIds(User $user): array
    {
        if (! $user->hasEffectivePermission('agenda.view.any')) {
            return [$user->id];
        }

        return $this->professionals($user)->pluck('id')->push($user->id)->unique()->values()->all();
    }

    /** @return Collection<int, OrganizationMember> */
    private function bookableMembers(int $organizationId): Collection
    {
        return OrganizationMember::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('role', OrganizationRole::bookableRoles())
            ->with('user:id,name')
            ->get()
            ->filter(fn (OrganizationMember $member): bool => $member->user !== null);
    }
}
