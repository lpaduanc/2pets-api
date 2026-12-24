<?php

namespace App\Enums;

/** Por que o tutor não consegue pagar a fatura pelo app agora (`code` do 422 e `reason` da leitura). */
enum OnlinePaymentBlock: string
{
    case IN_PROGRESS = 'in_progress';
    case NOT_CONFIGURED = 'not_configured';
    case NOT_PAYABLE = 'not_payable';
    case METHOD_UNAVAILABLE = 'method_unavailable';
    case GATEWAY_ERROR = 'gateway_error';

    public function message(): string
    {
        return match ($this) {
            self::IN_PROGRESS => 'O atendimento ainda está em andamento. O pagamento é liberado quando ele terminar.',
            self::NOT_CONFIGURED => 'O pagamento pelo app ainda não está disponível. Combine o pagamento com o profissional.',
            self::NOT_PAYABLE => 'Esta fatura não tem valor em aberto para pagar.',
            self::METHOD_UNAVAILABLE => 'Esta forma de pagamento não está disponível.',
            self::GATEWAY_ERROR => 'Não foi possível gerar a cobrança agora. Tente de novo em alguns minutos.',
        };
    }
}
