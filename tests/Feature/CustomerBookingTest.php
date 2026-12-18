<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Room;
use App\Services\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CustomerBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.midtrans.server_key', 'test-server-key');
        config()->set('services.midtrans.is_production', false);
    }

    public function test_customer_can_fetch_room_availability(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));

        $room = $this->createRoom('101', 'King');

        $response = $this->getJson('/availability?date=2026-10-16');

        $response->assertOk()
            ->assertJsonPath('date', '2026-10-16')
            ->assertJsonPath('data.0.room_id', $room->id)
            ->assertJsonPath('data.0.room_number', '101')
            ->assertJsonPath('data.0.room_status', 'Available')
            ->assertJsonPath('summary.available_rooms', 1);
    }

    public function test_availability_page_shows_early_check_in_confirmation_note(): void
    {
        $response = $this->get(route('customer.availability'));

        $response->assertOk()
            ->assertSeeText('Ingin check-in lebih awal? Konfirmasi dulu ke resepsionis.')
            ->assertSeeText('Check-in lebih awal tergantung ketersediaan kamar.')
            ->assertSeeText('Batas pembayaran maksimal 20 menit dan tidak melewati waktu check-in.');
    }

    public function test_customer_booking_returns_201_and_creates_pending_reservation_with_expiration(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));

        $this->fakeMidtransPayment();
        $room = $this->createRoom('102', 'Twin');

        $response = $this->postJson('/bookings', $this->bookingPayload($room, [
            'booking_type' => 'Full Day',
            'check_in_date' => '2026-10-16',
            'check_in_time' => '14:00',
            'duration_hours' => 24,
            'payment_status' => 'Paid',
            'booking_status' => 'Confirmed',
            'total_price' => 1,
            'source' => 'Offline',
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.payment.redirect_url', 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token')
            ->assertJsonPath('data.payment.payment_page_url', fn (string $url): bool => str_contains($url, '/payment/KZN-PAY-'))
            ->assertJsonMissingPath('data.booking')
            ->assertJsonMissingPath('data.payment.order_id');

        $booking = Booking::query()->where('customer_id', Customer::query()
            ->where('email', 'andi@gmail.com')
            ->value('id'))->firstOrFail();

        $this->assertMatchesRegularExpression('/^KZN-\d{6}$/', $booking->booking_code);
        $this->assertStringStartsWith('KZN-PAY-', $booking->midtrans_order_id);
        $this->assertNotSame($booking->booking_code, $booking->midtrans_order_id);
        $this->assertSame('2026-10-17 12:00:00', $booking->check_out_time->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-15 10:20:00', $booking->payment_expires_at->format('Y-m-d H:i:s'));

        $this->assertDatabaseHas('customers', [
            'email' => 'andi@gmail.com',
        ]);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'booking_status' => 'Pending',
            'payment_status' => 'Pending',
            'total_price' => 300000,
            'source' => 'Website',
            'midtrans_snap_token' => 'snap-token',
        ]);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $request['transaction_details']['gross_amount'] === 300000
            && $request['enabled_payments'] === ['bank_transfer']
            && $request['callbacks']['finish'] === route('customer.success', ['order_id' => $booking->midtrans_order_id])
            && $request['callbacks']['error'] === route('customer.success', ['order_id' => $booking->midtrans_order_id])
            && $request['transaction_details']['order_id'] === $booking->midtrans_order_id);
    }

    public function test_customer_booking_rejects_check_in_time_that_is_not_in_the_future(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        Http::preventStrayRequests();
        $room = $this->createRoom('110', 'King');

        $this->postJson('/bookings', $this->bookingPayload($room, [
            'booking_type' => 'Short Time 5 Jam',
            'duration_hours' => 5,
            'check_in_date' => '2026-10-15',
            'check_in_time' => '10:00',
        ]))->assertUnprocessable()->assertJsonValidationErrors('check_in_time');

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_check_in_passed_is_compared_per_minute_in_jakarta(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:45', 'Asia/Jakarta'));

        $this->assertTrue(AvailabilityService::hasCheckInPassed('2026-10-15', '10:00'));
        $this->assertFalse(AvailabilityService::hasCheckInPassed('2026-10-15', '10:01'));
        $this->assertFalse(AvailabilityService::hasCheckInPassed('2026-10-16', '00:00'));
    }

    public function test_availability_and_checkout_reject_or_warn_about_passed_check_in(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));

        $this->getJson('/availability?date=2026-10-15&check_in_time=09:00&booking_type=Short%20Time&duration_hours=5')
            ->assertUnprocessable()
            ->assertJsonPath('errors.check_in_time.0', AvailabilityService::CHECK_IN_PASSED_MESSAGE);

        $this->get('/checkout?check_in_date=2026-10-15&check_in_time=09:00')
            ->assertOk()
            ->assertSee(AvailabilityService::CHECK_IN_PASSED_MESSAGE);
    }

    public function test_checkout_page_has_legal_dialogs_outside_form(): void
    {
        $html = $this->get('/checkout')->assertOk()->getContent();

        $this->assertStringContainsString('id="termsModal"', $html);
        $this->assertStringContainsString('id="privacyModal"', $html);
        $this->assertStringNotContainsString('href="#"', $html);
        $this->assertLessThan(strpos($html, 'id="termsModal"'), strrpos($html, '</form>'));
    }

    public function test_home_shows_new_destinations(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('Stasiun Tugu')
            ->assertSee('Benteng Vredeburg')
            ->assertDontSee('Parangtritis')
            ->assertDontSee('Bandara YIA');
    }

    public function test_customer_booking_accepts_check_in_twenty_minutes_away(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));

        $this->fakeMidtransPayment();
        $room = $this->createRoom('112', 'King');

        $this->postJson('/bookings', $this->bookingPayload($room, [
            'booking_type' => 'Short Time 5 Jam',
            'duration_hours' => 5,
            'check_in_date' => '2026-10-15',
            'check_in_time' => '10:20',
        ]))->assertCreated();

        $booking = Booking::query()->firstOrFail();
        $this->assertSame('2026-10-15 10:20:00', $booking->payment_expires_at->format('Y-m-d H:i:s'));
    }

    public function test_payment_deadline_is_twenty_minutes_when_check_in_is_far_enough(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        $this->fakeMidtransPayment();
        $room = $this->createRoom('111', 'King');

        $this->postJson('/bookings', $this->bookingPayload($room, [
            'booking_type' => 'Short Time 5 Jam',
            'duration_hours' => 5,
            'check_in_date' => '2026-10-15',
            'check_in_time' => '10:30',
        ]))->assertCreated();

        $booking = Booking::query()->firstOrFail();
        $this->assertTrue($booking->payment_expires_at->equalTo(now()->addMinutes(20)));
    }

    public function test_customer_cannot_create_booking_with_qris(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        Http::preventStrayRequests();
        $room = $this->createRoom('109', 'King');

        $response = $this->postJson('/bookings', $this->bookingPayload($room, [
            'payment_method' => 'QRIS',
        ]));

        $response->assertUnprocessable()
            ->assertJsonPath('errors.payment_method.0', 'Pembayaran customer hanya tersedia melalui transfer bank / Virtual Account.');
        $this->assertDatabaseCount('bookings', 0);
    }

    #[TestWith(['invalid-email-string'])]
    #[TestWith(['user@'])]
    #[TestWith(['user@domain-tidak-ada-xyz123.com'])]
    #[TestWith(['user@mial.com'])]
    #[TestWith(['user@moal.com'])]
    public function test_customer_booking_rejects_invalid_email_without_saving_data(string $email): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        Http::preventStrayRequests();
        $room = $this->createRoom('107', 'King');

        $response = $this->postJson('/bookings', $this->bookingPayload($room, [
            'email' => $email,
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email' => 'Domain email tidak valid atau tidak aktif.',
            ]);

        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('bookings', 0);
    }

    #[TestWith(['081234567'])]
    #[TestWith(['0812345678901234'])]
    public function test_customer_booking_rejects_phone_number_outside_10_to_15_digits(string $phoneNumber): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        Http::preventStrayRequests();
        $room = $this->createRoom('107', 'King');

        $response = $this->postJson('/bookings', $this->bookingPayload($room, [
            'phone_number' => $phoneNumber,
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'phone_number' => 'Nomor telepon harus antara 10 sampai 15 digit.',
            ]);

        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('bookings', 0);
    }

    #[TestWith(['0812345678'])]
    #[TestWith(['081234567890123'])]
    public function test_customer_booking_accepts_phone_number_with_10_or_15_digits(string $phoneNumber): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        $this->fakeMidtransPayment();
        $room = $this->createRoom('107', 'King');

        $response = $this->postJson('/bookings', $this->bookingPayload($room, [
            'phone_number' => $phoneNumber,
        ]));

        $response->assertCreated();

        $this->assertDatabaseHas('customers', ['phone_number' => $phoneNumber]);
    }

    public function test_booking_conflict_is_rejected(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));

        $room = $this->createRoom('103', 'King');
        $customer = Customer::create([
            'customer_name' => 'Existing Customer',
            'phone_number' => '081234567899',
            'email' => 'existing@gmail.com',
        ]);

        Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-000001',
            'booking_type' => 'Full Day',
            'check_in_time' => '2026-10-16 14:00:00',
            'check_out_time' => '2026-10-17 12:00:00',
            'booking_status' => 'Confirmed',
            'payment_method' => 'Virtual Account',
            'payment_status' => 'Paid',
            'total_price' => 350000,
        ]);

        $this->assertDatabaseHas('bookings', [
            'booking_code' => 'KZN-000001',
        ]);

        $response = $this->postJson('/bookings', $this->bookingPayload($room, [
            'customer_name' => 'Budi',
            'phone_number' => '081234567891',
            'email' => 'budi@gmail.com',
            'booking_type' => 'Short Time 5 Jam',
            'check_in_date' => '2026-10-16',
            'check_in_time' => '15:00',
            'duration_hours' => 5,
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('errors.room_ids.0', 'Kamar No. 103 tidak tersedia untuk slot waktu tersebut.');

        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseMissing('customers', ['email' => 'budi@gmail.com']);
    }

    public function test_expired_pending_booking_does_not_block_room_availability(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));

        $room = $this->createRoom('104', 'Twin');
        $confirmedRoom = $this->createRoom('106', 'King');
        $customer = Customer::create([
            'customer_name' => 'Expired Guest',
            'phone_number' => '081234567899',
            'email' => 'expired@gmail.com',
        ]);

        Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-000002',
            'booking_type' => 'Full Day',
            'check_in_time' => '2026-10-16 14:00:00',
            'check_out_time' => '2026-10-17 12:00:00',
            'booking_status' => 'Pending',
            'payment_method' => 'QRIS',
            'payment_status' => 'Pending',
            'payment_expires_at' => now()->subMinute(),
            'total_price' => 300000,
        ]);

        Booking::create([
            'room_id' => $confirmedRoom->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-000003',
            'booking_type' => 'Full Day',
            'check_in_time' => '2026-10-16 14:00:00',
            'check_out_time' => '2026-10-17 12:00:00',
            'booking_status' => 'Confirmed',
            'payment_method' => 'QRIS',
            'payment_status' => 'Paid',
            'total_price' => 350000,
        ]);

        $response = $this->getJson('/availability?date=2026-10-16');

        $response->assertOk()
            ->assertJsonPath('data.0.room_status', 'Available')
            ->assertJsonPath('data.0.is_available', true)
            ->assertJsonPath('data.1.room_status', 'Booked')
            ->assertJsonPath('data.1.is_available', false)
            ->assertJsonPath('summary.available_rooms', 1);
    }

    public function test_active_pending_booking_holds_room_until_payment_expires(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        $this->fakeMidtransPayment();

        $room = $this->createRoom('104', 'Twin');

        $this->postJson('/bookings', $this->bookingPayload($room))
            ->assertCreated();

        $this->getJson('/availability?date=2026-10-16&check_in_time=14:00&booking_type=Full%20Day&duration_hours=24')
            ->assertOk()
            ->assertJsonPath('data.0.room_status', 'Booked')
            ->assertJsonPath('data.0.is_available', false)
            ->assertJsonPath('summary.available_rooms', 0);

        $this->postJson('/bookings', $this->bookingPayload($room, [
            'customer_name' => 'Budi',
            'phone_number' => '081298765432',
            'email' => 'budi@gmail.com',
        ]))
            ->assertStatus(422)
            ->assertJsonPath('errors.room_ids.0', 'Kamar No. 104 tidak tersedia untuk slot waktu tersebut.');

        $this->travel(21)->minutes();

        $this->getJson('/availability?date=2026-10-16&check_in_time=14:00&booking_type=Full%20Day&duration_hours=24')
            ->assertOk()
            ->assertJsonPath('data.0.room_status', 'Available')
            ->assertJsonPath('data.0.is_available', true)
            ->assertJsonPath('summary.available_rooms', 1);
    }

    public function test_short_time_booking_rejects_duration_other_than_five_or_eight_hours(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));

        $room = $this->createRoom('105', 'King');

        $response = $this->postJson('/bookings', $this->bookingPayload($room, [
            'booking_type' => 'Short Time 5 Jam',
            'check_in_date' => '2026-10-16',
            'check_in_time' => '14:00',
            'duration_hours' => 7,
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('errors.duration_hours.0', 'Durasi menginap harus sesuai tipe pemesanan (5 jam).');

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_rejected_midtrans_request_cancels_booking_and_releases_room(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        Http::preventStrayRequests();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'message' => 'Invalid server key',
            ], 401),
        ]);
        $room = $this->createRoom('107', 'King');

        $response = $this->postJson('/bookings', $this->bookingPayload($room));

        $response->assertServiceUnavailable()
            ->assertJsonMissingPath('data.booking.booking_code');
        $this->assertDatabaseHas('bookings', [
            'booking_status' => 'Cancelled',
            'payment_status' => 'Failed',
        ]);
    }

    public function test_booking_returns_service_unavailable_and_cancels_reservation_when_midtrans_server_key_is_missing(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        config()->set('services.midtrans.server_key', null);
        Http::preventStrayRequests();
        $room = $this->createRoom('110', 'King');

        $response = $this->postJson('/bookings', $this->bookingPayload($room));

        $response->assertServiceUnavailable()
            ->assertJsonPath('message', 'Pembayaran belum dapat dibuat. Silakan coba kembali.');
        $this->assertDatabaseHas('bookings', [
            'booking_status' => 'Cancelled',
            'payment_status' => 'Failed',
        ]);
    }

    public function test_ambiguous_midtrans_connection_failure_keeps_temporary_room_hold(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        Http::preventStrayRequests();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::failedConnection(),
        ]);
        $room = $this->createRoom('108', 'King');

        $response = $this->postJson('/bookings', $this->bookingPayload($room));

        $response->assertServiceUnavailable();
        $this->assertDatabaseHas('bookings', [
            'booking_status' => 'Pending',
            'payment_status' => 'Pending',
        ]);
    }

    public function test_second_customer_booking_for_same_room_type_and_slot_is_rejected_when_rooms_are_full(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));
        $this->fakeMidtransPayment();
        $this->createRoom('120', 'King');

        $payload = $this->bookingPayload($this->createRoom('121', 'Twin'), [
            'booking_type' => 'Short Time 5 Jam',
            'duration_hours' => 5,
            'check_in_date' => '2026-10-15',
            'check_in_time' => '12:00',
            'room_quantities' => ['King Bed' => 1],
        ]);
        unset($payload['room_ids']);

        $this->postJson('/bookings', $payload)->assertCreated();

        $this->postJson('/bookings', array_merge($payload, ['email' => 'budi@gmail.com']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('room_quantities');
        $this->assertDatabaseCount('bookings', 1);
    }

    private function fakeMidtransPayment(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token',
            ]),
        ]);
    }

    private function createRoom(string $roomNumber, string $roomType): Room
    {
        return Room::create([
            'room_number' => $roomNumber,
            'room_type' => $roomType,
            'room_status' => 'Available',
            'price_5_hours' => $roomType === 'King' ? 150000 : 130000,
            'price_8_hours' => $roomType === 'King' ? 200000 : 175000,
            'full_day_price' => $roomType === 'King' ? 350000 : 300000,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bookingPayload(Room $room, array $overrides = []): array
    {
        return array_merge([
            'room_ids' => [$room->id],
            'customer_name' => 'Andi',
            'phone_number' => '081234567890',
            'email' => 'andi@gmail.com',
            'booking_type' => 'Full Day',
            'check_in_date' => '2026-10-16',
            'check_in_time' => '14:00',
            'duration_hours' => 24,
            'payment_method' => 'Virtual Account',
            'agree_terms' => true,
        ], $overrides);
    }
}
