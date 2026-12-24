<?php

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;

class PaymentPolicy
{
    /**
     * Devolver dinheiro é decidir a cobrança: a mesma pessoa que pode cancelar a fatura. Sinal ainda
     * sem fatura é de quem atende ou do dono do estabelecimento do agendamento.
     */
    public function refund(User $user, Payment $payment): bool
    {
        if ($user->role === 'admin') {
            return true;
        }

        if ($payment->invoice !== null) {
            return $user->can('manage', $payment->invoice);
        }

        $appointment = $payment->appointment;

        return $appointment !== null && (
            $appointment->professional_id === $user->id
            || ($appointment->organization_id !== null && $user->ownsOrganization($appointment->organization_id))
        );
    }
}
