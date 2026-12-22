<?php

namespace Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property \Illuminate\Support\Carbon      $payment_date
 * @property \Illuminate\Support\Carbon      $created_at
 * @property \Illuminate\Support\Carbon|null $reversed_at
 */
class Payment extends Model
{
    protected $table = 'billing_payments';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['request_key', 'request_hash'];

    protected static function booted(): void
    {
        static::creating(function (self $payment) {
            if (! $payment->payment_method_id) {
                $payment->payment_method_id = \Modules\Billing\Support\PaymentMethods::resolve($payment->method, $payment->method_label, $payment->provider !== null || $payment->method === 'imported')->id;
            }
        });
    }

    public function paymentMethod(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'currency_precision' => 'integer', 'payment_date' => 'date:Y-m-d', 'created_at' => 'datetime', 'reversed_at' => 'datetime', 'reversal_date' => 'date:Y-m-d'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
