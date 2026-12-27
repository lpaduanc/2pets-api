<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * Agendamento nas leituras da agenda (dia, semana, lista e fila). Do cliente e do pet vai só a
 * identificação: a ficha completa repetida em cada horário era mais da metade da resposta da semana.
 * Quem precisa da ficha abre o paciente.
 */
final class AgendaAppointmentResource extends AppointmentResource
{
    /** Relações que esta resposta usa. Sem `client.*`: a ficha do cliente não é montada aqui. */
    public const RELATIONS = [
        'client:id,name', 'pet:id,name,species', 'service', 'services.service', 'appointmentType', 'series', 'transport',
    ];

    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'client' => $this->client === null ? null : ['id' => $this->client->id, 'name' => $this->client->name],
            'pet' => $this->pet === null ? null : ['id' => $this->pet->id, 'name' => $this->pet->name, 'species' => $this->pet->species],
        ]);
    }
}
