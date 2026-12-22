<?php

declare(strict_types=1);

namespace Modules\Billing\Enums;

use Brick\Math\BigInteger;

enum SettlementState: string
{
    case Unpaid  = 'unpaid';
    case Partial = 'partial';
    case Paid    = 'paid';
    case Settled = 'settled';

    public static function forAmounts(BigInteger $paid, BigInteger $credited, BigInteger $remaining): self
    {
        return match (true) {
            $remaining->isZero() && $credited->isPositive() => self::Settled,
            $remaining->isZero()                            => self::Paid,
            $paid->isZero() && $credited->isZero()          => self::Unpaid,
            default                                         => self::Partial,
        };
    }
}
