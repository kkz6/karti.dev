<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Billing\Contracts\PaymentProvider;
use Modules\Billing\Services\ReconcileProviderPayment;
use Modules\Frontend\Models\ConsultationBooking;
use Modules\Frontend\Services\CalComService;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->booking = ConsultationBooking::create([
        'name'     => 'Demo', 'email' => 'demo@example.test', 'profession' => 'Developer', 'slot_start' => now()->addDay(),
        'timezone' => 'Asia/Kolkata', 'expected_amount_minor' => 5000, 'expected_currency' => 'USD', 'payment_id'=>'booking-paid',
    ]);
    $this->booking->forceFill(['created_at' => now()->subHour()])->save();
    $this->mock(PaymentProvider::class)->shouldReceive('payment')->with('booking-paid')->andReturn([
        'id'=> 'booking-paid', 'status'=>'succeeded', 'amount'=>5000, 'currency'=>'USD', 'metadata'=>['booking_id'=>(string) $this->booking->id],
    ]);
    $this->calendar = $this->mock(CalComService::class);
    $this->payments = app(ReconcileProviderPayment::class);
});

test('expiry cannot interrupt a verified payment or create a second reservation on replay', function (): void {
    $this->calendar->shouldReceive('createBooking')->once()->andReturnUsing(function () {
        $this->artisan('bookings:expire-stale')->assertSuccessful();
        expect($this->booking->fresh()->status)->toBe('pending');

        return ['uid'=>'calendar-1'];
    });
    expect($this->payments->handle('booking-paid'))->toBe('processed');
    $this->artisan('bookings:expire-stale')->assertSuccessful();
    expect($this->payments->handle('booking-paid'))->toBe('processed');
    expect($this->booking->refresh())->status->toBe('confirmed')->paid_at->not->toBeNull()
        ->fulfillment_state->toBe('confirmed')->calcom_booking_uid->toBe('calendar-1')->calcom_data->toBe(['uid'=>'calendar-1']);
});

test('verified funds received after expiry are visible for review without claiming the slot', function (): void {
    $this->calendar->shouldNotReceive('createBooking');
    $this->artisan('bookings:expire-stale')->assertSuccessful();
    expect($this->payments->handle('booking-paid'))->toBe('needs_review');
    expect($this->booking->refresh())->status->toBe('expired')->paid_at->not->toBeNull()->fulfillment_state->toBe('uncertain');
});

test('uncertain calendar responses are never retried automatically', function (): void {
    $this->calendar->shouldReceive('createBooking')->once()->andThrow(new RuntimeException('Calendar timeout'));
    expect($this->payments->handle('booking-paid'))->toBe('needs_review');
    $this->artisan('bookings:expire-stale')->assertSuccessful();
    expect($this->payments->handle('booking-paid'))->toBe('needs_review');
    expect($this->booking->refresh())->paid_at->not->toBeNull()->fulfillment_state->toBe('uncertain');
});
