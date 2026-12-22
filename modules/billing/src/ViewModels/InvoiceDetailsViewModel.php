<?php

declare(strict_types=1);

namespace Modules\Billing\ViewModels;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\Auth\Models\User;
use Modules\Billing\Enums\InvoiceStatus;
use Modules\Billing\Models\CreditNote;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\InvoiceDelivery;
use Modules\Billing\Models\Payment;
use Modules\Billing\Services\CreditNotePresentation;
use Modules\Billing\Services\InvoiceBalance;
use Modules\Billing\Services\InvoicePresentation;
use Modules\Billing\Services\PaymentGatewayRegistry;
use Modules\Billing\Settings\BillingDeliverySettings;
use Modules\Billing\Settings\BillingSettings;
use Modules\Billing\Support\DeliveryTemplates;
use Modules\Billing\Support\PaymentMethods;

final readonly class InvoiceDetailsViewModel
{
    public function __construct(
        private InvoicePresentation $presentation,
        private InvoiceBalance $balances,
        private InvoiceActivityViewModel $history,
        private CreditNotePresentation $credits,
    ) {}

    /** @return array<string, mixed> */
    public function data(Request $request, Invoice $invoice): array
    {
        $user            = $request->user();
        $status          = $invoice->lifecycle();
        $canSend         = $user->can('send', $invoice);
        $canViewPayments = $user->can('view', new Payment);
        $canUpdate       = $user->can('update', $invoice);

        $common = [
            'invoice'        => $this->presentation->brandedData($invoice),
            'canDownloadPdf' => $user->can('download', $invoice),
            'activities'     => $this->history->data($invoice, $canSend, $canViewPayments),
            'message'        => $request->session()->get('billing_message'),
        ];

        if ($status === InvoiceStatus::Draft) {
            return [
                ...$common,
                'draft'     => true,
                'canUpdate' => $canUpdate,
                'canIssue'  => $user->can('issue', $invoice),
            ];
        }

        $issued     = $status === InvoiceStatus::Issued;
        $settlement = $this->balances->data($invoice);
        $canShare   = $user->can('share', $invoice);
        $credits    = $user->can('view', new CreditNote) ? $this->creditNotes($invoice) : null;

        return [
            ...$common,
            'canUpdate'             => $issued && $canUpdate,
            'canUpdateInternalNote' => $canUpdate,
            'canCreateCredit'       => $issued && $user->can('create', CreditNote::class),
            'credits'               => $credits,
            'canCheckout'           => $issued && $user->can('checkout', $invoice) && app(PaymentGatewayRegistry::class)->checkoutAvailable(),
            'remindersDisabled'     => $invoice->reminders_disabled,
            'canRemind'             => $user->can('remind', $invoice),
            'canShare'              => $issued && $canShare,
            'shareUrl'              => $canShare ? $request->session()->get('billing_share_url') : null,
            'links'                 => $canShare ? $invoice->links()->latest('id')->get(['id', 'label', 'expires_at', 'revoked_at'])->toArray() : null,
            'canSend'               => $issued && $canSend,
            'deliveryConfiguration' => $canSend ? $this->deliveryConfiguration($invoice, $settlement['balance']) : null,
            'deliveries'            => $canSend ? $this->deliveries($invoice) : null,
            'pdfError'              => $request->session()->get('billing_pdf_error'),
            'settlement'            => $settlement,
            'payments'              => $canViewPayments ? $this->payments($invoice, $user) : null,
            'canRecordPayment'      => $settlement['can_receive'] && $user->can('record', [Payment::class, $invoice]),
            'paymentMethods'        => PaymentMethods::options(),
            'today'                 => CarbonImmutable::now(app(BillingSettings::class)->timezone)->format('Y-m-d'),
            'canCancel'             => $issued && $user->can('cancel', $invoice) && $this->canCancel($invoice, $credits),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function creditNotes(Invoice $invoice): array
    {
        return CreditNote::where('invoice_id', $invoice->id)
            ->with(['allocations', 'refunds'])
            ->latest('id')->get()
            ->map(fn (CreditNote $credit) => $this->credits->data($credit))->all();
    }

    /** @param array<int, array<string, mixed>>|null $credits */
    private function canCancel(Invoice $invoice, ?array $credits): bool
    {
        if ($invoice->payments->contains('reversed_at', null) || $invoice->creditAllocations->contains('reversed_at', null)) {
            return false;
        }

        // A user may have cancellation permission without access to credit history.
        return $credits === null
            ? ! CreditNote::where('invoice_id', $invoice->id)->where('status', 'issued')->exists()
            : ! in_array('issued', array_column($credits, 'status'), true);
    }

    /** @return array<int, array<string, mixed>> */
    private function payments(Invoice $invoice, User $user): array
    {
        return $invoice->payments->map(fn (Payment $payment) => [
            ...$this->balances->paymentData($payment),
            'canReverse' => $payment->reversed_at === null && $payment->provider === null && $user->can('reverse', $payment),
        ])->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function deliveries(Invoice $invoice): array
    {
        return InvoiceDelivery::where('invoice_id', $invoice->id)
            ->latest('id')->get(InvoiceDelivery::HISTORY_FIELDS)
            ->map(fn (InvoiceDelivery $delivery) => $delivery->only(InvoiceDelivery::HISTORY_FIELDS))->all();
    }

    /** @return array<string, mixed> */
    private function deliveryConfiguration(Invoice $invoice, string $amountDue): array
    {
        $settings  = app(BillingDeliverySettings::class);
        $templates = $settings->resolvedTemplates()['invoice'];
        $variables = DeliveryTemplates::variables($invoice, link: '{invoice_link}', amountDue: $amountDue);

        return [
            'smsEnabled'   => $settings->sms_enabled,
            'smsProvider'  => $settings->sms_provider,
            'smsMessage'   => DeliveryTemplates::render($templates['sms_message'], $variables),
            'emailSubject' => DeliveryTemplates::render($templates['email_subject'], $variables),
            'emailMessage' => DeliveryTemplates::render($templates['email_message'], $variables),
        ];
    }
}
