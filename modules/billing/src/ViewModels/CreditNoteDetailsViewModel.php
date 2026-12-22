<?php

declare(strict_types=1);

namespace Modules\Billing\ViewModels;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Actions\ManageCreditNotes;
use Modules\Billing\Enums\InvoiceStatus;
use Modules\Billing\Models\CreditAllocation;
use Modules\Billing\Models\CreditNote;
use Modules\Billing\Models\CreditRefund;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Services\CreditNotePresentation;
use Modules\Billing\Services\InvoiceBalance;
use Modules\Billing\Services\InvoiceCalculator;
use Modules\Billing\Settings\BillingSettings;
use Modules\Billing\Support\PaymentMethods;

final readonly class CreditNoteDetailsViewModel
{
    public function __construct(
        private ManageCreditNotes $credits,
        private CreditNotePresentation $presentation,
        private InvoiceBalance $balances,
    ) {}

    /** @return array<string, mixed> */
    public function data(Request $request, CreditNote $note, Invoice $source): array
    {
        $review = null;
        $error  = null;
        if ($note->status === 'draft') {
            try {
                $review = $this->credits->review($note, $source);
            } catch (ValidationException $exception) {
                $error = collect($exception->errors())->flatten()->first();
            }
        }

        $note->loadMissing(['allocations', 'refunds']);
        $credit = $this->presentation->data($note);
        if ($review) {
            $credit['subtotal'] = InvoiceCalculator::money((string) $review['allocation']['subtotal_minor'], $note->currency_precision);
            $credit['taxes']    = array_map(fn (array $tax) => [
                'name'       => $tax['name'],
                'percentage' => $tax['percentage'],
                'amount'     => InvoiceCalculator::money((string) $tax['amount_minor'], $note->currency_precision),
            ], $review['allocation']['taxes']);
        }

        $permissions = [];
        foreach (['update', 'issue', 'allocate', 'reverse allocation', 'refund', 'cancel'] as $ability) {
            $permissions[$ability] = $request->user()->can($ability, $note);
        }

        return [
            'credit'      => $credit,
            'reviewToken' => $review['token'] ?? null,
            'reviewError' => $error,
            'invoices'    => $this->payableInvoices($note),
            'allocations' => $this->allocations($note),
            'refunds'     => $this->refunds($note),
            'methods'     => PaymentMethods::options(),
            'can'         => $permissions,
            'today'       => now(app(BillingSettings::class)->timezone)->format('Y-m-d'),
            'message'     => $request->session()->get('billing_message'),
        ];
    }

    /** @return list<array{id: int, number: string|null, balance: string}> */
    private function payableInvoices(CreditNote $note): array
    {
        $invoices = Invoice::where('customer_id', $note->customer_id)
            ->where('currency', $note->currency)
            ->where('status', InvoiceStatus::Issued)
            ->with([
                'payments:id,invoice_id,amount_minor,reversed_at',
                'creditAllocations:id,invoice_id,credit_note_id,amount_minor,reversed_at',
                'creditAllocations.creditNote:id,status',
            ])->get(['id', 'formatted_number', 'status', 'currency_precision', 'due_date', 'total_minor']);

        $options = [];
        foreach ($invoices as $invoice) {
            $balance = $this->balances->data($invoice);
            if ($balance['can_receive']) {
                $options[] = ['id' => $invoice->id, 'number' => $invoice->formatted_number, 'balance' => $balance['balance']];
            }
        }

        return $options;
    }

    /** @return list<array<string, mixed>> */
    private function allocations(CreditNote $note): array
    {
        return $note->allocations->sortByDesc('id')->values()->map(fn (CreditAllocation $allocation) => [
            'id'              => $allocation->id,
            'invoice_id'      => $allocation->invoice_id,
            'amount'          => InvoiceCalculator::money((string) $allocation->amount_minor, $note->currency_precision),
            'reversed_at'     => $allocation->reversed_at?->toIso8601String(),
            'reversal_reason' => $allocation->reversal_reason,
            'actor'           => $allocation->actor_name,
        ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function refunds(CreditNote $note): array
    {
        return $note->refunds->sortByDesc('id')->values()->map(fn (CreditRefund $refund) => [
            'id'              => $refund->id,
            'amount'          => InvoiceCalculator::money((string) $refund->amount_minor, $note->currency_precision),
            'refund_date'     => $refund->refund_date->format('Y-m-d'),
            'method'          => $refund->method_label,
            'reference'       => $refund->reference,
            'reason'          => $refund->reason,
            'reversed_at'     => $refund->reversed_at?->toIso8601String(),
            'reversal_reason' => $refund->reversal_reason,
            'actor'           => $refund->actor_name,
        ])->all();
    }
}
