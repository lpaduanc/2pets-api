<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Agenda, painel, Clientes e Business Insight com histórico grande: medidos com 1 milhão de
 * agendamentos (docs/gap-petflow/PLANO.md, "Teste de carga local"). `CONCURRENTLY` não bloqueia a
 * gravação em produção (e não roda dentro de transação).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'idx_appointments_professional_client' => 'appointments (professional_id, client_id, appointment_date, status) WHERE deleted_at IS NULL',
        'idx_appointments_professional_service' => 'appointments (professional_id, service_id, type) WHERE deleted_at IS NULL',
        'idx_appointments_professional_updated' => 'appointments (professional_id, updated_at) WHERE deleted_at IS NULL',
        'idx_invoices_professional_status_created' => 'invoices (professional_id, status, created_at) INCLUDE (total) WHERE deleted_at IS NULL',
        'idx_invoices_professional_paid_on' => "invoices (professional_id, (COALESCE(payment_date, issue_date))) INCLUDE (total) WHERE status = 'paid' AND deleted_at IS NULL",
        'idx_invoices_professional_paid_updated' => "invoices (professional_id, updated_at) WHERE status = 'paid' AND deleted_at IS NULL",
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$name} ON {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
    }
};
