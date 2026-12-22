<?php

declare(strict_types=1);

namespace Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Billing\Enums\InvoiceStatus;

/**
 * @property \Illuminate\Support\Carbon      $invoice_date
 * @property \Illuminate\Support\Carbon|null $due_date
 * @property array<string, mixed>            $customer_snapshot
 * @property array<string, mixed>            $seller_snapshot
 * @property bool                            $reminders_disabled
 * @property \Illuminate\Support\Carbon|null $issued_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 */
class Invoice extends Model
{
    protected $table = 'billing_invoices';

    protected $guarded = ['id', 'number_scope', 'status', 'formatted_number', 'version', 'sequence_number', 'number_prefix', 'number_padding', 'issued_at', 'cancelled_at', 'cancellation_reason'];

    protected $hidden = ['number_scope'];

    protected function casts(): array
    {
        return [
            'reminders_disabled' => 'boolean',
            'issued_at'          => 'datetime', 'cancelled_at' => 'datetime', 'sequence_number' => 'integer',
            'customer_snapshot'  => 'array', 'seller_snapshot' => 'array', 'invoice_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d',
            'customer_id'        => 'integer', 'currency_precision' => 'integer', 'version' => 'integer', 'discount_value' => 'decimal:4',
            'subtotal_minor'     => 'integer', 'discount_minor' => 'integer', 'tax_minor' => 'integer', 'total_minor' => 'integer',
        ];
    }

    // SQLite row locks are ineffective. Reserve its writer before any transaction reads.
    public static function lockForPayment(int $id): self
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('billing_invoices')->where('id', $id)->update(['version' => DB::raw('version')]);
        }

        return self::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function lifecycle(): InvoiceStatus
    {
        return InvoiceStatus::from($this->status);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<CreditAllocation, $this> */
    public function creditAllocations(): HasMany
    {
        return $this->hasMany(CreditAllocation::class);
    }

    /** @return HasMany<InvoiceLink, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(InvoiceLink::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderByDesc('id');
    }

    /** @return HasMany<InvoiceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('position');
    }

    /** @return HasMany<InvoiceActivity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(InvoiceActivity::class)->orderByDesc('id');
    }

    public function recordActivity(string $event, string $description, ?User $actor = null): void
    {
        $this->activities()->create(['actor_id' => $actor?->id, 'actor_name' => $actor->name ?? 'System', 'event' => $event, 'description' => $description, 'created_at' => now()]);
    }
}
