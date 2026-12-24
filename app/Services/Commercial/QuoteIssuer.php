<?php

namespace App\Services\Commercial;

use App\Models\Invoice;
use App\Models\Sale;

/**
 * "Quem está orçando" (ou cobrando) — cabeçalho do PDF da fatura, do PDF e da página pública do orçamento (doc 24: "PDF com
 * identidade visual da clínica").
 *
 * Com organização, é a clínica (razão social, CNPJ, endereço). Sem organização é o vet volante,
 * e o cabeçalho vira o nome comercial dele (ou o nome da pessoa) com o CRMV no lugar do CNPJ.
 * Um só lugar para as duas saídas não divergirem.
 */
final class QuoteIssuer
{
    /**
     * @return array{name: string, document: ?string, address: ?string, city: ?string, state: ?string, phone: ?string}
     */
    public static function for(Sale|Invoice $quote): array
    {
        $quote->loadMissing(['organization', 'professional.professional']);

        $organization = $quote->organization;

        if ($organization !== null) {
            $street = trim(implode(', ', array_filter([
                $organization->address,
                $organization->number,
                $organization->neighborhood,
            ])));

            return [
                'name' => $organization->business_name,
                'document' => $organization->cnpj ? 'CNPJ '.$organization->cnpj : null,
                'address' => $street !== '' ? $street : null,
                'city' => $organization->city,
                'state' => $organization->state,
                'phone' => $quote->professional?->phone,
            ];
        }

        $user = $quote->professional;
        $profile = $user?->professional;

        return [
            'name' => $profile?->business_name ?: ($user?->name ?? 'Profissional'),
            'document' => $profile?->crmv ? 'CRMV '.self::crmvWithState($profile->crmv, $profile->crmv_state) : null,
            'address' => $user?->address,
            'city' => $user?->city,
            'state' => $user?->state ?? null,
            'phone' => $user?->phone,
        ];
    }

    /** Parte dos cadastros já traz a UF no próprio número ("12345-SP"). */
    private static function crmvWithState(string $crmv, ?string $state): string
    {
        $hasState = $state === null || $state === '' || preg_match('/[^A-Z]'.preg_quote($state, '/').'$/i', $crmv) === 1;

        return $hasState ? $crmv : "{$crmv}/{$state}";
    }
}
