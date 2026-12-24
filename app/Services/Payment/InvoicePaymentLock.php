<?php

namespace App\Services\Payment;

use App\Exceptions\Payment\OnlinePaymentException;
use App\Models\Invoice;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Uma operação de cobrança por fatura de cada vez (gerar Pix, dar baixa no balcão, cancelar).
 *
 * É trava de cache, e não de linha: a operação fala com o gateway, e o que ele já fez precisa
 * ficar gravado mesmo se o passo seguinte falhar, o que uma transação aberta desfaria.
 */
final class InvoicePaymentLock
{
    /** Folga sobre o pior caso: cancelar, consultar e criar, 15 s cada. */
    private const TTL_SECONDS = 90;

    private const WAIT_SECONDS = 10;

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function run(Invoice $invoice, Closure $operation): mixed
    {
        try {
            return Cache::lock("invoice-payment:{$invoice->id}", self::TTL_SECONDS)->block(self::WAIT_SECONDS, $operation);
        } catch (LockTimeoutException) {
            throw OnlinePaymentException::busy();
        }
    }
}
