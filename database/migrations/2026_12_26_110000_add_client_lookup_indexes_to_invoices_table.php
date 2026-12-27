<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `invoices` não tinha índice por profissional nem por cliente: carteira de clientes, painel e
 * Business Insight liam a tabela inteira. `CONCURRENTLY` não bloqueia o faturamento em produção
 * (e não roda dentro de transação).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_invoices_professional_client ON invoices (professional_id, client_id) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_invoices_client ON invoices (client_id) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS idx_invoices_professional_client');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS idx_invoices_client');
    }
};
