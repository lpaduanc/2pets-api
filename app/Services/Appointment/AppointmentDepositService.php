<?php

namespace App\Services\Appointment;

use App\Contracts\PaymentGatewayInterface;
use App\DataTransferObjects\Payment\PayerProfile;
use App\Enums\DepositStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Events\AppointmentDepositCharged;
use App\Events\AppointmentDepositPaid;
use App\Models\Appointment;
use App\Models\Payment;
use App\Models\Service;
use App\Services\Invoice\DepositInvoiceLinker;
use App\Services\Payment\GatewayPaymentRefresher;
use App\Services\Payment\InvoiceSettlementService;
use Illuminate\Support\Facades\Log;

/**
 * Fase 6 do fluxo de agendamento: cobra o sinal (se aplicável) quando o profissional
 * confirma um agendamento, e resolve o pagamento quando o webhook do gateway avisa que foi
 * pago. Nunca cria fatura — sinal é cobrado ANTES de qualquer `Invoice` existir (ela só
 * nasce no início do atendimento, `ConsultationController::start`).
 */
final class AppointmentDepositService
{
    /**
     * O tutor recebe o Pix do sinal por notificação e não tem como gerar outro: precisa de mais
     * prazo que o da fatura, que nasce com a tela aberta. É o padrão do Mercado Pago.
     */
    private const PIX_EXPIRATION_HOURS = 24;

    public function __construct(
        private readonly DepositConfigResolver $configResolver,
        private readonly PaymentGatewayInterface $gateway,
        private readonly GatewayPaymentRefresher $refresher,
        private readonly DepositInvoiceLinker $invoiceLinker,
        private readonly InvoiceSettlementService $settlement,
    ) {}

    /**
     * Chamado por `AppointmentConfirmationService::confirm()`. Sem sinal aplicável, não
     * toca em NADA do agendamento — `deposit_status` continua `none`, o valor do critério
     * de aceite explícito do dono do produto ("o caminho sem sinal não pode regredir").
     */
    public function chargeIfApplicable(Appointment $appointment): void
    {
        $service = $appointment->service;

        if ($service === null) {
            return;
        }

        $percentage = $this->configResolver->resolvePercentageFor($service);

        if ($percentage === null) {
            return;
        }

        $amount = $this->calculateAmount($service, $percentage);

        if ($amount <= 0.0) {
            return;
        }

        $appointment->update([
            'deposit_amount' => $amount,
            'deposit_status' => DepositStatus::PENDING->value,
        ]);

        $payment = $this->createCharge($appointment, $amount);

        AppointmentDepositCharged::dispatch($appointment->fresh(), $payment);
    }

    /**
     * Mesma convenção de dinheiro já usada pelo projeto (`InvoiceTotalsCalculator::
     * roundMoney()`): `round()` do PHP, 2 casas — nunca float solto sem arredondar antes de
     * gravar em coluna `decimal:2`.
     */
    private function calculateAmount(Service $service, float $percentage): float
    {
        return round(((float) $service->price) * $percentage / 100, 2);
    }

    /**
     * `null` quando o gateway falha (sem credencial configurada, rede fora, etc.) — o
     * agendamento já ficou `pending` antes desta chamada, então o tutor ainda vê "sinal
     * pendente" e o profissional ainda pode cancelar manualmente; só não há um link de
     * pagamento pronto. Nenhuma linha de `Payment` "fantasma" é criada para uma tentativa
     * que nunca existiu no gateway (sem um `gateway_payment_id` real não há o que
     * reconciliar depois).
     */
    private function createCharge(Appointment $appointment, float $amount): ?Payment
    {
        $client = $appointment->client;

        if ($client === null) {
            return null;
        }

        try {
            $result = $this->gateway->createPayment(
                $amount,
                PaymentMethod::PIX,
                PayerProfile::fromUser($client)->toArray(),
                1,
                [
                    'description' => "Sinal do agendamento #{$appointment->id}",
                    'external_reference' => "appointment-deposit-{$appointment->id}",
                    'expires_at' => now()->addHours(self::PIX_EXPIRATION_HOURS),
                ],
            );
        } catch (\Throwable $exception) {
            Log::error('Falha ao criar cobrança de sinal', [
                'appointment_id' => $appointment->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! ($result['success'] ?? false)) {
            Log::warning('Gateway recusou a cobrança de sinal', [
                'appointment_id' => $appointment->id,
                'error' => $result['error'] ?? 'unknown',
            ]);

            return null;
        }

        return Payment::create([
            'appointment_id' => $appointment->id,
            'user_id' => $client->id,
            'gateway' => 'mercadopago',
            'gateway_payment_id' => $result['payment_id'],
            'purpose' => PaymentPurpose::DEPOSIT->value,
            'method' => PaymentMethod::PIX->value,
            'amount' => $amount,
            'status' => $result['status'],
            'paid_at' => $result['status'] === PaymentStatus::PAID->value ? now() : null,
            'expires_at' => $result['expires_at'] ?? null,
            'metadata' => [
                'qr_code' => $result['qr_code'] ?? null,
                'qr_code_base64' => $result['qr_code_base64'] ?? null,
                'ticket_url' => $result['ticket_url'] ?? null,
            ],
        ]);
    }

    /**
     * Traz o status do sinal do gateway (`GatewayPaymentSynchronizer`). Sinal pago marca o
     * agendamento, abate da fatura se ela já existir e avisa o profissional uma vez só.
     *
     * @return bool `false` quando o gateway não respondeu
     */
    public function syncStatusFromGateway(Payment $payment): bool
    {
        $paidAppointment = null;

        $answered = $this->refresher->refresh($payment, function (Payment $deposit, PaymentStatus $status) use (&$paidAppointment): void {
            if ($status === PaymentStatus::PAID) {
                $paidAppointment = $this->markAsPaid($deposit);
            }

            if ($status === PaymentStatus::REFUNDED) {
                $this->settlement->reflectRefund($deposit);
            }
        });

        if ($paidAppointment !== null) {
            AppointmentDepositPaid::dispatch($paidAppointment->fresh(), $payment);
        }

        return $answered;
    }

    /** O agendamento, se foi este pagamento que quitou o sinal. */
    private function markAsPaid(Payment $deposit): ?Appointment
    {
        $appointment = Appointment::query()->lockForUpdate()->find($deposit->appointment_id);

        if ($appointment === null) {
            return null;
        }

        $this->invoiceLinker->link($appointment);

        if ($appointment->deposit_status === DepositStatus::PAID->value) {
            return null;
        }

        $appointment->update(['deposit_status' => DepositStatus::PAID->value]);

        return $appointment;
    }
}
