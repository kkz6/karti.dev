<?php

declare(strict_types=1);

namespace Modules\Billing\Actions;

use Modules\Frontend\Models\ConsultationBooking;
use Modules\Frontend\Services\CalComService;
use RuntimeException;
use Throwable;

final class ConfirmPaidBooking
{
    public function __construct(private readonly CalComService $calendar) {}

    public function handle(ConsultationBooking $booking, string $paymentId): string
    {
        $matching = ConsultationBooking::whereKey($booking->id)
            ->where('payment_id', $paymentId)
            ->where('expected_amount_minor', $booking->expected_amount_minor)
            ->where('expected_currency', $booking->expected_currency);

        // Claim the slot before contacting Cal.com so expiry and duplicate events cannot win mid-request.
        $unpaid = (clone $matching)->whereNull('paid_at')->whereIn('fulfillment_state', ['unverified', 'pending']);
        if (! (clone $unpaid)->where('status', 'pending')->update(['fulfillment_state' => 'sending', 'paid_at' => now()])) {
            $unpaid->whereIn('status', ['expired', 'cancelled'])->update(['paid_at' => now(), 'fulfillment_state' => 'uncertain']);

            return $matching->where('fulfillment_state', 'confirmed')->where('status', 'confirmed')->exists() ? 'processed' : 'needs_review';
        }

        $sending = $matching->where('fulfillment_state', 'sending');
        try {
            $result = $this->calendar->createBooking(
                slotStart: $booking->slot_start->toISOString(),
                name: $booking->name,
                email: $booking->email,
                timezone: $booking->timezone,
                metadata: ['payment_id' => $paymentId, 'booking_id' => (string) $booking->id],
            );
            if (empty($result['uid'])) {
                throw new RuntimeException('Calendar booking did not return an identity.');
            }
            $details = ['calcom_booking_uid' => $result['uid'], 'calcom_data' => json_encode($result, JSON_THROW_ON_ERROR)];
            if ((clone $sending)->where('status', 'pending')->update([...$details, 'status' => 'confirmed', 'fulfillment_state' => 'confirmed'])) {
                return 'processed';
            }
        } catch (Throwable $e) {
            report($e);
        }

        // A timeout may still have created a calendar entry. Never retry the reservation blindly.
        $sending->update([...($details ?? []), 'fulfillment_state' => 'uncertain']);

        return 'needs_review';
    }
}
