<?php

declare(strict_types=1);

namespace Modules\Billing\Tables;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Modules\Billing\Models\Customer;
use Modules\Table\Action;
use Modules\Table\Columns;
use Modules\Table\Filters;
use Modules\Table\Filters\Clause;
use Modules\Table\Tab;
use Modules\Table\Table;

class Customers extends Table
{
    protected ?string $defaultSort = '-created_at';

    public function resource(): Builder|string
    {
        Gate::authorize('viewAny', Customer::class);

        return Customer::query()->with('primaryContact')->select(['id', 'display_name', 'type', 'phone', 'billing_country', 'archived_at', 'created_at']);
    }

    public function columns(): array
    {
        return [
            Columns\TextColumn::make('id', 'ID', toggleable: false)->sortable(),
            Columns\TextColumn::make('display_name', 'Customer', toggleable: false)->searchable()->sortable()
                ->url(fn (Customer $customer) => Gate::allows('view', $customer) ? route('admin.customers.show', $customer) : null),
            Columns\TextColumn::make('type', 'Type')->mapAs(fn ($type) => ucfirst($type)),
            Columns\TextColumn::make('primaryContact.email', 'Billing email')->searchable(),
            Columns\TextColumn::make('phone', 'Phone')->searchable(),
            Columns\TextColumn::make('billing_country', 'Country'),
            Columns\BadgeColumn::make('archived_at', 'Status')->variant(fn ($date) => $date ? 'muted' : 'success')->mapAs(fn ($date) => $date ? 'Archived' : 'Active'),
            Columns\DateColumn::make('created_at', 'Created')->sortable(),
            Columns\ActionColumn::new(),
        ];
    }

    public function filters(): array
    {
        return [
            Filters\SetFilter::make('type', 'Customer type')->options(['business' => 'Business', 'individual' => 'Individual']),
            Filters\SetFilter::make('archived_at', 'Status', applyUsing: function (Builder $query, string $attribute, Clause $clause, mixed $value) {
                $value === 'archived' ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
            })->options(['active' => 'Active', 'archived' => 'Archived'])->withoutClause()->default('active', Clause::Equals),
        ];
    }

    public function quickFilters(): array
    {
        return ['type'];
    }

    public function quickFilterLabels(): array
    {
        return ['type'=>'All customer types'];
    }

    public function tabs(): array
    {
        return [
            Tab::make('all', 'All')->filters(['archived_at'=>null])->icon('layout-grid'),
            Tab::make('active', 'Active')->filters(['archived_at'=>'active'])->icon('circle-check')->tone('success'),
            Tab::make('archived', 'Archived')->filters(['archived_at'=>'archived'])->icon('archive'),
        ];
    }

    protected function tabCounts(Builder $query): array
    {
        $counts = $query->toBase()->select([])->selectRaw('COUNT(*) AS total, COUNT(archived_at) AS archived')->first();

        return ['all' => (int) $counts->total, 'active' => $counts->total - $counts->archived, 'archived' => (int) $counts->archived];
    }

    public function actions(): array
    {
        Gate::authorize('viewAny', Customer::class);

        return [Action::make('Open', url: fn (Customer $customer) => route('admin.customers.show', $customer),
            authorize: fn () => Gate::allows('view', new Customer), icon: 'external-link')];
    }

    public function exports(): array
    {
        Gate::authorize('viewAny', Customer::class);

        return [];
    }
}
