<?php

declare(strict_types=1);

namespace Modules\Billing\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Models\User;
use Modules\Billing\Enums\InvoiceStatus;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Payment;
use Modules\Billing\Settings\BillingSettings;

class ReversePayment
{
    public function handle(Payment $payment, array $input, User $actor): Payment
    {
        return DB::transaction(function () use ($payment, $input, $actor) {
            if ($payment->provider !== null) {
                throw ValidationException::withMessages(['reason' => 'Use the credit and refund workflow for a provider payment. A ledger reversal does not refund the provider charge.']);
            }
            $invoice = Invoice::lockForPayment($payment->invoice_id);
            $locked  = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->reversed_at) {
                return $locked;
            }
            abort_unless($invoice->lifecycle() === InvoiceStatus::Issued, 409, 'Only payments on issued invoices can be reversed.');
            if ($invoice->version !== (int) $input['version']) {
                throw ValidationException::withMessages(['version' => 'The invoice changed. Reload it before reversing a payment.']);
            }
            $locked->forceFill(['reversed_at' => now(), 'reversal_date' => now(app(BillingSettings::class)->timezone)->format('Y-m-d'), 'reversed_by' => $actor->id, 'reversed_by_name' => $actor->name, 'reversal_reason' => $input['reason']])->save();
            $invoice->version++;
            $invoice->save();
            $invoice->recordActivity('payment_reversed', 'Payment #'.$locked->id.' reversed: '.$input['reason'], $actor);

            return $locked;
        }, 5);
    }
}
