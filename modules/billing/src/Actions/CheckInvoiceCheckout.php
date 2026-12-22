<?php

declare(strict_types=1);

namespace Modules\Billing\Actions;

use Modules\Billing\Exceptions\CheckoutClosed;
use Modules\Billing\Models\OnlineCheckout;
use Modules\Billing\Services\PaymentGatewayRegistry;
use Modules\Billing\Services\ReconcileProviderPayment;

final readonly class CheckInvoiceCheckout
{
    public function __construct(
        private PaymentGatewayRegistry $registry,
        private ReconcileProviderPayment $payments,
    ) {}

    /** Only an open session without a payment can be offered again. */
    public function handle(OnlineCheckout $checkout): bool
    {
        try {
            $paymentId = $this->registry->adapter($checkout->provider)->checkoutPaymentId($checkout->session_id);
        } catch (CheckoutClosed) {
            OnlineCheckout::whereKey($checkout->id)
                ->where('state', 'pending')
                ->where('session_id', $checkout->session_id)
                ->whereNull('payment_id')
                ->update(['state' => 'failed', 'error' => 'The provider closed this session without payment.']);

            return false;
        }

        if ($paymentId === null) {
            return true;
        }

        $this->payments->handle($paymentId, $checkout->provider, $checkout->public_id);

        return false;
    }
}
