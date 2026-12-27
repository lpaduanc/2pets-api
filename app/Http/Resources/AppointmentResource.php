<?php

namespace App\Http\Resources;

use App\Enums\AppointmentStatus;
use App\Enums\DepositStatus;
use App\Models\Invoice;
use App\Services\Booking\Agenda\AgendaServiceLabels;
use App\Support\Appointment\RebookingTarget;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'professional_id' => $this->professional_id,

            // Core fields — appointment_date holds only the calendar date (time is always 00:00:00);
            // the real time of day lives in the separate `appointment_time` column (see BookingService::createBooking)
            'appointment_date' => $this->appointment_date?->toISOString(),
            'appointment_time' => $this->appointment_time?->format('H:i'),
            'duration' => $this->duration,
            'type' => $this->type,
            // Item 14 (achado do frontend) — metadado OPCIONAL de agenda (nome/cor), nunca a
            // fonte de `type`/prontuário/faturamento acima. `null` quando não escolhido ou não
            // carregado (evita N+1 — só populado quando o controller faz `with('appointmentType')`).
            'appointment_type' => $this->whenLoaded('appointmentType', fn (): ?array => $this->appointmentType === null ? null : [
                'id' => $this->appointmentType->id,
                'name' => $this->appointmentType->name,
                'color' => $this->appointmentType->color,
            ]),
            'status' => $this->status,

            // Details
            'reason' => $this->reason,
            'notes' => $this->notes,
            'price' => $this->price ? (float) $this->price : null,
            // PLANO 2.7: sessão de pacote agendada.
            'sold_package_id' => $this->sold_package_id,
            // PLANO 3.1: ocorrência de série — o front abre o diálogo de escopo quando há série.
            'series_id' => $this->series_id,
            'occurrence_index' => $this->occurrence_index,
            'is_exception' => (bool) $this->is_exception,
            'series' => $this->when($this->series_id !== null && $this->relationLoaded('series'), fn () => $this->series?->summary()),
            'cancellation_reason' => $this->cancellation_reason,
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'confirmed_at' => $this->confirmed_at?->toISOString(),

            // Fila do dia (item 21 do backlog gap-simplesvet) — rótulo derivado de
            // (status, checked_in_at), ver `Appointment::queueLabel()`.
            'checked_in_at' => $this->checked_in_at?->toISOString(),
            'queue_label' => $this->queueLabel(),

            // Sinal (Fase 6) — `deposit_status` sempre presente (default `none`), para o
            // painel do profissional saber quando um agendamento tem "sinal pendente" sem
            // precisar de outra chamada. Caminho sem sinal: `deposit_status` é sempre
            // `none` e `deposit_amount` sempre `null`, idêntico a antes desta fase.
            //
            // `tryFrom(... ?? NONE)` em vez de `from()`: `Appointment::create()` sem
            // `deposit_status` no payload devolve o atributo `null` em memória até um
            // `refresh()` (o INSERT nem inclui a coluna — quem preenche é o DEFAULT do
            // banco), e vários controllers que criam agendamento (`AppointmentController::
            // store`, fluxo de paciente novo, walk-in) não fazem esse refresh antes de
            // devolver a resposta. Mesma classe de bug já documentada em
            // `taxonomia-servico-tipo-atendimento.md` — resolvida aqui no Resource, que é o
            // único ponto por onde toda resposta de agendamento passa, em vez de caçar
            // cada call site.
            'deposit_amount' => $this->deposit_amount ? (float) $this->deposit_amount : null,
            'deposit_status' => $this->deposit_status ?? DepositStatus::NONE->value,
            'deposit_status_label' => (DepositStatus::tryFrom((string) $this->deposit_status) ?? DepositStatus::NONE)->label(),

            // Formatted helpers for the frontend
            'status_label' => $this->getStatusLabel(),
            'type_label' => $this->getTypeLabel(),

            // Serviço agendado pelo tutor (`service_id`) — `null` se o serviço foi excluído.
            'service_name' => $this->whenLoaded('service', fn (): ?string => $this->service?->name),
            // Nome(s) do serviço para a agenda (tipo de atendimento quando não há serviço).
            'service_labels' => $this->when(
                $this->relationLoaded('service') && $this->relationLoaded('services'),
                fn (): array => AgendaServiceLabels::for($this->resource),
            ),
            // "Agendar de novo" (app do tutor): só sai quando as rotas do tutor carregam
            // `service` e `organization.owner`.
            'rebooking' => $this->when(
                $this->relationLoaded('service') && $this->relationLoaded('organization'),
                fn (): ?array => RebookingTarget::for($this->resource)?->toArray(),
            ),

            // Relationships (only when loaded)
            'client' => new UserResource($this->whenLoaded('client')),
            'professional' => new UserResource($this->whenLoaded('professional')),
            'pet' => new PetResource($this->whenLoaded('pet')),

            // Contrato docs/atendimento-veterinario/09-faturamento-do-atendimento.md §13.2/
            // §13.7: serviços contratados (consulta + vacina + banho...). `price` acima já é
            // o total estimado — soma desta lista quando ela é usada.
            'services' => AppointmentServiceResource::collection($this->whenLoaded('services')),

            // Fatura `pending` criada automaticamente pelo `start()` (contrato §13.5) — vale
            // para QUALQUER tipo de agendamento, inclusive `grooming` (não tem MedicalRecord,
            // mas tem fatura igual). `null` até haver serviço/cobrança lançada (invariante 11).
            'invoice_id' => $this->whenLoaded('invoice', fn (?Invoice $invoice): ?int => $invoice?->id, null),
            'invoice' => $this->when(
                $this->hasTutorInvoice($request),
                fn (): ?TutorInvoiceSummaryResource => $this->invoice === null ? null : new TutorInvoiceSummaryResource($this->invoice),
            ),
            // PLANO 3.7: leva e traz (só quando carregado).
            'transport' => $this->whenLoaded('transport', fn () => $this->transport === null ? null : [
                'id' => $this->transport->id,
                'type' => $this->transport->type->value,
                'status' => $this->transport->status->value,
                'fee' => (string) $this->transport->fee,
                'distance_km' => $this->transport->distance_km === null ? null : (string) $this->transport->distance_km,
                'delivery_zone_id' => $this->transport->delivery_zone_id,
            ]),

            // Nested medical data (when loaded)
            'medical_records' => $this->whenLoaded('medicalRecords'),
            'prescriptions' => $this->whenLoaded('prescriptions'),
            'vaccinations' => $this->whenLoaded('vaccinations'),

            // Timestamps
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /**
     * Resumo da fatura só na leitura do próprio tutor com `TutorAppointmentRelations`; as rotas do
     * profissional carregam só `invoice:id,appointment_id` e continuam sem a chave.
     */
    private function hasTutorInvoice(Request $request): bool
    {
        return $this->client_id === $request->user()?->id
            && $this->relationLoaded('invoice')
            && ($this->invoice === null || $this->invoice->relationLoaded('payments'));
    }

    /**
     * `AppointmentStatus` é a fonte única dos rótulos — status desconhecido (dado legado ou
     * inconsistente) ainda assim mostra algo em vez de quebrar a resposta.
     */
    private function getStatusLabel(): string
    {
        return AppointmentStatus::tryFrom($this->status ?? '')?->label()
            ?? ucfirst($this->status ?? '');
    }

    private function getTypeLabel(): string
    {
        return match ($this->type) {
            'consultation' => 'Consulta',
            'surgery' => 'Cirurgia',
            'vaccination' => 'Vacinação',
            'exam' => 'Exame',
            'emergency' => 'Emergência',
            'grooming' => 'Banho e Tosa',
            'checkup' => 'Check-up',
            'hospitalization' => 'Internação',
            default => ucfirst($this->type ?? ''),
        };
    }
}
