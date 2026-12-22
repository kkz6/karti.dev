<?php

declare(strict_types=1);

namespace Modules\Billing\Enums;

enum InvoiceStatus: string
{
    case Draft     = 'draft';
    case Issued    = 'issued';
    case Cancelled = 'cancelled';
}
