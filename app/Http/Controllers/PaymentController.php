<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\PaymentGatewayException;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class PaymentController extends Controller
{
    public function show(Booking $booking, PaymentService $paymentService): View
    {
        abort_unless(in_array(auth()->user()?->role, ['Receptionist', 'Admin'], true), 403);

        try {
            $booking = $paymentService->expireIfOverdue($booking);
        } catch (PaymentGatewayException $exception) {
            report($exception);
        }

        return view('bookings.payment', [
            'booking' => $booking->load('customer', 'room'),
            'paymentCreateRoute' => auth()->user()?->role === 'Admin'
                ? route('admin.pemesanan.payment.create', $booking)
                : route('receptionist.pemesanan.payment.create', $booking),
            'midtransClientKey' => config('services.midtrans.client_key'),
            'midtransIsProduction' => config('services.midtrans.is_production'),
        ]);
    }

    public function createSnapTransaction(Booking $booking, PaymentService $paymentService): View|RedirectResponse
    {
        abort_unless(in_array(auth()->user()?->role, ['Receptionist', 'Admin'], true), 403);

        try {
            $transaction = $paymentService->createPayment($booking);
        } catch (PaymentGatewayException $exception) {
            report($exception);

            return back()->withErrors([
                'payment' => 'Pembayaran Midtrans tidak dapat dibuat untuk booking ini.',
            ]);
        }

        return view('bookings.payment', [
            'booking' => $booking->fresh()->load('customer', 'room'),
            'paymentCreateRoute' => auth()->user()?->role === 'Admin'
                ? route('admin.pemesanan.payment.create', $booking)
                : route('receptionist.pemesanan.payment.create', $booking),
            'snapToken' => $transaction['token'],
            'midtransClientKey' => config('services.midtrans.client_key'),
            'midtransIsProduction' => config('services.midtrans.is_production'),
        ]);
    }
}
