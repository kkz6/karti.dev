<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Auth\Models\User;
use Modules\Billing\Actions\CreateInvoiceCheckout;
use Modules\Billing\Actions\SaveInvoiceDraft;
use Modules\Billing\Contracts\PaymentProvider;
use Modules\Billing\Jobs\ProcessProviderEvent;
use Modules\Billing\Models\Customer;
use Modules\Billing\Models\OnlineCheckout;
use Modules\Billing\Models\Payment;
use Modules\Billing\Models\ProviderEvent;
use Modules\Billing\Services\ReconcileProviderPayment;
use Modules\Billing\Settings\BillingProviderSettings;
use Modules\Frontend\Models\ConsultationBooking;
use Modules\Frontend\Services\CalComService;
use StandardWebhooks\Webhook;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);
beforeEach(function () {
    Queue::fake();
    $this->admin=User::factory()->create()->assignRole('admin');
    $this->actingAs($this->admin);
    $customer     =Customer::factory()->create();
    $this->invoice=app(SaveInvoiceDraft::class)->handle(['customer_id'=>$customer->id, 'invoice_date'=>now()->subDay()->format('Y-m-d'), 'currency'=>'INR', 'discount_mode'=>'none', 'discount_value'=>'0', 'items'=>[['key'=>(string) Str::uuid(), 'description'=>'Service', 'unit'=>'hour', 'quantity'=>'1', 'rate'=>'100', 'taxes'=>[]]]]);
    $this->invoice->forceFill(['status'=>'issued', 'formatted_number'=>'INV-000001'])->save();
    app(BillingProviderSettings::class)->fill(['invoice_checkout_enabled'=>true, 'invoice_product_id'=>'test-product', 'document_policy_confirmed'=>true])->save();
    $this->provider=new class implements PaymentProvider
    {
        public array $paymentData=[];

        public int $created=0;

        public array $lookups = [];

        public ?Closure $onCreate = null;

        public function payment(string $id): array
        {
            return $this->paymentData;
        }

        public function invoiceCheckout(OnlineCheckout $checkout): array
        {
            $this->created++;
            if ($this->onCreate) {
                ($this->onCreate)($checkout);
            }

            return ['session_id'=>'session-test', 'url'=>'https://checkout.dodopayments.com/test'];
        }

        public function checkoutPaymentId(string $sessionId): ?string
        {
            $this->lookups[] = $sessionId;

            return null;
        }
    };
    app()->instance(PaymentProvider::class, $this->provider);
    $this->checkout             =app(CreateInvoiceCheckout::class)->handle($this->invoice, (string) Str::uuid(), 'https://example.test/invoice');
    $this->provider->paymentData=['id'=>'pay-test', 'status'=>'succeeded', 'amount'=>10000, 'currency'=>'INR', 'metadata'=>['billing_checkout_id'=>$this->checkout->public_id]];
});
test('verified exact provider payment records once while checkout retries reuse the session', function () {
    $again=app(CreateInvoiceCheckout::class)->handle($this->invoice, (string) Str::uuid(), 'https://example.test/invoice');
    expect($again->id)->toBe($this->checkout->id)->and($this->provider->created)->toBe(1);
    expect(app(ReconcileProviderPayment::class)->handle('pay-test'))->toBe('processed');
    expect(app(ReconcileProviderPayment::class)->handle('pay-test'))->toBe('processed');
    expect(Payment::count())->toBe(1)->and(Payment::first()->provider_payment_id)->toBe('pay-test')->and($this->checkout->fresh()->state)->toBe('paid');
});
test('pending failed mismatched and cancelled provider states never settle invoices', function (string $change) {
    if (in_array($change, ['pending', 'failed'])) {
        $this->provider->paymentData['status']=$change;
    } elseif ($change === 'currency') {
        $this->provider->paymentData['currency']='USD';
    } elseif ($change === 'amount') {
        $this->provider->paymentData['amount']=9999;
    } else {
        $this->invoice->forceFill(['status'=>'cancelled'])->save();
    }
    app(ReconcileProviderPayment::class)->handle('pay-test');
    expect(Payment::count())->toBe(0)->and($this->checkout->fresh()->state)->not->toBe('paid');
})->with(['pending', 'failed', 'currency', 'amount', 'cancelled']);
test('payment return is readonly and cannot prove a successful payment', function () {
    auth()->logout();
    $this->get(route('billing.payment-return', $this->checkout->public_id).'?payment_status=succeeded')->assertOk()->assertInertia(fn (Assert $page) =>$page->component('billing::payment-return')->where('state', 'pending'));
    expect(Payment::count())->toBe(0);
});
test('authenticated webhook signatures and persistent event identities reject spoofing and deduplicate events', function () {
    $secret='whsec_'.base64_encode(random_bytes(32));
    config(['services.dodo_payments.webhook_key'=>$secret]);
    $body     =json_encode(['type'=>'payment.succeeded', 'data'=>['payment_id'=>'pay-test']]);
    $timestamp=time();
    $signer   =new Webhook($secret);
    $headers  =['CONTENT_TYPE'=>'application/json', 'HTTP_WEBHOOK_ID'=>'event-test', 'HTTP_WEBHOOK_TIMESTAMP'=>(string) $timestamp, 'HTTP_WEBHOOK_SIGNATURE'=>$signer->sign('event-test', $timestamp, $body)];
    $this->call('POST', route('billing.webhooks.dodo'), [], [], [], $headers, $body)->assertOk();
    Queue::assertPushed(ProcessProviderEvent::class, fn ($job) => $job->eventId === ProviderEvent::sole()->id);
    $this->call('POST', route('billing.webhooks.dodo'), [], [], [], $headers, $body)->assertOk();
    Queue::assertPushed(ProcessProviderEvent::class, 1);
    expect(ProviderEvent::count())->toBe(1);
    $headers['HTTP_WEBHOOK_SIGNATURE']='v1,invalid';
    $this->call('POST', route('billing.webhooks.dodo'), [], [], [], $headers, $body)->assertUnauthorized();
    (new ProcessProviderEvent(ProviderEvent::first()->id))->handle();
    expect(Payment::count())->toBe(1)->and(ProviderEvent::first()->state)->toBe('processed');
});
test('booking returns require an opaque capability and never invoke calendar confirmation', function () {
    $token   =bin2hex(random_bytes(32));
    $booking =ConsultationBooking::create(['name'=>'Demo', 'email'=>'demo@example.test', 'profession'=>'Developer', 'slot_start'=>now()->addDay(), 'timezone'=>'Asia/Kolkata', 'return_token_hash'=>hash('sha256', $token)]);
    $calendar=Mockery::mock(CalComService::class);
    $calendar->shouldNotReceive('createBooking');
    app()->instance(CalComService::class, $calendar);
    auth()->logout();
    $this->get(route('upwork.bookingConfirmed', ['booking'=>$booking->id, 'token'=>$token, 'payment_status'=>'succeeded']))->assertOk()->assertInertia(fn (Assert $page) =>$page->where('state', 'pending'));
    expect($booking->fresh()->status)->toBe('pending')->and($booking->fresh()->paid_at)->toBeNull();
    $this->get(route('upwork.bookingConfirmed', ['booking'=>$booking->id]))->assertNotFound();
});

test('a second provider charge on the same checkout is flagged for review rather than silently reused', function () {
    app(ReconcileProviderPayment::class)->handle('pay-test');
    $this->provider->paymentData['id']='pay-second';
    expect(app(ReconcileProviderPayment::class)->handle('pay-second'))->toBe('needs_review')->and(Payment::count())->toBe(1)->and($this->checkout->fresh()->state)->toBe('needs_review');
    $this->postJson(route('admin.payments.reverse', Payment::first()), ['version'=>$this->invoice->fresh()->version, 'reason'=>'Wrong charge'])->assertJsonValidationErrors('reason');
});

test('a refunded provider state received before successful reconciliation requires review and does not mark paid', function () {
    $this->provider->paymentData['refunded']=true;
    expect(app(ReconcileProviderPayment::class)->handle('pay-test'))->toBe('needs_review')->and(Payment::count())->toBe(0)->and($this->checkout->fresh()->state)->toBe('needs_review');
});

test('reconciliation reaches the next batch even when a hundred old sessions stay pending', function (): void {
    $this->freezeTime();
    foreach (range(1, 100) as $id) {
        $this->checkout->replicate()->fill([
            'public_id'  => (string) Str::uuid(), 'request_key' => (string) Str::uuid(),
            'session_id' => 'session-'.$id,
        ])->save();
    }

    $this->artisan('billing:reconcile-payments')->assertSuccessful();
    expect($this->provider->lookups)->toHaveCount(100)->not->toContain('session-100');
    $this->travel(5)->minutes();
    $this->artisan('billing:reconcile-payments')->assertSuccessful();
    expect($this->provider->lookups[100])->toBe('session-100');
    expect(array_unique($this->provider->lookups))->toHaveCount(101);
});

test('the scheduled sweep only checks unclaimed bookings and recovers missed event dispatches', function (): void {
    foreach (['unverified', 'pending', 'sending', 'uncertain'] as $state) {
        ConsultationBooking::create([
            'name'     => 'Demo', 'email' => 'demo@example.test', 'profession' => 'Developer', 'slot_start' => now()->addDay(),
            'timezone' => 'Asia/Kolkata', 'payment_id' => 'payment-'.$state, 'expected_amount_minor' => 100, 'fulfillment_state' => $state,
        ]);
    }

    $reconciliation = $this->mock(ReconcileProviderPayment::class);
    $reconciliation->shouldReceive('handle')->once()->with('payment-unverified')->andReturn('pending');
    $reconciliation->shouldReceive('handle')->once()->with('payment-pending')->andReturn('pending');
    $event = ProviderEvent::create(['provider'=>'dodo', 'event_id'=>'missed', 'event_type'=>'payment.succeeded', 'payload'=>[]]);
    $this->artisan('billing:reconcile-payments')->assertSuccessful();
    $this->artisan('billing:reconcile-payments')->assertSuccessful();
    Queue::assertPushed(ProcessProviderEvent::class, fn ($job) => $job->eventId === $event->id);
    Queue::assertPushed(ProcessProviderEvent::class, 1);
    expect(ConsultationBooking::whereNotNull('next_check_at')->count())->toBe(2);
});

test('an unresolved checkout is never replaced or reused for incompatible payment terms', function (string $change): void {
    match ($change) {
        'gateway'  => app(BillingProviderSettings::class)->fill(['default_provider'=>'stripe', 'enabled_providers'=>['stripe']])->save(),
        'amount'   => $this->invoice->forceFill(['total_minor'=>9000])->save(),
        'currency' => $this->checkout->update(['currency'=>'USD']),
        'review'   => $this->checkout->update(['state'=>'needs_review']),
        'creating' => $this->checkout->update(['state'=>'creating', 'next_check_at'=>now()->addMinute()]),
    };

    expect(fn () => app(CreateInvoiceCheckout::class)->handle($this->invoice, (string) Str::uuid(), 'https://example.test/invoice'))
        ->toThrow(ValidationException::class);
    expect(OnlineCheckout::count())->toBe(1)->and($this->provider->created)->toBe(1)->and($this->provider->lookups)->toBeEmpty();
})->with(['gateway', 'amount', 'currency', 'review', 'creating']);

test('a provider response cannot overwrite an intervening verified payment', function (): void {
    $this->checkout->update(['state'=>'creating', 'session_id'=>null, 'checkout_url'=>null]);
    $this->provider->onCreate = function (OnlineCheckout $checkout): void {
        app(ReconcileProviderPayment::class)->handle('pay-test', 'dodo', $checkout->public_id);
    };
    expect(fn () => app(CreateInvoiceCheckout::class)->handle($this->invoice, (string) Str::uuid(), 'https://example.test/invoice'))
        ->toThrow(HttpException::class);
    expect($this->checkout->fresh()->state)->toBe('paid')->and(Payment::count())->toBe(1);
});

test('a late payment on a closed checkout is flagged for review without settlement', function (): void {
    $this->checkout->update(['state'=>'failed']);
    expect(app(ReconcileProviderPayment::class)->handle('pay-test'))->toBe('needs_review');
    expect($this->checkout->refresh())->state->toBe('needs_review')->payment_id->toBe('pay-test');
    expect(Payment::count())->toBe(0);
});

test('a failed checkout creation retries with the original provider key', function (): void {
    $this->checkout->update(['state' => 'creating', 'session_id' => null, 'checkout_url' => null]);
    $this->provider->onCreate = fn () => throw new RuntimeException('Response lost');
    $retry                    = fn () => app(CreateInvoiceCheckout::class)->handle($this->invoice, (string) Str::uuid(), 'https://example.test/invoice');

    expect($retry)->toThrow(ValidationException::class);
    expect($this->checkout->refresh())->state->toBe('creating')->next_check_at->toBeNull();

    $this->provider->onCreate = null;
    expect($retry())->state->toBe('pending')->request_key->toBe($this->checkout->request_key);
    expect(OnlineCheckout::count())->toBe(1);
});

test('the reconciliation schedule migration preserves existing checkouts in both directions', function (): void {
    $migration = require base_path('modules/billing/database/migrations/2026_12_22_110000_schedule_payment_reconciliation.php');
    $migration->down();
    foreach (['consultation_bookings', 'billing_online_checkouts', 'billing_provider_events'] as $table) {
        expect(Schema::hasColumn($table, 'next_check_at'))->toBeFalse();
    }

    $migration->up();
    expect($this->checkout->refresh())->state->toBe('pending')->next_check_at->toBeNull();
    $this->artisan('billing:reconcile-payments')->assertSuccessful();
    expect($this->provider->lookups)->toBe(['session-test']);
});
