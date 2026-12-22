<?php

declare(strict_types=1);

namespace Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property Carbon|null $next_check_at */
class OnlineCheckout extends Model
{
    protected $table='billing_online_checkouts';

    protected $guarded=['id'];

    protected $hidden=['request_key', 'invoice_url'];

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    protected function casts(): array
    {
        return ['expected_minor' => 'integer', 'invoice_url' => 'encrypted', 'next_check_at' => 'datetime'];
    }
}
