<?php

namespace App\Support\Appointment;

use App\Enums\InvoiceStatus;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** O que as rotas de agendamento do tutor carregam, num lugar só para lista e detalhe não divergirem. */
final class TutorAppointmentRelations
{
    /** @return array<int|string, string|Closure> */
    public static function for(User $tutor): array
    {
        return [
            'professional.professional',
            'pet',
            'service',
            'organization.owner',
            // Rascunho nunca aparece. A fatura é do dono do pet na época: depois de uma
            // transferência, quem agendou pode não ser quem paga.
            // `chaperone`: a fatura lê o status do agendamento sem uma query por linha.
            'invoice' => fn (HasOne $invoice) => $invoice
                ->chaperone('appointment')
                ->where('client_id', $tutor->id)
                ->where('status', '!=', InvoiceStatus::DRAFT->value)
                ->with('payments'),
        ];
    }
}
