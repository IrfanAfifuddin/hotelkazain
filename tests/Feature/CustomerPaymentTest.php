<?php

namespace Tests\Feature;

use App\Mail\PaymentConfirmationMail;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Room;
use App\PaymentGatewayException;
use App\Services\EmailService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CustomerPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.midtrans.server_key', 'test-server-key');
        config()->set('services.midtrans.is_production', false);
    }

    public function test_invalid_notification_signature_returns_403_without_confirming_or_emailing_booking(): void
    {
        $booking = $this->createPendingBooking();
        Mail::fake();

        $response = $this->postJson('/payments/midtrans/notifications', [
            'order_id' => $booking->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => '350000.00',
            'signature_key' => 'invalid-signature',
            'transaction_status' => 'settlement',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'booking_status' => 'Pending',
            'payment_status' => 'Pending',
        ]);
        Mail::assertNotSent(PaymentConfirmationMail::class);
    }

    public function test_valid_settlement_confirms_booking_and_emails_code_only_once(): void
    {
        $booking = $this->createPendingBooking();
        Mail::fake();
        $notification = $this->notificationFor($booking, 'settlement');

        $response = $this->postJson('/payments/midtrans/notifications', $notification);
        $response->assertOk();

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'booking_status' => 'Confirmed',
            'payment_status' => 'Paid',
        ]);
        Mail::assertSent(PaymentConfirmationMail::class, fn (PaymentConfirmationMail $mail): bool => $mail->hasTo('andi@gmail.com'));

        $this->postJson('/payments/midtrans/notifications', $notification)->assertOk();

        Mail::assertSentTimes(PaymentConfirmationMail::class, 1);
        $this->assertNotNull($booking->fresh()->booking_code_sent_at);
    }

    public function test_signed_notification_with_wrong_amount_returns_422_without_confirming_booking(): void
    {
        $booking = $this->createPendingBooking();
        Mail::fake();
        $notification = $this->notificationFor($booking, 'settlement', '1.00');

        $response = $this->postJson('/payments/midtrans/notifications', $notification);

        $response->assertUnprocessable();
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'booking_status' => 'Pending',
            'payment_status' => 'Pending',
        ]);
        Mail::assertNotSent(PaymentConfirmationMail::class);
    }

    public function test_expiration_notification_releases_pending_booking(): void
    {
        $booking = $this->createPendingBooking();
        $notification = $this->notificationFor($booking, 'expire');

        $response = $this->postJson('/payments/midtrans/notifications', $notification);

        $response->assertOk();
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'booking_status' => 'Expired',
            'payment_status' => 'Expired',
        ]);
    }

    public function test_success_callback_verifies_payment_status_and_emails_booking_code(): void
    {
        $booking = $this->createPendingBooking();
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$booking->midtrans_order_id.'/status' => Http::response([
                'order_id' => $booking->midtrans_order_id,
                'gross_amount' => '350000.00',
                'transaction_status' => 'settlement',
                'transaction_time' => now()->toDateTimeString(),
            ]),
        ]);

        $response = $this->get('/success?order_id='.$booking->midtrans_order_id);

        $response->assertOk()
            ->assertSeeText($booking->booking_code)
            ->assertSeeText('Lantai 2')
            ->assertSeeText('Tidak ada toleransi keterlambatan')
            ->assertSeeText('Ingin check-in lebih awal? Harap konfirmasi ke resepsionis.')
            ->assertViewHas('paymentPending', false);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'booking_status' => 'Confirmed',
            'payment_status' => 'Paid',
        ]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_ends_with($request->url(), '/'.$booking->midtrans_order_id.'/status'));
        Mail::assertSent(PaymentConfirmationMail::class);
    }

    public function test_expired_booking_success_page_shows_failure_without_calling_midtrans(): void
    {
        $booking = $this->createPendingBooking();
        $booking->forceFill([
            'booking_status' => 'Expired',
            'payment_status' => 'Expired',
        ])->save();
        Http::preventStrayRequests();

        $response = $this->get('/success?order_id='.$booking->midtrans_order_id);

        $response->assertOk()
            ->assertSeeText('Pembayaran Tidak Berhasil')
            ->assertSeeText('Cek Ketersediaan Kamar')
            ->assertDontSeeText($booking->booking_code);
    }

    private function makeOverdue(Booking $booking): Booking
    {
        $booking->forceFill(['payment_expires_at' => now()->subMinutes(3)])->save();

        return $booking;
    }

    private function statusUrl(Booking $booking): string
    {
        return 'https://api.sandbox.midtrans.com/v2/'.$booking->midtrans_order_id.'/status';
    }

    public function test_overdue_booking_paid_at_midtrans_becomes_paid(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake([
            $this->statusUrl($booking) => Http::response([
                'order_id' => $booking->midtrans_order_id,
                'gross_amount' => '350000.00',
                'transaction_status' => 'settlement',
            ]),
        ]);

        $this->get('/success?order_id='.$booking->midtrans_order_id)->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Paid', 'booking_status' => 'Confirmed']);
    }

    public function test_overdue_booking_with_http_404_becomes_expired(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        Http::preventStrayRequests();
        Http::fake([
            $this->statusUrl($booking) => Http::response(['status_code' => '404', 'status_message' => "Transaction doesn't exist."], 404),
        ]);

        $this->get('/success?order_id='.$booking->midtrans_order_id)
            ->assertOk()
            ->assertSeeText('Pembayaran Tidak Berhasil');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Expired', 'booking_status' => 'Expired']);
    }

    public function test_overdue_booking_with_404_in_response_body_becomes_expired(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        Http::preventStrayRequests();
        Http::fake([
            $this->statusUrl($booking) => Http::response(['status_code' => '404', 'status_message' => "Transaction doesn't exist."], 200),
        ]);

        $this->get('/payment/'.$booking->midtrans_order_id)->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Expired']);
    }

    public function test_overdue_booking_pending_at_midtrans_is_expired_through_midtrans_api(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        Http::preventStrayRequests();
        Http::fake([
            $this->statusUrl($booking) => Http::response([
                'order_id' => $booking->midtrans_order_id,
                'gross_amount' => '350000.00',
                'transaction_status' => 'pending',
            ]),
            'https://api.sandbox.midtrans.com/v2/'.$booking->midtrans_order_id.'/expire' => Http::response([
                'status_code' => '407',
                'transaction_status' => 'expire',
            ]),
        ]);

        $this->get('/success?order_id='.$booking->midtrans_order_id)->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/'.$booking->midtrans_order_id.'/expire'));
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Expired']);
    }

    public function test_overdue_booking_paid_during_expire_race_becomes_paid(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake([
            $this->statusUrl($booking) => Http::sequence()
                ->push(['order_id' => $booking->midtrans_order_id, 'gross_amount' => '350000.00', 'transaction_status' => 'pending'])
                ->push(['order_id' => $booking->midtrans_order_id, 'gross_amount' => '350000.00', 'transaction_status' => 'settlement']),
            'https://api.sandbox.midtrans.com/v2/'.$booking->midtrans_order_id.'/expire' => Http::response(['status_code' => '412'], 412),
        ]);

        $this->get('/success?order_id='.$booking->midtrans_order_id)->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Paid']);
    }

    public function test_overdue_booking_keeps_status_and_shows_notice_on_network_error(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        Http::preventStrayRequests();
        Http::fake([
            $this->statusUrl($booking) => Http::response('error', 500),
        ]);

        $this->get('/success?order_id='.$booking->midtrans_order_id)
            ->assertOk()
            ->assertSeeText('belum dapat diperiksa');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Pending', 'booking_status' => 'Pending']);
    }

    public function test_payment_page_shows_notice_and_keeps_status_on_connection_failure(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        Http::preventStrayRequests();
        Http::fake([
            $this->statusUrl($booking) => fn () => throw new ConnectionException('timeout'),
        ]);

        $this->get('/payment/'.$booking->midtrans_order_id)
            ->assertOk()
            ->assertSeeText('belum dapat diperiksa');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Pending']);
    }

    public function test_success_page_stays_pending_without_warning_when_midtrans_has_no_transaction_yet(): void
    {
        $booking = $this->createPendingBooking();
        Http::preventStrayRequests();
        Http::fake([
            $this->statusUrl($booking) => Http::response(['status_code' => '404', 'status_message' => "Transaction doesn't exist."], 404),
        ]);

        $this->get('/success?order_id='.$booking->midtrans_order_id)
            ->assertOk()
            ->assertSeeText('Menunggu Pembayaran')
            ->assertDontSeeText('belum dapat diperiksa');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Pending', 'booking_status' => 'Pending']);
    }

    public function test_payment_page_timer_uses_server_remaining_seconds_and_reloads_on_cache_restore(): void
    {
        $booking = $this->createPendingBooking();

        $this->get('/payment/'.$booking->midtrans_order_id)
            ->assertOk()
            ->assertSee('performance.now()', false)
            ->assertDontSee('Date.now()', false)
            ->assertSee('event.persisted', false);
    }

    public function test_payment_page_has_disabled_on_timeout_pay_button_and_single_reload_guard(): void
    {
        $booking = $this->createPendingBooking();

        $this->get('/payment/'.$booking->midtrans_order_id)
            ->assertOk()
            ->assertSee('id="payButton"', false)
            ->assertSee('sessionStorage.getItem(reloadKey)', false)
            ->assertSee('pointer-events-none', false);
    }

    public function test_settlement_notification_for_expired_booking_does_not_reactivate_it_and_is_logged(): void
    {
        $booking = $this->createPendingBooking();
        $booking->forceFill(['booking_status' => 'Expired', 'payment_status' => 'Expired'])->save();
        Mail::fake();
        Log::spy();

        $this->postJson('/payments/midtrans/notifications', $this->notificationFor($booking, 'settlement'))->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'booking_status' => 'Expired', 'payment_status' => 'Expired']);
        Mail::assertNotSent(PaymentConfirmationMail::class);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_settlement_notification_for_expired_booking_flags_refund_once_and_not_after_refund_completed(): void
    {
        $booking = $this->createPendingBooking();
        $booking->forceFill(['booking_status' => 'Expired', 'payment_status' => 'Expired'])->save();
        Mail::fake();

        $this->postJson('/payments/midtrans/notifications', $this->notificationFor($booking, 'settlement'))->assertOk();
        $this->assertTrue($booking->fresh()->needs_refund);

        $booking->forceFill(['needs_refund' => false, 'refund_completed_at' => now()])->save();

        $this->postJson('/payments/midtrans/notifications', $this->notificationFor($booking, 'settlement'))->assertOk();
        $this->assertFalse($booking->fresh()->needs_refund);
    }

    public function test_late_settlement_with_free_room_becomes_paid(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        Mail::fake();

        $this->postJson('/payments/midtrans/notifications', $this->notificationFor($booking, 'settlement'))->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Paid', 'booking_status' => 'Confirmed', 'needs_refund' => false]);
    }

    public function test_late_settlement_with_room_taken_by_another_booking_expires_and_needs_refund(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        $other = Customer::create(['customer_name' => 'Budi', 'phone_number' => '081234567891', 'email' => 'budi@gmail.com']);
        Booking::create([
            'room_id' => $booking->room_id,
            'customer_id' => $other->id,
            'booking_code' => 'KZN-654321',
            'booking_type' => 'Full Day',
            'check_in_time' => $booking->check_in_time,
            'check_out_time' => $booking->check_out_time,
            'booking_status' => 'Confirmed',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'total_price' => 350000,
            'source' => 'Offline',
        ]);
        Mail::fake();
        Log::spy();

        $this->postJson('/payments/midtrans/notifications', $this->notificationFor($booking, 'settlement'))->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'payment_status' => 'Expired', 'booking_status' => 'Expired', 'needs_refund' => true]);
        Mail::assertNotSent(PaymentConfirmationMail::class);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_status_endpoint_returns_pending_with_remaining_seconds_and_private_headers(): void
    {
        $booking = $this->createPendingBooking();

        $response = $this->getJson('/payment/'.$booking->midtrans_order_id.'/status')->assertOk();

        $response->assertJsonPath('payment_status', 'Pending')
            ->assertJsonPath('room_label', 'King Bed · No. 07')
            ->assertJsonStructure(['payment_status', 'remaining_seconds', 'room_label', 'payment_page_url']);
        $this->assertGreaterThan(0, $response->json('remaining_seconds'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'));
    }

    public function test_status_endpoint_returns_404_for_unknown_order(): void
    {
        $this->getJson('/payment/KZN-PAY-unknown/status')->assertNotFound();
    }

    public function test_status_endpoint_expires_overdue_booking(): void
    {
        $booking = $this->makeOverdue($this->createPendingBooking());
        Http::preventStrayRequests();
        Http::fake([
            $this->statusUrl($booking) => Http::response(['status_code' => '404'], 404),
        ]);

        $this->getJson('/payment/'.$booking->midtrans_order_id.'/status')
            ->assertOk()
            ->assertJsonPath('payment_status', 'Expired')
            ->assertJsonPath('remaining_seconds', 0);
    }

    public function test_status_endpoint_never_exposes_personal_data(): void
    {
        foreach (['Pending', 'Paid', 'Expired', 'Failed'] as $index => $paymentStatus) {
            $booking = $this->createPendingBooking('9'.$index);
            $booking->forceFill([
                'midtrans_order_id' => 'KZN-PAY-'.$paymentStatus,
                'booking_code' => 'KZN-'.$paymentStatus,
                'payment_status' => $paymentStatus,
            ])->save();

            $body = $this->getJson('/payment/KZN-PAY-'.$paymentStatus.'/status')->assertOk()->getContent();

            $this->assertStringNotContainsString('Andi', $body);
            $this->assertStringNotContainsString('andi@gmail.com', $body);
            $this->assertStringNotContainsString('081234567890', $body);
            $this->assertStringNotContainsString('KZN-'.$paymentStatus, str_replace('KZN-PAY-'.$paymentStatus, '', $body));
        }
    }

    public function test_status_endpoint_is_throttled(): void
    {
        $booking = $this->createPendingBooking();

        for ($i = 0; $i < 30; $i++) {
            $this->getJson('/payment/'.$booking->midtrans_order_id.'/status')->assertOk();
        }

        $this->getJson('/payment/'.$booking->midtrans_order_id.'/status')->assertStatus(429);
    }

    public function test_payment_page_is_private(): void
    {
        $booking = $this->createPendingBooking();

        $response = $this->get('/payment/'.$booking->midtrans_order_id)->assertOk();

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('same-origin', $response->headers->get('Referrer-Policy'));
    }

    public function test_banner_is_included_on_home_and_availability_pages(): void
    {
        $this->get('/')->assertOk()->assertSee('pendingOrderBanner', false);
        $this->get('/availability')->assertOk()->assertSee('pendingOrderBanner', false);
    }

    public function test_snap_expiry_payload_matches_payment_expires_at(): void
    {
        $room = Room::create([
            'room_number' => '08', 'room_type' => 'King', 'room_status' => 'Available',
            'price_5_hours' => 150000, 'price_8_hours' => 200000, 'full_day_price' => 350000,
        ]);
        $customer = Customer::create(['customer_name' => 'Budi', 'phone_number' => '081234567891', 'email' => 'budi@gmail.com']);
        $createdAt = now()->subMinutes(3);
        $booking = Booking::create([
            'room_id' => $room->id, 'customer_id' => $customer->id, 'booking_code' => 'KZN-777777',
            'booking_type' => 'Full Day', 'check_in_time' => now()->addDay(), 'check_out_time' => now()->addDays(2),
            'booking_status' => 'Pending', 'payment_method' => 'Virtual Account', 'payment_status' => 'Pending',
            'payment_expires_at' => $createdAt->copy()->addMinutes(20), 'total_price' => 350000, 'source' => 'Website',
        ]);
        $booking->forceFill(['created_at' => $createdAt])->save();
        $booking->rooms()->attach($room->id, ['price' => 350000]);

        Http::preventStrayRequests();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response(['token' => 't', 'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/t']),
        ]);

        app(PaymentService::class)->createPayment($booking->fresh());

        Http::assertSent(function (Request $request) use ($booking): bool {
            $expiry = $request['expiry'] ?? null;

            return is_array($expiry)
                && $expiry['unit'] === 'minute'
                && $expiry['duration'] === 20
                && Carbon::parse($expiry['start_time'])->addMinutes($expiry['duration'])
                    ->equalTo($booking->fresh()->payment_expires_at);
        });
    }

    public function test_pending_success_callback_does_not_reveal_booking_code(): void
    {
        $booking = $this->createPendingBooking();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$booking->midtrans_order_id.'/status' => Http::response([
                'order_id' => $booking->midtrans_order_id,
                'gross_amount' => '350000.00',
                'transaction_status' => 'pending',
            ]),
        ]);

        $response = $this->get('/success?order_id='.$booking->midtrans_order_id);

        $response->assertOk()
            ->assertDontSeeText($booking->booking_code)
            ->assertSeeText('Menunggu Pembayaran');
    }

    public function test_success_page_lists_all_rooms_with_floors_and_check_in_tolerance_note(): void
    {
        $booking = $this->createPendingBooking('01');
        $extraRoom = Room::create([
            'room_number' => '12',
            'room_type' => 'Twin',
            'room_status' => 'Available',
            'price_5_hours' => 140000,
            'price_8_hours' => 190000,
            'full_day_price' => 330000,
        ]);
        $booking->rooms()->attach($extraRoom->id, ['price' => 330000]);
        $booking->forceFill([
            'booking_status' => 'Confirmed',
            'payment_status' => 'Paid',
            'payment_time' => now(),
        ])->save();

        Mail::fake();

        $response = $this->get('/success?order_id='.$booking->midtrans_order_id);

        $response->assertOk()
            ->assertSeeText('No. 01')
            ->assertSeeText('Lantai 1')
            ->assertSeeText('No. 12')
            ->assertSeeText('Lantai 2')
            ->assertSeeText('Tidak ada toleransi keterlambatan')
            ->assertSeeText('Ingin check-in lebih awal? Harap konfirmasi ke resepsionis.');
    }

    public function test_payment_confirmation_email_shows_room_floor_and_check_in_tolerance_note(): void
    {
        $booking = $this->createPendingBooking('07');
        $booking->load(['customer', 'rooms', 'room']);

        $html = (new PaymentConfirmationMail($booking))->render();

        $this->assertStringContainsString('Lantai 2', $html);
        $this->assertStringContainsString('Tidak ada toleransi keterlambatan', $html);
        $this->assertStringContainsString('Check-in lebih awal untuk Full Day hanya dapat dilakukan setelah dikonfirmasi resepsionis', $html);
    }

    public function test_payment_page_uses_private_order_reference_without_showing_booking_code(): void
    {
        $booking = $this->createPendingBooking();
        $booking->forceFill([
            'midtrans_redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/test-token',
        ])->save();

        $response = $this->get('/payment/'.$booking->midtrans_order_id);

        $response->assertOk()
            ->assertDontSeeText($booking->booking_code)
            ->assertSeeText('Lanjutkan pembayaran di Midtrans');
    }

    public function test_payment_service_rejects_qris_even_when_a_redirect_url_is_cached(): void
    {
        $booking = $this->createPendingBooking();
        $booking->forceFill([
            'payment_method' => 'QRIS',
            'midtrans_snap_token' => 'cached-token',
            'midtrans_redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/cached-token',
        ])->save();

        $this->expectException(PaymentGatewayException::class);

        app(PaymentService::class)->createPayment($booking);
    }

    public function test_legacy_booking_code_payment_and_status_routes_are_not_found(): void
    {
        $booking = $this->createPendingBooking();

        $this->get('/payment?booking='.$booking->booking_code)->assertNotFound();
        $this->postJson('/bookings/'.$booking->booking_code.'/payment')->assertNotFound();
        $this->getJson('/bookings/'.$booking->booking_code.'/payment-status')->assertNotFound();
        $this->postJson('/midtrans/notification')->assertNotFound();
    }

    public function test_success_page_rejects_booking_code_as_a_lookup_reference(): void
    {
        $booking = $this->createPendingBooking();

        $response = $this->getJson('/success?booking='.$booking->booking_code);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('order_id')
            ->assertDontSee($booking->booking_code);
    }

    public function test_notification_returns_503_when_midtrans_server_key_is_missing(): void
    {
        $booking = $this->createPendingBooking();
        config()->set('services.midtrans.server_key', null);

        $response = $this->postJson('/payments/midtrans/notifications', [
            'order_id' => $booking->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => '350000.00',
            'signature_key' => 'signature',
        ]);

        $response->assertServiceUnavailable();
    }

    public function test_settlement_does_not_revert_check_in_or_check_out_status_but_marks_paid(): void
    {
        foreach (['Check-in', 'Check-out'] as $index => $status) {
            $booking = $this->createPendingBooking('9'.$index);
            $booking->forceFill(['booking_status' => $status, 'midtrans_order_id' => 'KZN-PAY-'.$index, 'booking_code' => 'KZN-90000'.$index])->save();
            Mail::fake();

            $this->postJson('/payments/midtrans/notifications', $this->notificationFor($booking->fresh(), 'settlement'))->assertOk();
            $this->postJson('/payments/midtrans/notifications', $this->notificationFor($booking->fresh(), 'settlement'))->assertOk();

            $this->assertDatabaseHas('bookings', [
                'id' => $booking->id,
                'booking_status' => $status,
                'payment_status' => 'Paid',
            ]);
        }
    }

    public function test_booking_code_email_is_sent_once_for_booking_already_auto_checked_in(): void
    {
        $booking = $this->createPendingBooking();
        $booking->forceFill(['booking_status' => 'Check-in', 'payment_status' => 'Paid'])->save();
        Mail::fake();

        $service = app(EmailService::class);
        $service->sendBookingCode($booking->fresh());
        $service->sendBookingCode($booking->fresh());

        Mail::assertSentTimes(PaymentConfirmationMail::class, 1);
    }

    private function createPendingBooking(string $roomNumber = '07'): Booking
    {
        $room = Room::create([
            'room_number' => $roomNumber,
            'room_type' => 'King',
            'room_status' => 'Available',
            'price_5_hours' => 150000,
            'price_8_hours' => 200000,
            'full_day_price' => 350000,
        ]);
        $customer = Customer::create([
            'customer_name' => 'Andi',
            'phone_number' => '081234567890',
            'email' => 'andi@gmail.com',
        ]);

        return Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-123456',
            'midtrans_order_id' => 'KZN-PAY-123456',
            'booking_type' => 'Full Day',
            'check_in_time' => now()->addDay()->setTime(14, 0),
            'check_out_time' => now()->addDays(2)->setTime(12, 0),
            'booking_status' => 'Pending',
            'payment_method' => 'Virtual Account',
            'payment_status' => 'Pending',
            'payment_expires_at' => now()->addMinutes(20),
            'midtrans_snap_token' => 'snap-token',
            'midtrans_redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token',
            'total_price' => 350000,
            'source' => 'Website',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function notificationFor(Booking $booking, string $transactionStatus, string $grossAmount = '350000.00'): array
    {
        $statusCode = '200';

        return [
            'order_id' => $booking->midtrans_order_id,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'signature_key' => hash(
                'sha512',
                $booking->midtrans_order_id.$statusCode.$grossAmount.'test-server-key',
            ),
            'transaction_status' => $transactionStatus,
        ];
    }
}
