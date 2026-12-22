<?php

declare(strict_types=1);

namespace Modules\Billing\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Billing\Models\ProviderEvent;
use Modules\Billing\Services\ReconcileProviderPayment;

class ProcessProviderEvent implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return (string) $this->eventId;
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function __construct(public int $eventId) {}

    public function handle(): void
    {
        $event = ProviderEvent::findOrFail($this->eventId);
        if (! in_array($event->state, ['pending', 'failed'], true)) {
            return;
        }
        if ($event->event_type !== 'payment.succeeded') {
            $event->update(['state'=>str_starts_with($event->event_type, 'refund.') ? 'needs_review' : 'ignored', 'processed_at'=>now()]);

            return;
        }
        $payload = $event->payload['data'] ?? [];
        $id      = $payload['payment_id'] ?? null;
        if (! is_string($id) || $id === '') {
            $event->update(['state'=>'needs_review', 'error'=>'Payment identity is missing.']);

            return;
        }
        $state = app(ReconcileProviderPayment::class)->handle(
            paymentId: $id,
            provider: $event->provider,
            checkoutId: is_string($payload['checkout_id'] ?? null) ? $payload['checkout_id'] : null,
        );
        ProviderEvent::whereKey($event->id)->whereIn('state', ['pending', 'failed'])->update([
            'state'        => $state === 'unmatched' ? 'ignored' : $state,
            'processed_at' => $state === 'pending' ? null : now(),
            'error'        => null,
        ]);
    }

    public function failed(?\Throwable $e): void
    {
        ProviderEvent::whereKey($this->eventId)->whereIn('state', ['pending', 'failed'])->update(['state'=>'failed', 'error'=>'Provider reconciliation failed. Retry from reconciliation tools after checking configuration.']);
    }
}
