<?php

namespace App\Http\Requests\Concerns;

use App\Models\User;
use App\Services\Booking\Agenda\AgendaTeam;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

/**
 * Agendar para um colega (`professional_id`): o "+" da coluna dele na agenda. Sem o campo, o
 * horário é de quem está logado, como sempre foi. Comum a paciente existente e paciente novo.
 */
trait SchedulesForTeam
{
    public function targetProfessional(): User
    {
        $id = $this->targetProfessionalId();

        return $id === $this->user()->id ? $this->user() : User::findOrFail($id);
    }

    private function targetProfessionalId(): int
    {
        return (int) ($this->input('professional_id') ?: $this->user()->id);
    }

    /** @return array<string, list<mixed>> */
    private function professionalRules(): array
    {
        return [
            'professional_id' => ['nullable', 'integer', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! app(AgendaTeam::class)->canScheduleFor($this->user(), (int) $value)) {
                    $fail('Você não pode agendar para este profissional.');
                }
            }],
        ];
    }

    /**
     * Contrato 09-faturamento §13.2/§13.7: um agendamento pode ter vários serviços (consulta +
     * vacina + banho).
     *
     * @return array<string, list<mixed>>
     */
    private function servicesRules(): array
    {
        return [
            'services' => ['nullable', 'array', 'min:1'],
            'services.*.service_id' => ['required_with:services', 'integer', $this->offeredServiceRule()],
            'services.*.quantity' => ['nullable', 'numeric', 'min:0.01'],
            'services.*.unit_price' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /** Serviço de quem vai atender ou do catálogo da clínica de quem agenda. */
    private function offeredServiceRule(): \Illuminate\Validation\Rules\Exists
    {
        $professionalId = $this->targetProfessionalId();
        $organizationId = $this->user()->activeOrganizationId();

        return Rule::exists('services', 'id')->where(fn (Builder $query) => $query
            ->where('professional_id', $professionalId)
            ->when($organizationId, fn (Builder $q) => $q->orWhere('organization_id', $organizationId)));
    }
}
