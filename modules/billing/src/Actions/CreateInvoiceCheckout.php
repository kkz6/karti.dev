<?php

declare(strict_types=1);

namespace Modules\Billing\Actions;

use Brick\Math\BigInteger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Enums\InvoiceStatus;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\OnlineCheckout;
use Modules\Billing\Services\InvoiceBalance;
use Modules\Billing\Services\PaymentGatewayRegistry;
use Modules\Billing\Settings\BillingProviderSettings;
use Modules\Billing\Settings\BillingSettings;
use Throwable;

final readonly class CreateInvoiceCheckout
{
    public function __construct(
        private PaymentGatewayRegistry $registry,
        private InvoiceBalance $balance,
        private CheckInvoiceCheckout $check,
    ) {}

    public function handle(Invoice $invoice, string $requestKey, string $invoiceUrl): OnlineCheckout
    {
        $provider = $this->registry->defaultId();
        $this->requireEnabled($provider);

        $checkout = DB::transaction(function () use ($invoice, $requestKey, $invoiceUrl, $provider) {
            $locked   = Invoice::lockForPayment($invoice->id);
            $minor    = $this->payableAmount($locked);
            $existing = $this->active($locked, $provider, $minor);
            if ($existing?->state === 'pending') {
                return $existing;
            }

            // Reserve creation before contacting the provider. After a lost response, retry the same idempotency key.
            $lease = now()->addMinutes(2);
            if ($existing) {
                if ($existing->next_check_at?->isFuture()) {
                    throw ValidationException::withMessages(['checkout' => 'Checkout is already being prepared. Please try again in a moment.']);
                }
                $existing->update(['next_check_at' => $lease]);

                return $existing;
            }

            if (OnlineCheckout::where('request_key', $requestKey)->exists()) {
                throw ValidationException::withMessages(['checkout' => 'Reopen the invoice before starting another checkout.']);
            }

            return OnlineCheckout::create([
                'provider'    => $provider, 'invoice_id' => $locked->id, 'public_id' => (string) Str::uuid(),
                'request_key' => $requestKey, 'expected_minor' => $minor, 'currency' => $locked->currency,
                'invoice_url' => $invoiceUrl, 'state' => 'creating', 'next_check_at' => $lease,
            ]);
        }, 5);

        try {
            if ($checkout->state === 'creating') {
                $this->prepare($checkout);
            } elseif (! $this->check->handle($checkout)) {
                throw ValidationException::withMessages(['checkout' => 'This checkout is no longer open. Refresh the invoice to see its latest payment status.']);
            }
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            $this->creationClaim($checkout)->update([
                'error' => 'Checkout could not be prepared. Try again with the same invoice.', 'next_check_at' => null,
            ]);

            throw ValidationException::withMessages(['checkout' => 'Could not verify the checkout. Try again or contact the invoice issuer.']);
        }

        // A webhook, invoice edit or gateway change may have landed during the remote call.
        app()->forgetInstance(BillingProviderSettings::class);
        $this->requireEnabled($provider);

        return DB::transaction(function () use ($invoice, $provider, $checkout) {
            $locked  = Invoice::lockForPayment($invoice->id);
            $current = $this->active($locked, $provider, $this->payableAmount($locked));
            if (! $current || $current->id !== $checkout->id || $current->state !== 'pending' || ! $current->checkout_url) {
                throw ValidationException::withMessages(['checkout' => 'The checkout changed. Refresh the invoice before paying.']);
            }
            $this->registry->validateCheckoutUrl($provider, $current->checkout_url);

            return $current;
        }, 5);
    }

    private function requireEnabled(string $provider): void
    {
        $settings = app(BillingProviderSettings::class);
        abort_unless($provider === $this->registry->defaultId() && $this->registry->enabled($provider), 409, 'The selected payment provider is disabled or not installed.');
        abort_unless($settings->invoice_checkout_enabled && $settings->document_policy_confirmed, 409, 'Invoice online checkout is not configured.');
    }

    private function payableAmount(Invoice $invoice): int
    {
        abort_if($invoice->invoice_date->format('Y-m-d') > now(app(BillingSettings::class)->timezone)->format('Y-m-d'), 409, 'Payment can begin on the invoice date.');
        $minor = BigInteger::of($invoice->total_minor)
            ->minus($this->balance->paidMinor($invoice))
            ->minus($this->balance->creditedMinor($invoice));
        abort_unless($invoice->lifecycle() === InvoiceStatus::Issued && $minor->isPositive(), 409, 'This invoice has no payable balance.');

        return $minor->toInt();
    }

    private function active(Invoice $invoice, string $provider, int $minor): ?OnlineCheckout
    {
        $sessions = OnlineCheckout::where('invoice_id', $invoice->id)
            ->whereIn('state', ['creating', 'pending', 'needs_review'])
            ->limit(2)->lockForUpdate()->get();

        $session = $sessions->first();
        if ($session && ($sessions->count() !== 1 || $session->state === 'needs_review'
            || $session->provider !== $provider || $session->currency !== $invoice->currency
            || $session->expected_minor !== $minor || $session->payment_id !== null)) {
            throw ValidationException::withMessages(['checkout' => 'An earlier checkout must be reconciled before another payment can start. Please contact the invoice issuer.']);
        }

        return $session;
    }

    private function prepare(OnlineCheckout $checkout): void
    {
        $result = $this->registry->adapter($checkout->provider)->invoiceCheckout($checkout);
        $this->registry->validateCheckoutUrl($checkout->provider, $result['url']);
        $this->creationClaim($checkout)->update([
            'session_id' => $result['session_id'], 'checkout_url' => $result['url'],
            'state'      => 'pending', 'error' => null, 'next_check_at' => null,
        ]);
    }

    /** @return Builder<OnlineCheckout> */
    private function creationClaim(OnlineCheckout $checkout): Builder
    {
        return OnlineCheckout::whereKey($checkout->id)
            ->where('state', 'creating')
            ->where('next_check_at', $checkout->next_check_at);
    }
}
