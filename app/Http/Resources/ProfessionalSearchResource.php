<?php

namespace App\Http\Resources;

use App\Support\BusinessClock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProfessionalSearchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $professional = $this->professional;
        $minPrice = $professional?->services?->where('active', true)->whereNull('system_key')->min('price');

        return [
            'id' => $this->id,
            'name' => $professional?->business_name ?: $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'avatar_url' => $this->avatar_url ?? null,
            'bio' => $professional?->description,
            'address' => $this->formatAddress(),
            'city' => $this->city,
            'state' => $this->state,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            // Zero falsy: `? :` descartava distância 0 (profissional na coordenada exata
            // da busca) como se não desse para calcular. `isset` distingue "não calculado"
            // (NULL vindo de `NULL::double precision AS distance_km`, busca sem lat/lng) de
            // "calculado, deu zero" — mesmo padrão de `ProfessionalResource::distance_km`.
            'distance_km' => $this->when(
                isset($this->distance_km),
                fn () => round($this->distance_km, 2)
            ),
            'average_rating' => (float) ($professional?->average_rating ?? 0),
            'reviews_count' => (int) ($professional?->total_reviews ?? 0),
            // Mesmo problema do zero falsy: um serviço gratuito (R$ 0,00) virava "sem preço
            // informado" em vez de "grátis".
            'starting_price' => $minPrice !== null ? (float) $minPrice : null,
            // Badge "verificado" só após aprovação manual do CRMV pelo admin (CLAUDE.md §2).
            // Ter CRMV no cadastro não basta — tem que estar aprovado.
            'verified' => (bool) ($professional?->is_crmv_verified ?? false),
            'is_featured' => (bool) ($professional?->is_featured ?? false),
            'professional_type' => $professional?->professional_type,
            'professional_type_label' => $professional?->professional_type?->label() ?? 'Profissional',
            // Fase 2 do fluxo de agendamento: `team_size` só existe quando a query passou por
            // `TeamSizeQuery::applyTo()` — ausente (favoritos, por exemplo), o card assume
            // "conta unipessoal" em vez de quebrar. `has_team` > 1 porque o próprio dono já
            // conta como 1 membro (`organization_members` dele mesmo com `role=owner`).
            'team_size' => (int) ($this->team_size ?? 0),
            'has_team' => ((int) ($this->team_size ?? 0)) > 1,
            'professional' => [
                'type' => $professional?->professional_type,
                'business_name' => $professional?->business_name,
                'description' => $professional?->description,
                'specialties' => $professional?->specialties ?? [],
                // Fase 7 do fluxo de agendamento — especialidades da EQUIPE (dono de
                // organização só; vazio para conta unipessoal ou membro comum). Explica ao
                // tutor por que este resultado apareceu numa busca por especialidade que a
                // pessoa dona da conta não pratica pessoalmente.
                'team_specialties' => array_values(array_diff(
                    $professional?->team_specialties ?? [],
                    $professional?->specialties ?? [],
                )),
                'experience_years' => $professional?->experience_years,
                'crmv' => $professional?->crmv,
                'crmv_state' => $professional?->crmv_state,
                'working_days' => $professional?->working_days ?? [],
                'opening_hours' => $professional?->opening_hours,
                'closing_hours' => $professional?->closing_hours,
                'service_radius_km' => $professional?->service_radius_km,
                'average_rating' => (float) ($professional?->average_rating ?? 0),
                'total_reviews' => (int) ($professional?->total_reviews ?? 0),
            ],
            'services' => $professional?->services?->where('active', true)->whereNull('system_key')->map(fn ($service) => [
                'id' => $service->id,
                'name' => $service->name,
                'category' => $service->category,
                'duration' => $service->duration,
                'price' => (float) $service->price,
                'description' => $service->description,
            ])->values() ?? [],
            'availability' => [
                'has_online_booking' => true,
                'is_open_now' => $this->isOpenNow($professional),
            ],
        ];
    }

    protected function formatAddress(): string
    {
        $parts = array_filter([
            $this->address,
            $this->number,
            $this->neighborhood,
        ]);

        return implode(', ', $parts);
    }

    protected function isOpenNow(?object $professional): bool
    {
        if (! $professional?->working_days || ! $professional?->opening_hours || ! $professional?->closing_hours) {
            return false;
        }

        // Horário de funcionamento é hora local; a aplicação roda em UTC.
        $now = BusinessClock::now();
        $dayMap = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        $today = $dayMap[$now->dayOfWeek] ?? '';

        if (! in_array($today, $professional->working_days ?? [])) {
            return false;
        }

        // As colunas `time` chegam como `H:i:s`: comparar com `H:i` deixava o minuto de
        // abertura de fora (`09:00` < `09:00:00` como texto).
        $currentTime = $now->format('H:i');

        return $currentTime >= substr((string) $professional->opening_hours, 0, 5)
            && $currentTime <= substr((string) $professional->closing_hours, 0, 5);
    }
}
