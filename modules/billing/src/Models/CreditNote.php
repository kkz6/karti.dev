<?php

declare(strict_types=1);

namespace Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** @property Carbon $credit_date */
class CreditNote extends Model
{
    protected $table='billing_credit_notes';

    protected $guarded=['id'];

    protected $hidden=['request_key', 'request_hash'];

    protected function casts(): array
    {
        return ['invoice_id'=>'integer', 'customer_id'=>'integer', 'total_minor'=>'integer', 'subtotal_minor'=>'integer', 'currency_precision'=>'integer', 'version'=>'integer', 'taxes'=>'array', 'seller_snapshot'=>'array', 'customer_snapshot'=>'array', 'credit_date'=>'date:Y-m-d', 'issued_at'=>'datetime', 'cancelled_at'=>'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<CreditAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(CreditAllocation::class);
    }

    /** @return HasMany<CreditRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(CreditRefund::class);
    }
}
