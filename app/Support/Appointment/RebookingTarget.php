<?php

namespace App\Support\Appointment;

use App\Models\Appointment;

/**
 * Destino de "Agendar de novo": a mesma página de agendamento do tutor, já com
 * estabelecimento, serviço, pet e (quando há equipe) quem atendeu.
 *
 * Em agendamento de clínica, `appointments.professional_id` é o MEMBRO da equipe; a página de
 * agendamento é a do ESTABELECIMENTO (a conta do dono). Mandar o tutor para o perfil do membro
 * o tiraria da agenda da clínica.
 */
final readonly class RebookingTarget
{
    private const SERVICE_KEY_SEPARATOR = '::';

    private function __construct(
        public int $professionalId,
        public ?string $serviceKey,
        public ?int $petId,
        public ?int $attendantId,
    ) {}

    /** `null` quando não há mais conta para onde agendar (estabelecimento sem dono). */
    public static function for(Appointment $appointment): ?self
    {
        $isAtOrganization = $appointment->organization_id !== null;
        $professionalId = $isAtOrganization
            ? $appointment->organization?->owner?->user_id
            : $appointment->professional_id;

        if ($professionalId === null) {
            return null;
        }

        return new self(
            professionalId: (int) $professionalId,
            serviceKey: self::serviceKey($appointment, $isAtOrganization),
            petId: $appointment->pet_id,
            attendantId: $isAtOrganization ? $appointment->professional_id : null,
        );
    }

    /**
     * Mesmas chaves de `bookingServiceKey()` no app do tutor (`utils/bookingService.js`):
     * serviço de equipe não tem id próprio, é identificado por nome + categoria.
     */
    private static function serviceKey(Appointment $appointment, bool $isAtOrganization): ?string
    {
        $service = $appointment->service;

        if ($service === null) {
            return null;
        }

        return $isAtOrganization
            ? $service->name.self::SERVICE_KEY_SEPARATOR.$service->category
            : "service-{$service->id}";
    }

    /** @return array{professional_id: int, service_key: ?string, pet_id: ?int, attendant_id: ?int} */
    public function toArray(): array
    {
        return [
            'professional_id' => $this->professionalId,
            'service_key' => $this->serviceKey,
            'pet_id' => $this->petId,
            'attendant_id' => $this->attendantId,
        ];
    }
}
