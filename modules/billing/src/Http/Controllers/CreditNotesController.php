<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Billing\Actions\ManageCreditNotes;
use Modules\Billing\Actions\UpdateCreditNote;
use Modules\Billing\Http\Requests\UpdateCreditNoteRequest;
use Modules\Billing\Models\CreditAllocation;
use Modules\Billing\Models\CreditNote;
use Modules\Billing\Models\CreditRefund;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\PaymentMethod;
use Modules\Billing\Services\CreditNotePdf;
use Modules\Billing\Support\PaymentMethods;
use Modules\Billing\Tables\CreditNotes;
use Modules\Billing\ViewModels\CreditNoteDetailsViewModel;
use Modules\Shared\Http\Controllers\BaseController;

class CreditNotesController extends BaseController
{
    public function pdf(Request $request, CreditNote $creditNote)
    {
        $this->authorize('view', $creditNote);
        $invoice = Invoice::findOrFail($creditNote->invoice_id);
        $this->authorize('view', $invoice);
        $this->authorize('download', $invoice);
        try {
            $doc=app(CreditNotePdf::class)->document($creditNote);
        } catch (\Throwable $e) {
            report($e);

            return to_route('admin.credit-notes.show', $creditNote)->with('billing_message', 'Credit PDF is temporarily unavailable.');
        }

        return response($doc['bytes'], 200, ['Content-Type'=>'application/pdf', 'Content-Disposition'=>'attachment; filename="'.$doc['name'].'"', 'Cache-Control'=>'private, no-store', 'X-Content-Type-Options'=>'nosniff']);
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', CreditNote::class);
        $this->authorize('view', new Invoice);

        return Inertia::render('billing::credits/index', ['table'=>CreditNotes::make()->setRequest($request), 'canViewInvoices'=>$request->user()->can('viewAny', Invoice::class)]);
    }

    public function store(Request $request, Invoice $invoice, ManageCreditNotes $action)
    {
        $this->authorize('view', $invoice);
        $this->authorize('create', CreditNote::class);
        $data  =$request->validate(['request_key'=>['required', 'uuid'], 'amount'=>['required', 'string', 'max:24', 'regex:/^\d+(?:\.\d{1,4})?$/'], 'credit_date'=>['required', 'date_format:Y-m-d'], 'reason'=>['required', 'string', 'min:3', 'max:2000']]);
        $credit=$action->create($invoice, $data, $request->user());

        return to_route('admin.credit-notes.show', $credit)->with('billing_message', 'Credit note draft created. Review and issue before allocating or refunding.');
    }

    public function show(Request $request, CreditNote $creditNote, CreditNoteDetailsViewModel $details): Response
    {
        $this->authorize('view', $creditNote);
        $source = Invoice::findOrFail($creditNote->invoice_id);
        $this->authorize('view', $source);

        return Inertia::render('billing::credits/show', $details->data($request, $creditNote, $source));
    }

    public function update(UpdateCreditNoteRequest $request, CreditNote $creditNote, UpdateCreditNote $action): RedirectResponse
    {
        $action->handle(
            note: $creditNote,
            version: (int) $request->validated('version'),
            reason: $request->validated('reason'),
        );

        return back()->with('billing_message', 'Draft credit reason updated.');
    }

    public function issue(Request $request, CreditNote $creditNote, ManageCreditNotes $action)
    {
        $this->authorize('issue', $creditNote);
        $data=$request->validate(['version'=>['required', 'integer', 'min:1'], 'review_token'=>['required', 'string', 'size:64']]);
        $action->issue($creditNote, $data, $request->user());

        return back()->with('billing_message', 'Credit note issued. Its number and original billing identity are preserved.');
    }

    public function allocate(Request $request, CreditNote $creditNote, ManageCreditNotes $action)
    {
        $this->authorize('allocate', $creditNote);
        $data   =$request->validate(['invoice_id'=>['required', 'integer', 'exists:billing_invoices,id'], 'amount'=>['required', 'string', 'max:24', 'regex:/^\d+(?:\.\d{1,4})?$/'], 'request_key'=>['required', 'uuid']]);
        $invoice=Invoice::findOrFail($data['invoice_id']);
        $this->authorize('view', $invoice);
        $action->allocate($creditNote, $invoice, $data, $request->user());

        return back()->with('billing_message', 'Credit allocated to the invoice.');
    }

    public function reverseAllocation(Request $request, CreditNote $creditNote, CreditAllocation $allocation, ManageCreditNotes $action)
    {
        $this->authorize('reverse allocation', $creditNote);
        abort_unless($allocation->credit_note_id === $creditNote->id, 404);
        $data=$request->validate(['reason'=>['required', 'string', 'min:3', 'max:2000']]);
        $action->reverseAllocation($allocation, $data['reason'], $request->user());

        return back()->with('billing_message', 'Allocation reversed. Credit availability and invoice balance are restored.');
    }

    public function refund(Request $request, CreditNote $creditNote, ManageCreditNotes $action)
    {
        $this->authorize('refund', $creditNote);
        $data                =$request->validate(['amount'=>['required', 'string', 'max:24', 'regex:/^\d+(?:\.\d{1,4})?$/'], 'refund_date'=>['required', 'date_format:Y-m-d'], 'method'=>['required', Rule::in(array_column(PaymentMethods::options(false), 'value'))], 'reference'=>['nullable', 'string', 'max:255'], 'reason'=>['required', 'string', 'min:3', 'max:2000'], 'request_key'=>['required', 'uuid']]);
        $data['method_label']=PaymentMethod::where('code', $data['method'])->firstOrFail()->name;
        $action->refund($creditNote, $data, $request->user());

        return back()->with('billing_message', 'Refund already made was recorded. No external provider refund was initiated.');
    }

    public function reverseRefund(Request $request, CreditNote $creditNote, CreditRefund $refund, ManageCreditNotes $action)
    {
        $this->authorize('refund', $creditNote);
        abort_unless($refund->credit_note_id === $creditNote->id, 404);
        $data=$request->validate(['reason'=>['required', 'string', 'min:3', 'max:2000']]);
        $action->reverseRefund($refund, $data['reason'], $request->user());

        return back()->with('billing_message', 'Refund record reversed.');
    }

    public function cancel(Request $request, CreditNote $creditNote, ManageCreditNotes $action)
    {
        $this->authorize('cancel', $creditNote);
        $data=$request->validate(['reason'=>['required', 'string', 'min:3', 'max:2000']]);
        $action->cancel($creditNote, $data['reason'], $request->user());

        return back()->with('billing_message', 'Credit cancelled; its number and history remain.');
    }
}
