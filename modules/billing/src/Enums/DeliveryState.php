<?php

declare(strict_types=1);

namespace Modules\Billing\Enums;

enum DeliveryState: string
{
    case Queued    = 'queued';
    case Sending   = 'sending';
    case Sent      = 'sent';
    case Failed    = 'failed';
    case Uncertain = 'uncertain';
    case Skipped   = 'skipped';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Queued, self::Sending => false,
            self::Sent, self::Failed, self::Uncertain, self::Skipped => true,
        };
    }
}
