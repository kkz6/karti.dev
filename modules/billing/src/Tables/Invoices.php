<?php

declare(strict_types=1);

namespace Modules\Billing\Tables;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Modules\Billing\Enums\InvoiceStatus;
use Modules\Billing\Enums\SettlementState;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Payment;
use Modules\Billing\Services\InvoiceBalance;
use Modules\Billing\Services\InvoiceCalculator;
use Modules\Billing\Support\Currencies;
use Modules\Table\Action;
use Modules\Table\Columns;
use Modules\Table\Enums\SortDirection;
use Modules\Table\Filters;
use Modules\Table\Tab;
use Modules\Table\Table;
use WeakMap;

class Invoices extends Table
{
    protected ?string $defaultSort = '-created_at';

    public function resource(): Builder|string
    {
        Gate::authorize('viewAny', Invoice::class);

        return Invoice::query()->with(['customer', 'payments:id,invoice_id,amount_minor,reversed_at', 'creditAllocations:id,invoice_id,credit_note_id,amount_minor,reversed_at', 'creditAllocations.creditNote:id,status']);
    }

    public function columns(): array
    {
        // Balance, label and badge colour share one calculation per invoice in this table.
        $balances   = app(InvoiceBalance::class);
        $rows       = new WeakMap;
        $settlement = static fn (Invoice $invoice): array => $rows[$invoice] ??= $balances->data($invoice);

        return [
            Columns\TextColumn::make('id', 'ID', toggleable: false)->sortable(),
            Columns\TextColumn::make('formatted_number', 'Invoice', toggleable: false)->mapAs(fn ($number, Invoice $invoice) => $number ?: 'Draft #'.$invoice->id)->url(fn (Invoice $invoice) => Gate::allows('view', $invoice) ? route('admin.invoices.index', ['invoice'=>$invoice->id]) : null)->searchable()->sortable(),
            Columns\TextColumn::make('customer_name', 'Customer')->searchable()->url(fn (Invoice $invoice) => $invoice->customer && Gate::allows('view', $invoice->customer) ? route('admin.customers.show', $invoice->customer_id) : null),
            Columns\DateColumn::make('invoice_date', 'Invoice date')->sortable(), Columns\DateColumn::make('due_date', 'Due date')->sortable(),
            Columns\DateColumn::make('created_at', 'Created')->hidden()->sortable()->sortUsing(fn (Builder $query, SortDirection $direction) => $query->orderBy('created_at', $direction->value)->orderBy('id', $direction->value)),
            Columns\TextColumn::make('currency', 'Currency'),
            Columns\TextColumn::make('total_minor', 'Total')->rightAligned()->cellClass('tabular-nums')->mapAs(fn ($minor, Invoice $invoice) => InvoiceCalculator::money((string) $minor, $invoice->currency_precision))->sortable(),
            Columns\TextColumn::make('balance', 'Balance')
                ->rightAligned()
                ->cellClass('tabular-nums')
                ->mapAs(fn ($value, Invoice $invoice) => $invoice->lifecycle() === InvoiceStatus::Issued ? $settlement($invoice)['balance'] : '—'),
            Columns\BadgeColumn::make('settlement', 'Settlement')
                ->variant(function ($value, Invoice $invoice) use ($settlement) {
                    $state = $settlement($invoice);

                    return match (true) {
                        $invoice->lifecycle() === InvoiceStatus::Cancelled, $state['overdue']                              => 'destructive',
                        in_array($state['state'], [SettlementState::Paid->value, SettlementState::Settled->value], true)   => 'success',
                        in_array($state['state'], [SettlementState::Partial->value, SettlementState::Unpaid->value], true) => 'warning',
                        default                                                                                            => 'muted',
                    };
                })
                ->mapAs(fn ($value, Invoice $invoice) => ucfirst($settlement($invoice)['state'])),
            Columns\BadgeColumn::make('status', 'Status')
                ->variant([InvoiceStatus::Draft->value => 'muted', InvoiceStatus::Issued->value => 'info', InvoiceStatus::Cancelled->value => 'destructive'])
                ->mapAs(fn ($status) => ucfirst($status)),
            Columns\ActionColumn::new(asDropdown: true),
        ];
    }

    public function filters(): array
    {
        return [Filters\SetFilter::make('status', 'Status')->options(['draft' => 'Draft', 'issued' => 'Issued', 'cancelled' => 'Cancelled']), Filters\SetFilter::make('currency', 'Currency')->options(Currencies::codes()), Filters\DateFilter::make('invoice_date', 'Invoice date')];
    }

    public function quickFilters(): array
    {
        return ['currency'];
    }

    public function quickFilterLabels(): array
    {
        return ['currency'=>'All currencies'];
    }

    public function tabs(): array
    {
        return [
            Tab::make('all', 'All')->filters(['status'=>null])->icon('layout-grid'),
            Tab::make('draft', 'Drafts')->filters(['status'=>'draft'])->icon('file-pen-line'),
            Tab::make('issued', 'Issued')->filters(['status'=>'issued'])->icon('circle-check')->tone('info'),
            Tab::make('cancelled', 'Cancelled')->filters(['status'=>'cancelled'])->icon('circle-x')->tone('destructive'),
        ];
    }

    protected function tabCounts(Builder $query): array
    {
        $counts = $query->toBase()->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');

        return [
            'all'       => (int) $counts->sum(),
            'draft'     => (int) $counts->get(InvoiceStatus::Draft->value, 0),
            'issued'    => (int) $counts->get(InvoiceStatus::Issued->value, 0),
            'cancelled' => (int) $counts->get(InvoiceStatus::Cancelled->value, 0),
        ];
    }

    public function actions(): array
    {
        Gate::authorize('viewAny', Invoice::class);

        return [
            Action::make('Preview', id: 'invoice-preview', authorize: fn () => Gate::allows('view', new Invoice), hidden: fn (Invoice $invoice) => Gate::denies('view', $invoice), icon: 'eye'),
            Action::make('Full details', id: 'invoice-details', authorize: fn () => Gate::allows('view', new Invoice), hidden: fn (Invoice $invoice) => Gate::denies('view', $invoice), icon: 'arrow-right'),
            Action::make('Download PDF', id: 'invoice-pdf', authorize: fn () => Gate::allows('download', new Invoice), hidden: fn (Invoice $invoice) => Gate::denies('download', $invoice), icon: 'download'),
            Action::make('Payment history', id: 'invoice-payments', authorize: fn () => Gate::allows('view', new Payment), hidden: fn (Invoice $invoice) => $invoice->lifecycle() === InvoiceStatus::Draft || Gate::denies('view', $invoice), icon: 'credit-card'),
            Action::make('Email & sharing', id: 'invoice-sharing', authorize: fn () => Gate::allows('view', new Invoice), hidden: fn (Invoice $invoice) => $invoice->lifecycle() !== InvoiceStatus::Issued || (Gate::denies('send', $invoice) && Gate::denies('share', $invoice)), icon: 'mail'),
            Action::make('Edit invoice', id: 'invoice-edit', authorize: fn () => Gate::allows('update', new Invoice), hidden: fn (Invoice $invoice) => $invoice->lifecycle() === InvoiceStatus::Cancelled || Gate::denies('update', $invoice), icon: 'pencil'),
        ];
    }

    public function exports(): array
    {
        Gate::authorize('viewAny', Invoice::class);

        return [];
    }
}
