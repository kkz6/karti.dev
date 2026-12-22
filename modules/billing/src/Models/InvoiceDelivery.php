<?php

declare(strict_types=1);

namespace Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Billing\Enums\DeliveryState;

/**
 * @property int|null                        $snapshot_version
 * @property list<string>                    $recipients
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property array<string, mixed>|null       $provider_payload
 * @property-read Invoice $invoice
 */
class InvoiceDelivery extends Model
{
    protected $table = 'billing_invoice_deliveries';

    protected $guarded = ['id'];

    protected $hidden = ['request_key', 'request_hash', 'pdf_path', 'pdf_hash', 'invoice_url', 'provider_payload'];

    protected function casts(): array
    {
        return ['recipients' => 'array', 'started_at' => 'datetime', 'sent_at' => 'datetime', 'invoice_url' => 'encrypted', 'provider_payload' => 'encrypted:array'];
    }

    public const HISTORY_FIELDS = [
        'id', 'recipients', 'subject', 'kind', 'channel', 'provider', 'state', 'error',
        'created_at', 'sent_at', 'provider_reference', 'actor_name',
    ];

    public function deliveryState(): DeliveryState
    {
        return DeliveryState::from($this->state);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
