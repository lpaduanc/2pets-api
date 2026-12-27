<?php

namespace App\Services\Demo;

use App\Models\Organization;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Desfaz a demonstração pelas marcas de `ClinicDemoHistory`. Venda feita à mão para um cliente
 * fictício vai junto — ela não faz sentido sem o cliente.
 */
final class ClinicDemoHistoryRemover
{
    public function exists(Organization $clinic): bool
    {
        return $this->clients($clinic)->exists();
    }

    /** @return array<string, int> */
    public function remove(Organization $clinic): array
    {
        return DB::transaction(function () use ($clinic): array {
            $clientIds = $this->clients($clinic)->pluck('id');
            $saleIds = DB::table('sales')->where('organization_id', $clinic->id)->whereIn('client_id', $clientIds)->pluck('id');
            $productIds = DB::table('products')->where('organization_id', $clinic->id)->where('sku', 'like', ClinicDemoHistory::SKU_PREFIX.'%')->pluck('id');
            $entries = DB::table('financial_entries')->where('organization_id', $clinic->id);

            return [
                'financial_entries' => (clone $entries)->where('reference_type', 'sale')->whereIn('reference_id', $saleIds)->delete()
                    + (clone $entries)->where('notes', ClinicDemoHistory::NOTE)->delete(),
                'stock_movements' => DB::table('stock_movements')->whereIn('product_id', $productIds)->delete(),
                'cash_registers' => DB::table('cash_registers')->where('organization_id', $clinic->id)->where('notes', ClinicDemoHistory::NOTE)->delete(),
                // Itens, recebimentos, parcelas de cartão e rentabilidade saem em cascata.
                'sales' => DB::table('sales')->whereIn('id', $saleIds)->delete(),
                'products' => DB::table('products')->whereIn('id', $productIds)->delete(),
                // Pets, atendimentos e perfis de relacionamento saem em cascata.
                'clients' => DB::table('users')->whereIn('id', $clientIds)->delete(),
            ];
        });
    }

    private function clients(Organization $clinic): Builder
    {
        return DB::table('users')->where('email', 'like', sprintf('cliente%%.org%d@%s', $clinic->id, ClinicDemoHistory::EMAIL_DOMAIN));
    }
}
