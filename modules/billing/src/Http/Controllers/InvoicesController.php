<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Billing\Actions\CancelInvoice;
use Modules\Billing\Actions\IssueInvoice;
use Modules\Billing\Actions\ReviseInvoice;
use Modules\Billing\Actions\SaveInvoiceDraft;
use Modules\Billing\Actions\ValidateDraftReferences;
use Modules\Billing\Enums\InvoiceStatus;
use Modules\Billing\Http\Requests\CancelInvoiceRequest;
use Modules\Billing\Http\Requests\IssueInvoiceRequest;
use Modules\Billing\Http\Requests\SaveInvoiceRequest;
use Modules\Billing\Models\Customer;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Payment;
use Modules\Billing\Services\BillingDashboard;
use Modules\Billing\Services\InvoiceCalculator;
use Modules\Billing\Services\InvoiceIssueReview;
use Modules\Billing\Services\InvoicePresentation;
use Modules\Billing\Tables\Invoices;
use Modules\Billing\ViewModels\InvoiceDetailsViewModel;
use Modules\Billing\ViewModels\InvoiceFormViewModel;
use Modules\Shared\Http\Controllers\BaseController;

class InvoicesController extends BaseController
{
    public function __construct(
        private readonly InvoiceDetailsViewModel $details,
        private readonly InvoiceFormViewModel $editor,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $this->authorize('viewAny', Invoice::class);
        $request->validate(['search' => ['nullable', 'string', 'max:255'], 'invoice'=>['nullable', 'integer', 'exists:billing_invoices,id'], 'edit'=>['nullable', 'integer', 'exists:billing_invoices,id']]);
        $editing=$request->filled('edit') ? Invoice::findOrFail($request->integer('edit')) : null;
        if ($editing) {
            $this->authorize('update', $editing);
            if ($editing->lifecycle() === InvoiceStatus::Cancelled) {
                return to_route('admin.invoices.index', \Illuminate\Support\Arr::except($request->query(), ['edit', 'compose']));
            }
        }
        $selected=! $editing && $request->filled('invoice') ? Invoice::findOrFail($request->integer('invoice')) : null;
        if ($selected) {
            $this->authorize('view', $selected);
        }

        return Inertia::render('billing::invoices/index', [
            'summary'         => fn () => app(BillingDashboard::class)->get(includeDrafts: true),
            'table'           => Invoices::make()->setRequest($request),
            'canCreate'       => $request->user()->can('create', Invoice::class),
            'openComposer'    => $request->boolean('compose'),
            'editInvoiceId'   => $editing?->id,
            'selectedInvoice' => fn () => $selected ? $this->details->data($request, $selected) : null,
        ]);
    }

    public function create(Request $request): Response|JsonResponse|RedirectResponse
    {
        $this->authorize('create', Invoice::class);

        if (! $request->expectsJson()) {
            return to_route('admin.invoices.index', ['compose'=>1]);
        }

        return $this->form($request);
    }

    public function createForCustomer(Request $request, Customer $customer): Response|JsonResponse
    {
        $this->authorize('view', $customer);
        $this->authorize('create', Invoice::class);
        abort_if($customer->archived_at !== null, 409, 'Restore this customer before creating an invoice.');

        return $this->form($request, lockedCustomer: $customer);
    }

    public function editForCustomer(Request $request, Customer $customer, Invoice $invoice): Response|JsonResponse
    {
        $this->authorize('view', $customer);
        $this->authorize('update', $invoice);
        abort_unless((int) $invoice->customer_id === (int) $customer->id && in_array($invoice->lifecycle(), [InvoiceStatus::Draft, InvoiceStatus::Issued], true), 404);

        return $this->form($request, $invoice, lockedCustomer: $customer);
    }

    public function storeForCustomer(SaveInvoiceRequest $request, Customer $customer, SaveInvoiceDraft $action): Response|JsonResponse
    {
        $invoice = $action->handle($request->validated());

        return $this->form($request, $invoice, lockedCustomer: $customer);
    }

    public function updateForCustomer(SaveInvoiceRequest $request, Customer $customer, Invoice $invoice, SaveInvoiceDraft $action): Response|JsonResponse
    {
        abort_unless((int) $invoice->customer_id === (int) $customer->id, 404);
        $invoice = $this->saveChanges($request, $invoice, $action);

        return $this->form($request, $invoice, lockedCustomer: $customer);
    }

    public function show(Request $request, Invoice $invoice): Response|JsonResponse
    {
        $this->authorize('view', $invoice);

        $data = $this->details->data($request, $invoice);
        if ($request->expectsJson()) {
            return response()->json($data)->header('Cache-Control', 'private, no-store');
        }

        $data['pdfError'] = $request->session()->get('billing_pdf_error');

        return Inertia::render('billing::invoices/show', $data);
    }

    public function edit(Request $request, Invoice $invoice): Response|JsonResponse|RedirectResponse
    {
        $this->authorize('update', $invoice);
        abort_if($invoice->lifecycle() === InvoiceStatus::Cancelled, 409, 'Cancelled invoices cannot be edited.');

        if ($request->expectsJson()) {
            return $this->form($request, $invoice);
        }
        if ($request->user()->can('viewAny', Invoice::class)) {
            return to_route('admin.invoices.index', ['edit'=>$invoice->id]);
        }

        return Inertia::render('billing::invoices/editor', ['invoiceId'=>$invoice->id]);
    }

    public function customerOptions(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('create', Invoice::class) || $request->user()->can('viewAny', Invoice::class), 403);
        $data  = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $query = Customer::whereNull('archived_at');
        if ($search = $data['search'] ?? '') {
            $query->whereRaw("display_name LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%']);
        }

        return response()->json(['customers' => $query->orderBy('display_name')->limit(30)->get(['id', 'display_name', 'default_currency', 'archived_at'])]);
    }

    public function preview(SaveInvoiceRequest $request, InvoiceCalculator $calculator, ValidateDraftReferences $references, ?Invoice $invoice = null): JsonResponse
    {
        $data = $request->validated();
        $references->check($data, $invoice, false, $invoice?->lifecycle() === InvoiceStatus::Issued);

        return response()->json($calculator->calculate($data));
    }

    public function store(SaveInvoiceRequest $request, SaveInvoiceDraft $action): RedirectResponse|JsonResponse
    {
        $invoice = $action->handle($request->validated());

        if ($request->expectsJson()) {
            return $this->form($request, $invoice);
        }

        return to_route('admin.invoices.edit', $invoice)->with('billing_message', 'Invoice draft saved.');
    }

    public function update(SaveInvoiceRequest $request, Invoice $invoice, SaveInvoiceDraft $action): RedirectResponse|JsonResponse
    {
        $invoice = $this->saveChanges($request, $invoice, $action);

        if ($request->expectsJson()) {
            return $this->form($request, $invoice->fresh());
        }

        return to_route('admin.invoices.edit', $invoice)->with('billing_message', 'Invoice draft updated.');
    }

    private function saveChanges(SaveInvoiceRequest $request, Invoice $invoice, SaveInvoiceDraft $action): Invoice
    {
        return $invoice->lifecycle() === InvoiceStatus::Issued
            ? app(ReviseInvoice::class)->handle($request->validated(), $invoice)
            : $action->handle($request->validated(), $invoice);
    }

    public function issueReview(Request $request, Invoice $invoice): Response|RedirectResponse|JsonResponse
    {
        $this->authorize('issue', $invoice);
        if ($invoice->lifecycle() !== InvoiceStatus::Draft) {
            return to_route('admin.invoices.show', $invoice);
        }
        $request->validate(['refresh_seller' => ['sometimes', 'boolean'], 'refresh_customer' => ['sometimes', 'boolean']]);
        $refreshSeller   = $request->boolean('refresh_seller', true);
        $refreshCustomer = $request->boolean('refresh_customer', false);
        $review          = app(InvoiceIssueReview::class)->prepare($invoice, $refreshSeller, $refreshCustomer);
        unset($review['logo']);

        $data = [
            'review'           => $review,
            'refreshSeller'    => $refreshSeller,
            'refreshCustomer'  => $refreshCustomer,
            'canSend'          => $request->user()->can('send', $invoice),
            'canRecordPayment' => $request->user()->can('record', [Payment::class, $invoice]),
        ];

        return $request->expectsJson() ? response()->json($data) : Inertia::render('billing::invoices/issue-review', $data);
    }

    public function issue(IssueInvoiceRequest $request, Invoice $invoice, IssueInvoice $action): RedirectResponse|JsonResponse
    {
        $issued = $action->handle($invoice, $request->validated(), $request->user());

        if ($request->expectsJson()) {
            return response()->json(['invoice'=>app(InvoicePresentation::class)->brandedData($issued), 'url'=>route('admin.invoices.show', $issued)]);
        }

        return to_route('admin.invoices.show', $issued)->with('billing_message', 'Invoice '.$issued->formatted_number.' issued.');
    }

    public function cancel(CancelInvoiceRequest $request, Invoice $invoice, CancelInvoice $action): RedirectResponse
    {
        $cancelled = $action->handle($invoice, $request->validated(), $request->user());

        return to_route('admin.invoices.show', $cancelled)->with('billing_message', 'Invoice cancelled. Its number and history are preserved.');
    }

    private function form(Request $request, ?Invoice $invoice = null, ?Customer $lockedCustomer = null): Response|JsonResponse
    {
        $data = $this->editor->data($request, $invoice, $lockedCustomer);

        return $request->expectsJson() ? response()->json($data) : Inertia::render('billing::invoices/form', $data);
    }
}
