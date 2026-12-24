<?php

namespace App\Services\Search;

use App\Enums\ProfessionalType;
use App\Support\Registration\ProfessionalCapabilityRegistry;
use App\Support\Registration\ProfessionalTypeCapabilities;
use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Filtro "Atende em casa". Três formas de o cadastro dizer a mesma coisa:
 *
 * 1. o diferencial `home_visit_available` marcado (clínica ou vet);
 * 2. tipo VOLANTE (`mobileTypes()`): atender em deslocamento é o próprio tipo;
 * 3. tipo com endereço fixo em que o raio de atendimento é opcional (banho e tosa móvel,
 *    adestramento a domicílio) e que informou um raio.
 *
 * Só a coluna `home_visit_available` não basta: quase ninguém a preenche, e o vet volante —
 * que só atende em casa — ficaria de fora. Raio preenchido em tipo que não usa raio (dado
 * legado em clínica/petshop) não conta.
 *
 * Devolve CONDIÇÃO, para entrar na subquery única sobre `professionals` (ver
 * `ProfessionalSearchService::applyProfessionalFilters()`).
 */
final class HomeServiceCondition
{
    /** @return Closure(QueryBuilder): void */
    public function build(): Closure
    {
        return fn (QueryBuilder $sub) => $sub->where(fn (QueryBuilder $group) => $group
            ->where('professionals.home_visit_available', true)
            ->orWhereIn('professionals.professional_type', $this->valuesOf(ProfessionalCapabilityRegistry::mobileTypes()))
            ->orWhere(fn (QueryBuilder $withRadius) => $withRadius
                ->whereIn('professionals.professional_type', $this->valuesOf($this->radiusTypes()))
                ->whereNotNull('professionals.service_radius_km')));
    }

    /** @return list<ProfessionalType> */
    private function radiusTypes(): array
    {
        $capabilities = array_filter(
            ProfessionalCapabilityRegistry::all(),
            fn (ProfessionalTypeCapabilities $item): bool => $item->serviceRadius !== null,
        );

        return array_values(array_map(fn (ProfessionalTypeCapabilities $item): ProfessionalType => $item->type, $capabilities));
    }

    /**
     * @param  list<ProfessionalType>  $types
     * @return list<string>
     */
    private function valuesOf(array $types): array
    {
        return array_map(fn (ProfessionalType $type): string => $type->value, $types);
    }
}
