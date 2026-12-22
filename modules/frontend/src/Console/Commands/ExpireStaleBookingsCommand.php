<?php

declare(strict_types=1);

namespace Modules\Frontend\Console\Commands;

use Illuminate\Console\Command;
use Modules\Frontend\Models\ConsultationBooking;

class ExpireStaleBookingsCommand extends Command
{
    protected $signature = 'bookings:expire-stale';

    protected $description = 'Expire pending consultation bookings older than 30 minutes';

    public function handle(): int
    {
        $expired = ConsultationBooking::pending()
            ->whereNull('paid_at')
            ->whereIn('fulfillment_state', ['unverified', 'pending'])
            ->where('created_at', '<', now()->subMinutes(30))
            ->update(['status' => 'expired']);

        $this->info("Expired {$expired} stale bookings.");

        return self::SUCCESS;
    }
}
