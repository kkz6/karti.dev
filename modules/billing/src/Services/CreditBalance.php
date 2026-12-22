<?php

declare(strict_types=1);

namespace Modules\Billing\Services;

use Brick\Math\BigInteger;
use Modules\Billing\Models\CreditNote;

class CreditBalance
{
    public function used(CreditNote $note): BigInteger
    {
        $note->loadMissing('allocations');
        $used=BigInteger::zero();
        foreach ($note->allocations as $a) {
            if (! $a->reversed_at) {
                $used=$used->plus($a->amount_minor);
            }
        }

        return $used;
    }

    public function refunded(CreditNote $note): BigInteger
    {
        $note->loadMissing('refunds');
        $sum=BigInteger::zero();
        foreach ($note->refunds as $r) {
            if (! $r->reversed_at) {
                $sum=$sum->plus($r->amount_minor);
            }
        }

        return $sum;
    }

    public function available(CreditNote $note): BigInteger
    {
        if ($note->status !== 'issued') {
            return BigInteger::zero();
        }

        return $this->remaining($note, $this->used($note), $this->refunded($note));
    }

    private function remaining(CreditNote $note, BigInteger $allocated, BigInteger $refunded): BigInteger
    {
        return BigInteger::of($note->total_minor)->minus($allocated)->minus($refunded);
    }

    /** @return array{allocated: string, refunded: string, available: string} */
    public function data(CreditNote $note): array
    {
        $allocated = $this->used($note);
        $refunded  = $this->refunded($note);
        $available = $note->status === 'issued' ? $this->remaining($note, $allocated, $refunded) : BigInteger::zero();

        return [
            'allocated' => InvoiceCalculator::money((string) $allocated, $note->currency_precision),
            'refunded'  => InvoiceCalculator::money((string) $refunded, $note->currency_precision),
            'available' => InvoiceCalculator::money((string) $available, $note->currency_precision),
        ];
    }
}
