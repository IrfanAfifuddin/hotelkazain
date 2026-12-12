<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\PaymentGatewayException;
use App\Services\EmailService;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use UnexpectedValueException;

class PaymentController extends Controller
{
    public function indexRedirect(Booking $booking, PaymentService $paymentService): Response
    {
        $paymentStatusUnavailable = false;

        try {
            $booking = $paymentService->expireIfOverdue($booking);
        } catch (PaymentGatewayException $exception) {
            report($exception);
            $paymentStatusUnavailable = true;
        }

        $booking->load(['customer', 'rooms']);

        return response()->view('customer.payment', [
            'booking' => $booking,
            'paymentStatusUnavailable' => $paymentStatusUnavailable,
        ])->withHeaders($this->privateHeaders());
    }

    public function status(Booking $booking, PaymentService $paymentService): JsonResponse
    {
        try {
            $booking = $paymentService->expireIfOverdue($booking);
        } catch (PaymentGatewayException $exception) {
            report($exception);
        }

        $booking->loadMissing('room');
        $isPending = $booking->payment_status === 'Pending' && $booking->midtrans_redirect_url;

        return response()->json([
            'payment_status' => $booking->payment_status,
            'remaining_seconds' => $isPending && $booking->payment_expires_at
                ? max(0, (int) now()->diffInSeconds($booking->payment_expires_at, false))
                : 0,
            'room_label' => $booking->room ? $booking->room->room_type.' Bed · No. '.$booking->room->room_number : null,
            'payment_page_url' => route('customer.payment.redirect', $booking->midtrans_order_id),
        ])->withHeaders($this->privateHeaders());
    }

    /**
     * @return array<string, string>
     */
    private function privateHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'same-origin',
        ];
    }

    public function notification(
        Request $request,
        PaymentService $paymentService,
        EmailService $emailService,
    ): JsonResponse {
        $notification = $request->all();

        try {
            $hasValidSignature = $paymentService->hasValidNotificationSignature($notification);
        } catch (PaymentGatewayException $exception) {
            report($exception);

            return response()->json(['message' => 'Midtrans is not configured.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if (! $hasValidSignature) {
            return response()->json(['message' => 'Invalid Midtrans signature.'], 403);
        }

        try {
            $booking = $paymentService->applyNotification($notification);
        } catch (UnexpectedValueException $exception) {
            report($exception);

            return response()->json(['message' => 'Invalid Midtrans notification.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($booking->payment_status === 'Paid') {
            $emailService->sendBookingCode($booking);
        }

        return response()->json(['message' => 'Notification processed.']);
    }

    public function success(
        Request $request,
        PaymentService $paymentService,
        EmailService $emailService,
    ): View {
        $validated = $request->validate([
            'order_id' => ['required', 'string', 'max:64'],
        ]);

        $booking = Booking::query()
            ->where('midtrans_order_id', $validated['order_id'])
            ->with(['customer', 'rooms'])
            ->firstOrFail();

        $paymentStatusUnavailable = false;

        if (! in_array($booking->payment_status, ['Paid', 'Expired', 'Failed'], true)) {
            try {
                $booking = $booking->isPaymentOverdue()
                    ? $paymentService->expireIfOverdue($booking)
                    : $paymentService->refreshStatus($booking);
            } catch (PaymentGatewayException $exception) {
                report($exception);
                $paymentStatusUnavailable = true;
            }
        }

        if ($booking->payment_status === 'Paid') {
            $emailService->sendBookingCode($booking);
        }

        return view('customer.success', [
            'booking' => $booking,
            'paymentPending' => $booking->payment_status === 'Pending',
            'paymentStatusUnavailable' => $paymentStatusUnavailable,
        ]);
    }
}
