<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case PENDING = 'pending';
    case PROCESSING = 'processing';
    case PAID = 'paid';
    case FAILED = 'failed';
    case REFUNDED = 'refunded';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendente',
            self::PROCESSING => 'Processando',
            self::PAID => 'Pago',
            self::FAILED => 'Falhou',
            self::REFUNDED => 'Reembolsado',
            self::CANCELLED => 'Cancelado',
        };
    }

    public function isPaid(): bool
    {
        return $this === self::PAID;
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::PAID, self::REFUNDED, self::CANCELLED, self::FAILED]);
    }

    /** Cobrança que ainda pode ser paga no gateway. */
    public function isOpen(): bool
    {
        return in_array($this, [self::PENDING, self::PROCESSING], true);
    }

    /**
     * Mudanças que uma consulta ao gateway pode aplicar: nunca volta atrás. `failed`/`cancelled`
     * → `paid` existe porque o Pix pode ser pago no instante em que a cobrança era cancelada, e
     * dinheiro recebido precisa aparecer.
     */
    public function canMoveTo(self $target): bool
    {
        return match ($this) {
            self::PENDING => $target !== self::PENDING,
            self::PROCESSING => ! $target->isOpen(),
            self::PAID => $target === self::REFUNDED,
            self::FAILED, self::CANCELLED => $target === self::PAID,
            self::REFUNDED => false,
        };
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return [self::PENDING->value, self::PROCESSING->value];
    }
}
