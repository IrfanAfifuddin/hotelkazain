<?php

namespace App\Services;

use App\Models\Booking;
use App\PaymentGatewayException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use UnexpectedValueException;

class PaymentService
{
    /**
     * @return array{order_id: string, token: string, redirect_url: string}
     */
    public function createPayment(Booking $booking): array
    {
        if ($booking->payment_method !== 'Virtual Account') {
            throw new PaymentGatewayException('Customer Midtrans payments are only available by bank transfer.');
        }

        // If both token and redirect_url already exist, reuse them
        if (
            $booking->midtrans_snap_token
            && $booking->midtrans_redirect_url
            && is_string($booking->midtrans_order_id)
            && $booking->midtrans_order_id !== ''
        ) {
            return [
                'order_id' => $booking->midtrans_order_id,
                'token' => $booking->midtrans_snap_token,
                'redirect_url' => $booking->midtrans_redirect_url,
            ];
        }

        $serverKey = $this->serverKey();
        $booking->loadMissing(['customer', 'rooms']);
        $orderId = $booking->midtrans_order_id ?: 'KZN-PAY-'.Str::uuid();

        if ($booking->midtrans_order_id !== $orderId) {
            $booking->forceFill(['midtrans_order_id' => $orderId])->save();
        }

        $expiry = $booking->payment_expires_at ?? now()->addMinutes(20);

        // Build item_details from all rooms
        $itemDetails = $booking->rooms->map(function ($room) {
            $price = $room->pivot->price ?? 0;

            return [
                'id' => (string) $room->id,
                'price' => (int) $price,
                'quantity' => 1,
                'name' => $room->room_type.' Bed No. '.$room->room_number.' - Kazain Hotel',
            ];
        })->toArray();

        try {
            $response = Http::withBasicAuth($serverKey, '')
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post($this->snapBaseUrl().'/snap/v1/transactions', [
                    'transaction_details' => [
                        'order_id' => $orderId,
                        'gross_amount' => (int) $booking->total_price,
                    ],
                    'item_details' => $itemDetails,
                    'customer_details' => [
                        'first_name' => $booking->customer->customer_name,
                        'email' => $booking->customer->email,
                        'phone' => $booking->customer->phone_number,
                    ],
                    'enabled_payments' => ['bank_transfer'],
                    'expiry' => [
                        'start_time' => $booking->created_at->format('Y-m-d H:i:s O'),
                        'unit' => 'minute',
                        'duration' => max(1, (int) round($booking->created_at->diffInMinutes($expiry))),
                    ],
                    'callbacks' => [
                        'finish' => route('customer.success', ['order_id' => $orderId]),
                        'error' => route('customer.success', ['order_id' => $orderId]),
                    ],
                ])
                ->throw();
        } catch (ConnectionException $exception) {
            throw new PaymentGatewayException(
                'Midtrans could not create a payment transaction.',
                transactionMayExist: true,
                previous: $exception,
            );
        } catch (RequestException $exception) {
            throw new PaymentGatewayException(
                'Midtrans could not create a payment transaction.',
                transactionMayExist: $exception->response->serverError(),
                previous: $exception,
            );
        }

        $token = $response->json('token');
        $redirectUrl = $response->json('redirect_url');

        if (! is_string($token) || $token === '' || ! is_string($redirectUrl) || $redirectUrl === '') {
            throw new PaymentGatewayException(
                'Midtrans returned an incomplete payment response.',
                transactionMayExist: true,
            );
        }

        $booking->forceFill([
            'midtrans_snap_token' => $token,
            'midtrans_redirect_url' => $redirectUrl,
        ])->save();

        return [
            'order_id' => $orderId,
            'token' => $token,
            'redirect_url' => $redirectUrl,
        ];
    }

    public function hasValidNotificationSignature(array $notification): bool
    {
        $orderId = $notification['order_id'] ?? null;
        $statusCode = $notification['status_code'] ?? null;
        $grossAmount = $notification['gross_amount'] ?? null;
        $signature = $notification['signature_key'] ?? null;

        if (! is_string($orderId) || ! is_string($statusCode) || ! is_string($grossAmount) || ! is_string($signature)) {
            return false;
        }

        $serverKey = $this->serverKey();

        $expectedSignature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

        return hash_equals($expectedSignature, $signature);
    }

    public function applyNotification(array $notification): Booking
    {
        return $this->applyStatus($notification);
    }

    public function refreshStatus(Booking $booking): Booking
    {
        $status = $this->requestStatus($booking);

        // No Midtrans transaction yet (customer has not chosen a payment method): stays pending.
        if ($status === null) {
            return $booking;
        }

        return $this->applyStatus($status);
    }

    /**
     * Resolve a pending booking whose payment deadline has passed, based on the Midtrans state.
     *
     * @throws PaymentGatewayException when Midtrans cannot be reached or gives an unusable answer;
     *                                 the booking status is left untouched in that case.
     */
    public function expireIfOverdue(Booking $booking): Booking
    {
        if (! $booking->isPaymentOverdue()) {
            return $booking;
        }

        $orderId = $booking->midtrans_order_id;

        if (! is_string($orderId) || $orderId === '') {
            return $this->markExpired($booking);
        }

        $status = $this->requestStatus($booking);

        if ($status === null) {
            return $this->markExpired($booking);
        }

        if (($status['transaction_status'] ?? null) === 'pending') {
            if ($this->requestExpire($orderId)) {
                return $this->markExpired($booking);
            }

            // Expire was refused (e.g. 412 because the customer just paid): check again before deciding.
            $status = $this->requestStatus($booking);

            if ($status === null) {
                return $this->markExpired($booking);
            }

            if (($status['transaction_status'] ?? null) === 'pending') {
                throw new PaymentGatewayException(
                    'Midtrans could not expire the pending transaction.',
                    transactionMayExist: true,
                );
            }
        }

        return $this->applyStatus($status);
    }

    /**
     * @return array<string, mixed>|null null when Midtrans has no transaction for the order (404)
     */
    private function requestStatus(Booking $booking): ?array
    {
        $serverKey = $this->serverKey();
        $orderId = $booking->midtrans_order_id;

        if (! is_string($orderId) || $orderId === '') {
            throw new UnexpectedValueException('The booking does not have a Midtrans order ID.');
        }

        try {
            $response = Http::withBasicAuth($serverKey, '')
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(10)
                ->get($this->apiBaseUrl().'/v2/'.rawurlencode($orderId).'/status');
        } catch (ConnectionException $exception) {
            throw new PaymentGatewayException(
                'Midtrans could not verify the payment status.',
                transactionMayExist: true,
                previous: $exception,
            );
        }

        // Midtrans may report "transaction doesn't exist" as HTTP 404 or as status_code 404 in a 200 body.
        if ($response->status() === 404 || (string) $response->json('status_code') === '404') {
            return null;
        }

        if ($response->failed()) {
            throw new PaymentGatewayException(
                'Midtrans could not verify the payment status.',
                transactionMayExist: true,
                previous: $response->toException(),
            );
        }

        $status = $response->json();

        if (! is_array($status) || ($status['order_id'] ?? null) !== $orderId) {
            throw new PaymentGatewayException('Midtrans returned an invalid payment status response.');
        }

        return $status;
    }

    private function requestExpire(string $orderId): bool
    {
        try {
            $response = Http::withBasicAuth($this->serverKey(), '')
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(10)
                ->post($this->apiBaseUrl().'/v2/'.rawurlencode($orderId).'/expire');
        } catch (ConnectionException $exception) {
            throw new PaymentGatewayException(
                'Midtrans could not expire the transaction.',
                transactionMayExist: true,
                previous: $exception,
            );
        }

        return $response->successful() && $response->json('transaction_status') === 'expire';
    }

    private function markExpired(Booking $booking): Booking
    {
        return DB::transaction(function () use ($booking): Booking {
            $locked = Booking::query()
                ->whereKey($booking->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->payment_status === 'Pending') {
                $locked->forceFill([
                    'payment_status' => 'Expired',
                    'booking_status' => 'Expired',
                ])->save();
            }

            return $locked->load(['customer', 'rooms']);
        }, 3);
    }

    private function applyStatus(array $status): Booking
    {
        $orderId = $status['order_id'] ?? null;

        if (! is_string($orderId) || $orderId === '') {
            throw new UnexpectedValueException('The Midtrans notification is missing its order ID.');
        }

        return DB::transaction(function () use ($orderId, $status): Booking {
            $booking = Booking::query()
                ->where('midtrans_order_id', $orderId)
                ->lockForUpdate()
                ->firstOrFail();

            $grossAmount = $status['gross_amount'] ?? null;

            if (! is_string($grossAmount) && ! is_numeric($grossAmount)) {
                throw new UnexpectedValueException('The Midtrans notification is missing its gross amount.');
            }

            if (number_format((float) $grossAmount, 2, '.', '') !== number_format((float) $booking->total_price, 2, '.', '')) {
                throw new UnexpectedValueException('The Midtrans transaction amount does not match the booking.');
            }

            if ($booking->payment_status === 'Paid') {
                return $booking->load(['customer', 'rooms']);
            }

            $transactionStatus = $status['transaction_status'] ?? null;
            $fraudStatus = $status['fraud_status'] ?? null;
            $isPaid = $transactionStatus === 'settlement'
                || ($transactionStatus === 'capture' && $fraudStatus === 'accept');

            if ($isPaid && in_array($booking->payment_status, ['Expired', 'Failed'], true)) {
                $this->flagForRefund($booking);
                Log::warning('Midtrans payment received for a booking that is no longer payable. Manual refund may be required.', [
                    'booking_id' => $booking->id,
                    'order_id' => $orderId,
                    'booking_payment_status' => $booking->payment_status,
                    'midtrans_transaction_status' => $transactionStatus,
                    'midtrans_transaction_id' => $status['transaction_id'] ?? null,
                    'gross_amount' => $grossAmount,
                ]);

                return $booking->load(['customer', 'rooms']);
            }

            if ($isPaid && $booking->isPaymentOverdue() && $this->hasRoomConflict($booking)) {
                $booking->forceFill([
                    'payment_status' => 'Expired',
                    'booking_status' => 'Expired',
                    'midtrans_transaction_id' => $status['transaction_id'] ?? null,
                    'midtrans_transaction_status' => $transactionStatus,
                    'midtrans_fraud_status' => $fraudStatus,
                ])->save();
                $this->flagForRefund($booking);

                Log::warning('Late Midtrans payment received but the room is already booked. Manual refund required.', [
                    'booking_id' => $booking->id,
                    'order_id' => $orderId,
                    'midtrans_transaction_id' => $status['transaction_id'] ?? null,
                    'gross_amount' => $grossAmount,
                ]);
            } elseif ($isPaid) {
                $paidAttributes = [
                    'payment_status' => 'Paid',
                    'payment_time' => isset($status['transaction_time'])
                        ? CarbonImmutable::parse($status['transaction_time'])
                        : now(),
                    'midtrans_transaction_id' => $status['transaction_id'] ?? null,
                    'midtrans_transaction_status' => $transactionStatus,
                    'midtrans_fraud_status' => $fraudStatus,
                ];

                if (! in_array($booking->booking_status, ['Check-in', 'Check-out'], true)) {
                    $paidAttributes['booking_status'] = 'Confirmed';
                }

                $booking->forceFill($paidAttributes)->save();
            } elseif ($transactionStatus === 'expire') {
                $booking->forceFill([
                    'payment_status' => 'Expired',
                    'booking_status' => 'Expired',
                    'midtrans_transaction_id' => $status['transaction_id'] ?? null,
                    'midtrans_transaction_status' => $transactionStatus,
                    'midtrans_fraud_status' => $fraudStatus,
                ])->save();
            } elseif (in_array($transactionStatus, ['deny', 'cancel'], true)) {
                $booking->forceFill([
                    'payment_status' => 'Failed',
                    'booking_status' => 'Cancelled',
                    'midtrans_transaction_id' => $status['transaction_id'] ?? null,
                    'midtrans_transaction_status' => $transactionStatus,
                    'midtrans_fraud_status' => $fraudStatus,
                ])->save();
            }

            return $booking->fresh(['customer', 'rooms']);
        }, 3);
    }

    private function flagForRefund(Booking $booking): void
    {
        if ($booking->refund_completed_at === null && ! $booking->needs_refund) {
            $booking->forceFill(['needs_refund' => true])->save();
        }
    }

    private function hasRoomConflict(Booking $booking): bool
    {
        $booking->loadMissing('rooms');
        $roomIds = array_values(array_filter([$booking->room_id, ...$booking->rooms->pluck('id')->all()]));

        if ($roomIds === [] || $booking->check_in_time === null || $booking->check_out_time === null) {
            return false;
        }

        $taken = Booking::overlappingRoomIds($booking->check_in_time, $booking->check_out_time, $booking->id);

        return array_intersect($roomIds, $taken) !== [];
    }

    private function serverKey(): string
    {
        $serverKey = config('services.midtrans.server_key');

        if (! is_string($serverKey) || $serverKey === '') {
            throw new PaymentGatewayException('Midtrans is not configured.');
        }

        return $serverKey;
    }

    private function snapBaseUrl(): string
    {
        return config('services.midtrans.is_production')
            ? 'https://app.midtrans.com'
            : 'https://app.sandbox.midtrans.com';
    }

    private function apiBaseUrl(): string
    {
        return config('services.midtrans.is_production')
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com';
    }
}
