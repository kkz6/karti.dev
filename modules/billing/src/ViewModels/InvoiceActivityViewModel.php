<?php

declare(strict_types=1);

namespace Modules\Billing\ViewModels;

use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\InvoiceActivity;

final class InvoiceActivityViewModel
{
    /** @return list<array{id: int, event: string, description: string, actor: string, at: string}> */
    public function data(Invoice $invoice, bool $canSend, bool $canViewPayments): array
    {
        return $invoice->activities()
            ->when(! $canSend, fn ($query) => $query->whereNotIn('event', [
                'email_queued', 'email_accepted', 'sms_queued', 'sms_accepted',
            ]))
            ->when(! $canViewPayments, fn ($query) => $query->whereNotIn('event', [
                'payment_recorded', 'payment_reversed', 'payment_currency_corrected',
            ]))
            ->get(['id', 'event', 'description', 'actor_name', 'created_at'])
            ->map(fn (InvoiceActivity $activity) => [
                'id'          => $activity->id,
                'event'       => $activity->event,
                'description' => $activity->description,
                'actor'       => $activity->actor_name,
                'at'          => $activity->created_at->toIso8601String(),
            ])->values()->all();
    }
}
