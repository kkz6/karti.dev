<?php

declare(strict_types=1);

namespace Modules\Billing\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Actions\CheckInvoiceCheckout;
use Modules\Billing\Jobs\ProcessProviderEvent;
use Modules\Billing\Models\OnlineCheckout;
use Modules\Billing\Models\ProviderEvent;
use Modules\Billing\Services\ReconcileProviderPayment;
use Modules\Frontend\Models\ConsultationBooking;
use Throwable;

class ReconcileOnlinePayments extends Command
{
    protected $signature = 'billing:reconcile-payments';

    protected $description = 'Recover pending verified payments and failed event processing';

    public function handle(CheckInvoiceCheckout $check, ReconcileProviderPayment $payments): int
    {
        $events = $this->reserve(ProviderEvent::whereIn('state', ['pending', 'failed']));
        foreach ($events as $event) {
            try {
                ProcessProviderEvent::dispatch($event->id);
            } catch (Throwable $error) {
                report($error);
            }
        }

        $bookings = $this->reserve(ConsultationBooking::where('status', 'pending')
            ->whereIn('fulfillment_state', ['unverified', 'pending'])
            ->whereNotNull('payment_id')->whereNotNull('expected_amount_minor'));
        foreach ($bookings as $booking) {
            try {
                $payments->handle($booking->payment_id);
            } catch (Throwable $error) {
                report($error);
            }
        }

        $checkouts = $this->reserve(OnlineCheckout::where('state', 'pending')->whereNotNull('session_id'));
        foreach ($checkouts as $checkout) {
            try {
                $check->handle($checkout);
            } catch (Throwable $error) {
                report($error);
            }
        }
        $this->info($checkouts->count().' online checkout payments checked.');

        return self::SUCCESS;
    }

    /**
     * Reserve before remote calls so even a timeout lets the next batch advance.
     * New arrivals join the same queue as overdue retries.
     *
     * @template T of Model
     *
     * @param Builder<T> $query
     *
     * @return Collection<int, T>
     */
    private function reserve(Builder $query): Collection
    {
        return DB::transaction(function () use ($query) {
            $now   = now();
            $batch = (clone $query)
                ->where(fn (Builder $due) => $due->whereNull('next_check_at')->orWhere('next_check_at', '<=', $now))
                ->orderByRaw('COALESCE(next_check_at, created_at)')->orderBy('id')
                ->limit(100)->lockForUpdate()->get();

            if ($batch->isNotEmpty()) {
                // Keep the normal five-minute cadence for fresh payments. Poll abandoned sessions less often.
                $old = $now->copy()->subDay();
                foreach ($batch->groupBy(fn (Model $item) => $item->getAttribute('created_at')?->lt($old) ? 60 : 5) as $minutes => $items) {
                    (clone $query)->whereKey($items->modelKeys())->toBase()
                        ->update(['next_check_at' => $now->copy()->addMinutes((int) $minutes)]);
                }
            }

            return $batch;
        }, 5);
    }
}
