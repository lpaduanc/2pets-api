<?php

namespace App\Services\Dashboard;

use App\DataTransferObjects\DashboardDateWindow;
use App\DataTransferObjects\ProfessionalDashboardScope;
use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\Professional;
use App\Models\Review;
use App\Models\User;
use App\Services\Finance\FinancialOverviewService;
use App\Services\Insights\Business\BusinessClientsInsight;
use App\Support\BusinessClock;
use Illuminate\Support\Facades\DB;

/**
 * Orquestra `GET /professional/dashboard/stats`. Move para cá a regra de negócio que antes
 * vivia inteira em `ProfessionalDashboardController::stats()` (Object Calisthenics: controller
 * só recebe requisição, delega e devolve resource) e adiciona os contadores que a auditoria da
 * tela inicial encontrou mortos (`appointmentsTrend`, `clientsTrend`) — ver
 * `ProfessionalCatalogCountsService`/`ProfessionalOperationalAlertsService` para o resto e
 * `ProfessionalDashboardActivityService` para a agenda do dia e o feed de atividade.
 */
final class ProfessionalDashboardStatsService
{
    public function __construct(
        private readonly ProfessionalScopeResolver $scopeResolver,
        private readonly ProfessionalCatalogCountsService $catalogCounts,
        private readonly ProfessionalOperationalAlertsService $operationalAlerts,
        private readonly ProfessionalDashboardActivityService $activity,
        private readonly FinancialOverviewService $financial,
        private readonly BusinessClientsInsight $clients,
    ) {}

    /**
     * @return array{stats: array, todayAppointments: \Illuminate\Support\Collection, recentActivity: array, professionalContext: array}
     */
    public function build(User $user, Professional $professional): array
    {
        $scope = $this->scopeResolver->resolve($user);
        $window = new DashboardDateWindow;

        $appointmentCounters = $this->fetchAppointmentCounters($scope->professionalIds, $window);
        $invoiceCounters = $this->fetchInvoiceCounters($scope->professionalIds, $window);

        $stats = array_merge(
            $this->buildStats($professional, $scope, $appointmentCounters, $invoiceCounters),
            $this->catalogCounts->collect($scope),
            $this->operationalAlerts->collect($user, $scope),
        );

        return [
            'stats' => $stats,
            'todayAppointments' => $this->activity->todayAppointments($scope->professionalIds, $window),
            'recentActivity' => $this->activity->recentActivity($scope->professionalIds),
            'professionalContext' => $this->buildProfessionalContext($professional, $scope),
        ];
    }

    /**
     * @param  list<int>  $professionalIds
     */
    private function buildStats(Professional $professional, ProfessionalDashboardScope $scope, array $appointmentCounters, array $invoiceCounters): array
    {
        // Novo = primeira visita neste mês. Contar quem MARCOU no mês fazia de todo cliente
        // antigo um cliente novo, e divergia do Business Insight.
        $clients = $this->clients->collect($scope->professionalIds, BusinessClock::today());

        return [
            'todayAppointments' => $appointmentCounters['today_count'],
            'pendingConfirmations' => $appointmentCounters['pending_confirmations'],
            'appointmentsTrend' => $this->percentTrend($appointmentCounters['today_count'], $appointmentCounters['yesterday_count']),
            'monthlyRevenue' => $invoiceCounters['monthly_revenue'],
            'revenueTrend' => $this->percentTrend($invoiceCounters['monthly_revenue'], $invoiceCounters['last_month_revenue']),
            'pendingInvoices' => $invoiceCounters['pending_invoices'],
            'newClients' => $clients['new'],
            'clientsTrend' => $clients['change_percent'],
            'totalClients' => $appointmentCounters['total_clients'],
            'rating' => (float) ($professional->average_rating ?? 0),
            'totalReviews' => $this->countVisibleReviews($scope->professionalIds),
        ];
    }

    /**
     * @param  list<int>  $professionalIds
     * @return array{today_count: int, yesterday_count: int, pending_confirmations: int, total_clients: int}
     */
    private function fetchAppointmentCounters(array $professionalIds, DashboardDateWindow $window): array
    {
        // Uma consulta por pergunta, cada uma no seu índice: contar tudo numa passada só relia o
        // histórico inteiro da clínica a cada abertura do painel.
        $appointments = Appointment::query()->whereIn('professional_id', $professionalIds);
        $days = (clone $appointments)
            ->where('appointment_date', '>=', $window->yesterday)
            ->where('appointment_date', '<', $window->tomorrow)
            ->where('status', '!=', 'cancelled')
            ->selectRaw(
                'COUNT(*) FILTER (WHERE appointment_date >= ?) AS today_count, COUNT(*) FILTER (WHERE appointment_date < ?) AS yesterday_count',
                [$window->today, $window->today]
            )->toBase()->first();

        return [
            'today_count' => (int) $days->today_count,
            'yesterday_count' => (int) $days->yesterday_count,
            'pending_confirmations' => (clone $appointments)->where('status', 'pending')->count(),
            'total_clients' => DB::query()->fromSub((clone $appointments)->distinct()->select('client_id')->toBase(), 'clients')->count(),
        ];
    }

    /**
     * @param  list<int>  $professionalIds
     * @return array{monthly_revenue: float, last_month_revenue: float, pending_invoices: int}
     */
    private function fetchInvoiceCounters(array $professionalIds, DashboardDateWindow $window): array
    {
        $invoices = Invoice::query()->whereIn('professional_id', $professionalIds);
        $row = (clone $invoices)->where('status', 'paid')->where('created_at', '>=', $window->lastMonth)->selectRaw(
            'COALESCE(SUM(total) FILTER (WHERE created_at >= ?), 0) AS monthly_revenue,
             COALESCE(SUM(total) FILTER (WHERE created_at < ?), 0) AS last_month_revenue',
            [$window->thisMonth, $window->lastMonthEnd]
        )->toBase()->first();

        // Receita é TUDO que entrou, não só a fatura do atendimento: o recebido nas vendas do
        // PDV (produto ou serviço) soma aqui, pelo mesmo recorte de pessoas (doc gap-simplesvet/01).
        $saleRevenue = $this->financial->saleReceiptsTotal($professionalIds, $window->thisMonth, now());
        $lastMonthSaleRevenue = $this->financial->saleReceiptsTotal(
            $professionalIds,
            $window->lastMonth,
            $window->lastMonthEnd->copy()->subSecond(),
        );

        return [
            'monthly_revenue' => round((float) $row->monthly_revenue + $saleRevenue, 2),
            'last_month_revenue' => round((float) $row->last_month_revenue + $lastMonthSaleRevenue, 2),
            'pending_invoices' => (clone $invoices)->where('status', 'pending')->count(),
        ];
    }

    /**
     * `null` quando não há base de comparação (período anterior zerado) — diferente de `0`,
     * que afirmaria "sem variação". Vale para os três (`appointmentsTrend`, `clientsTrend`,
     * `revenueTrend`): antes desta unificação, `revenueTrend` sozinho ainda respondia `0`
     * nesse caso (defeito original que motivou a auditoria do dashboard, sobrevivendo num
     * campo). Front já esconde o selo de tendência quando o valor é falsy.
     */
    private function percentTrend(float $current, float $previous): ?int
    {
        if ($previous === 0.0) {
            return null;
        }

        return (int) round((($current - $previous) / $previous) * 100);
    }

    /**
     * Isolado porque `is_visible` foi adicionado depois e algum ambiente pode ainda não ter a
     * coluna — mantém o `try/catch` defensivo que já existia antes desta mudança.
     *
     * @param  list<int>  $professionalIds
     */
    private function countVisibleReviews(array $professionalIds): int
    {
        try {
            return Review::whereIn('professional_id', $professionalIds)
                ->where('is_visible', true)
                ->count();
        } catch (\Exception $e) {
            return 0;
        }
    }

    private function buildProfessionalContext(Professional $professional, ProfessionalDashboardScope $scope): array
    {
        return [
            'role' => $scope->role,
            'professionalType' => $professional->professional_type?->value,
            'isClinical' => $scope->isClinical,
            'isClinicAggregate' => $scope->isClinicAggregate,
        ];
    }
}
