<?php

namespace App\Services\Dashboard;

use App\DataTransferObjects\DashboardDateWindow;
use App\Models\Appointment;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lista de consultas de hoje e feed de atividade recente do dashboard do profissional —
 * extraído de `ProfessionalDashboardStatsService` para manter aquele serviço dentro do limite
 * de 200 linhas do projeto: é formatação de exibição (agenda do dia, feed de eventos), não
 * contagem/regra de negócio de estatística.
 */
final class ProfessionalDashboardActivityService
{
    /**
     * @param  list<int>  $professionalIds
     */
    public function todayAppointments(array $professionalIds, DashboardDateWindow $window): Collection
    {
        return Appointment::whereIn('professional_id', $professionalIds)
            ->where('appointment_date', '>=', $window->today)
            ->where('appointment_date', '<', $window->tomorrow)
            ->where('status', '!=', 'cancelled')
            ->with(['client:id,name', 'pet:id,name', 'service:id,name'])
            ->orderBy('appointment_time')
            ->get()
            ->map(fn (Appointment $appointment): array => $this->mapAppointmentDetail($appointment))
            ->values();
    }

    /**
     * @param  list<int>  $professionalIds
     */
    public function recentActivity(array $professionalIds): array
    {
        return array_merge(
            $this->recentAppointmentActivity($professionalIds),
            $this->recentPaymentActivity($professionalIds),
        );
    }

    private function mapAppointmentDetail(Appointment $appointment): array
    {
        return [
            'id' => $appointment->id,
            'time' => $appointment->appointment_time?->format('H:i') ?? '',
            'duration' => $appointment->duration ?? 30,
            'clientName' => $appointment->client?->name ?? 'Cliente',
            'petName' => $appointment->pet?->name ?? '',
            'service' => $appointment->service?->name ?? 'Consulta',
            'status' => $appointment->status,
        ];
    }

    /**
     * @param  list<int>  $professionalIds
     */
    private function recentAppointmentActivity(array $professionalIds): array
    {
        return $this->latest(Appointment::query(), $professionalIds, 3)
            ->with(['client:id,name', 'pet:id,name'])
            ->get()
            ->map(fn (Appointment $appointment): array => [
                'id' => $appointment->id,
                'type' => 'appointment',
                'text' => ($appointment->service_name ?? 'Consulta').' - '.($appointment->pet?->name ?? '').' ('.($appointment->client?->name ?? '').')',
                'time' => $appointment->updated_at->diffForHumans(),
            ])
            ->all();
    }

    /**
     * @param  list<int>  $professionalIds
     */
    private function recentPaymentActivity(array $professionalIds): array
    {
        return $this->latest(Invoice::query()->where('status', 'paid'), $professionalIds, 2)
            ->get()
            ->map(fn (Invoice $invoice): array => [
                'id' => $invoice->id,
                'type' => 'payment',
                'text' => 'Pagamento recebido - R$ '.number_format((float) $invoice->total, 2, ',', '.'),
                'time' => $invoice->updated_at->diffForHumans(),
            ])
            ->all();
    }

    /**
     * Os últimos de cada profissional e, entre eles, os últimos da equipe. Pedir direto "os últimos
     * da equipe" ordenava o histórico inteiro para mostrar três linhas.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<int>  $professionalIds
     * @return Builder<TModel>
     */
    private function latest(Builder $query, array $professionalIds, int $limit): Builder
    {
        $candidates = collect($professionalIds)
            ->map(fn (int $id) => DB::query()->fromSub(
                (clone $query)->where('professional_id', $id)->orderByDesc('updated_at')->limit($limit)->select('id')->toBase(), 'latest'
            )->select('id'))
            ->reduce(fn (?QueryBuilder $all, QueryBuilder $one): QueryBuilder => $all === null ? $one : $all->unionAll($one));

        return $query->whereIn('id', $candidates ?? [])->orderByDesc('updated_at')->limit($limit);
    }
}
