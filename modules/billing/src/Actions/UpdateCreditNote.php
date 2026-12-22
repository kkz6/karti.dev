<?php

declare(strict_types=1);

namespace Modules\Billing\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Models\CreditNote;

final class UpdateCreditNote
{
    public function handle(CreditNote $note, int $version, string $reason): void
    {
        DB::transaction(function () use ($note, $version, $reason): void {
            $locked = CreditNote::whereKey($note->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'draft', 409);
            if ($locked->version !== $version) {
                throw ValidationException::withMessages(['version' => 'Credit changed. Reload before editing.']);
            }

            $locked->update(['reason' => $reason, 'version' => $version + 1]);
        }, 5);
    }
}
