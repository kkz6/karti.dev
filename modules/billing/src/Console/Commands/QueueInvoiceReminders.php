<?php

declare(strict_types=1);

namespace Modules\Billing\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Modules\Billing\Enums\InvoiceStatus;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Services\InvoiceBalance;
use Modules\Billing\Services\InvoiceNotifications;
use Modules\Billing\Settings\BillingAutomationSettings;
use Modules\Billing\Settings\BillingSettings;

class QueueInvoiceReminders extends Command
{
    protected $signature='billing:reminders';

    protected $description='Queue one due-date reminder per configured offset and invoice';

    public function handle(InvoiceBalance $balances, InvoiceNotifications $notifications): int
    {
        $settings=app(BillingAutomationSettings::class);
        if (! $settings->reminders_enabled) {
            $this->info('Invoice reminders are disabled.');

            return self::SUCCESS;
        }
        $today   =CarbonImmutable::now(app(BillingSettings::class)->timezone)->startOfDay();
        $count   =0;
        $offsets = [];
        foreach ($settings->reminder_offsets as $days) {
            $offsets[$today->subDays($days)->toDateString()] = $days;
        }

        Invoice::where('status', InvoiceStatus::Issued->value)
            ->where('reminders_disabled', false)
            ->whereIn('due_date', array_keys($offsets))
            ->with(['payments', 'creditAllocations.creditNote'])
            ->chunkById(100, function (Collection $invoices) use ($offsets, $balances, $notifications, &$count): void {
                foreach ($invoices as $invoice) {
                    if (! $balances->data($invoice)['can_receive']) {
                        continue;
                    }
                    $days = $offsets[$invoice->due_date->toDateString()];
                    $key  ='reminder:'.$invoice->id.':'.$invoice->due_date->format('Y-m-d').':'.$days;
                    $count += $notifications->queue($invoice, $days > 0 ? 'overdue' : 'due', $key);
                }
            });
        $this->info($count.' invoice reminders queued.');

        return self::SUCCESS;
    }
}
