<?php

namespace App\Http\Resources;

use App\Models\Pet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Linha da lista de clientes e opção dos seletores de cliente/pet. Antes ia o cadastro cru: a ficha
 * de saúde de cada pet e os consentimentos do tutor, que nenhuma dessas telas usa (360 KB por 140
 * clientes). O cadastro completo continua em `GET professional/clients/{id}`.
 */
class ClientListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'cpf' => $this->cpf,
            'avatar_url' => $this->avatar_url,
            'is_active' => ! $this->resource->isDeactivated(),
            'appointments_count' => (int) $this->appointments_as_client_count,
            'pets' => $this->pets->map(fn (Pet $pet): array => $pet->only(['id', 'name', 'species', 'breed', 'image_url'])),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
