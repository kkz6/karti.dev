<?php

declare(strict_types=1);

namespace Modules\Billing\Contracts;

use Modules\Billing\Exceptions\CheckoutClosed;
use Modules\Billing\Models\OnlineCheckout;

interface PaymentProvider
{
    public function payment(string $id): array;

    public function invoiceCheckout(OnlineCheckout $checkout): array;

    /** @throws CheckoutClosed When the provider confirms an unpaid session is closed. */
    public function checkoutPaymentId(string $sessionId): ?string;
}
