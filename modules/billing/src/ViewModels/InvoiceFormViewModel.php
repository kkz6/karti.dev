<?php

declare(strict_types=1);

namespace Modules\Billing\ViewModels;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\Billing\Enums\InvoiceStatus;
use Modules\Billing\Models\Customer;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Payment;
use Modules\Billing\Models\TaxRate;
use Modules\Billing\Services\InvoicePresentation;
use Modules\Billing\Settings\BillingSettings;
use Modules\Billing\Support\Currencies;

final readonly class InvoiceFormViewModel
{
    private const CUSTOMER_FIELDS = ['id', 'display_name', 'default_currency', 'archived_at'];

    public function __construct(
        private InvoicePresentation $presentation,
        private InvoiceActivityViewModel $history,
    ) {}

    /** @return array<string, mixed> */
    public function data(Request $request, ?Invoice $invoice, ?Customer $lockedCustomer): array
    {
        $user    = $request->user();
        $subject = $invoice ?? new Invoice;
        $canSend = $user->can('send', $subject);
        $draft   = $invoice ? $this->presentation->brandedData($invoice) : null;
        $locked  = $lockedCustomer?->only(self::CUSTOMER_FIELDS);

        return [
            'lockedCustomer'   => $locked,
            'invoice'          => $draft,
            'customers'        => $locked ? [$locked] : $this->customers($invoice),
            'currencies'       => Currencies::options(),
            'taxRates'         => TaxRate::whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'percentage', 'archived_at']),
            'defaults'         => $this->defaults($draft, $lockedCustomer),
            'canDownloadPdf'   => $invoice && $user->can('download', $invoice),
            'pdfError'         => $request->session()->get('billing_pdf_error'),
            'readOnly'         => false,
            'canUpdate'        => $invoice && $user->can('update', $invoice) && $invoice->lifecycle() === InvoiceStatus::Draft,
            'canIssue'         => $user->can('issue', $subject) && (! $invoice || $invoice->lifecycle() === InvoiceStatus::Draft),
            'canSend'          => $canSend,
            'canRecordPayment' => $user->can('record', [Payment::class, $subject]),
            'hasPayments'      => $invoice?->payments()->exists() ?? false,
            'activities'       => $invoice ? $this->history->data($invoice, $canSend, $user->can('view', new Payment)) : [],
            'message'          => $request->session()->get('billing_message'),
        ];
    }

    /** @return array<int, Customer> */
    private function customers(?Invoice $invoice): array
    {
        $customers = Customer::whereNull('archived_at')->orderBy('display_name')->limit(30)->get(self::CUSTOMER_FIELDS);
        if ($invoice && ! $customers->contains('id', $invoice->customer_id)) {
            $customers->push($invoice->customer()->firstOrFail(self::CUSTOMER_FIELDS));
        }

        return $customers->all();
    }

    /**
     * @param array<string, mixed>|null $draft
     *
     * @return array<string, mixed>
     */
    private function defaults(?array $draft, ?Customer $customer): array
    {
        if ($draft !== null) {
            return [
                'currency'             => $draft['currency'],
                'invoice_date'         => $draft['invoice_date'],
                'due_date'             => $draft['due_date'] ?? '',
                'terms'                => $draft['terms'] ?? '',
                'payment_instructions' => $draft['payment_instructions'] ?? '',
            ];
        }

        $settings = app(BillingSettings::class);
        $today    = CarbonImmutable::now($settings->timezone)->startOfDay();

        return [
            'currency'             => $customer?->default_currency ?: $settings->default_currency,
            'invoice_date'         => $today->format('Y-m-d'),
            'due_date'             => $today->addDays($settings->due_days)->format('Y-m-d'),
            'terms'                => $settings->default_terms,
            'payment_instructions' => $settings->payment_instructions,
        ];
    }
}
