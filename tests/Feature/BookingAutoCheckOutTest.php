<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BookingAutoCheckOutTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-21 06:00:00', 'Asia/Jakarta'));

        $this->room = $this->makeRoom('101');
        $this->customer = Customer::create([
            'customer_name' => 'Budi Santoso',
            'phone_number' => '081234567890',
            'email' => 'budi@gmail.com',
        ]);
    }

    protected function tearDown(): void
    {
        Booking::flushEventListeners();
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_booking_checks_out_exactly_at_check_out_time(): void
    {
        $booking = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 06:00:00');

        $this->assertSame(1, Booking::finishDueBookings());

        $this->assertSame('Check-out', $booking->fresh()->booking_status);
        $this->assertSame('2026-10-21 06:00:00', $this->pivotCheckout($booking, $this->room));
    }

    public function test_overdue_booking_uses_check_out_time_not_scheduler_time(): void
    {
        $booking = $this->makeBooking($this->room, 'Check-in', '2026-10-20 23:00:00', '2026-10-21 04:00:00');

        Booking::finishDueBookings();

        $this->assertSame('Check-out', $booking->fresh()->booking_status);
        $this->assertSame('2026-10-21 04:00:00', $this->pivotCheckout($booking, $this->room));
        $this->assertSame('2026-10-21 04:00:00', $booking->fresh()->check_out_time->format('Y-m-d H:i:s'));
    }

    public function test_booking_before_check_out_time_is_untouched(): void
    {
        $booking = $this->makeBooking($this->room, 'Check-in', '2026-10-21 05:00:00', '2026-10-21 10:00:00');

        $this->assertSame(0, Booking::finishDueBookings());

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
        $this->assertNull($this->pivotCheckout($booking, $this->room));
    }

    public function test_freshly_extended_booking_is_not_checked_out(): void
    {
        $booking = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 06:00:00');

        $this->actingAs($this->makeUser('Admin'))
            ->post(route('admin.pemesanan.extend.store', $booking), [
                'extension_type' => 'Short Time',
                'duration_hours' => 5,
                'payment_method' => 'Cash',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Booking::finishDueBookings());

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
        $this->assertSame('2026-10-21 11:00:00', $booking->fresh()->check_out_time->format('Y-m-d H:i:s'));
    }

    public function test_multi_room_fills_only_null_checked_out_at_and_keeps_existing_values(): void
    {
        $second = $this->makeRoom('102');
        $booking = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 05:30:00');
        $booking->rooms()->attach($second->id, ['price' => 150000, 'checked_out_at' => Carbon::parse('2026-10-21 04:00:00', 'Asia/Jakarta')]);

        Booking::finishDueBookings();

        $this->assertSame('Check-out', $booking->fresh()->booking_status);
        $this->assertSame('2026-10-21 05:30:00', $this->pivotCheckout($booking, $this->room));
        $this->assertSame('2026-10-21 04:00:00', $this->pivotCheckout($booking, $second));
        $this->assertSame('2026-10-21 05:30:00', $booking->fresh()->check_out_time->format('Y-m-d H:i:s'));
    }

    public function test_legacy_booking_without_pivot_rows_still_checks_out(): void
    {
        $booking = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 05:00:00', withPivot: false);

        $this->assertSame(1, Booking::finishDueBookings());

        $this->assertSame('Check-out', $booking->fresh()->booking_status);
    }

    public function test_running_twice_is_idempotent(): void
    {
        $booking = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 05:00:00');

        $this->assertSame(1, Booking::finishDueBookings());
        $this->assertSame(0, Booking::finishDueBookings());

        $this->assertSame('2026-10-21 05:00:00', $this->pivotCheckout($booking, $this->room));
    }

    public function test_confirmed_and_other_statuses_are_never_checked_out(): void
    {
        $untouched = [];

        foreach (['Confirmed', 'Pending', 'Expired', 'Cancelled', 'Check-out'] as $index => $status) {
            $untouched[$status] = $this->makeBooking($this->makeRoom('2'.$index), $status, '2026-10-20 01:00:00', '2026-10-20 05:00:00');
        }

        $this->assertSame(0, Booking::finishDueBookings());

        foreach ($untouched as $status => $booking) {
            $this->assertSame($status, $booking->fresh()->booking_status);
        }
    }

    public function test_one_failing_booking_does_not_stop_others(): void
    {
        $first = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 05:00:00');
        $second = $this->makeBooking($this->makeRoom('102'), 'Check-in', '2026-10-21 01:00:00', '2026-10-21 05:00:00');

        $failingId = $first->id;
        Booking::updating(function (Booking $booking) use ($failingId): void {
            if ($booking->id === $failingId) {
                throw new \RuntimeException('boom');
            }
        });

        $this->assertSame(1, Booking::finishDueBookings());

        $this->assertSame('Check-in', $first->fresh()->booking_status);
        $this->assertNull($this->pivotCheckout($first, $this->room));
        $this->assertSame('Check-out', $second->fresh()->booking_status);
    }

    public function test_room_is_cleaning_within_first_hour_after_check_out(): void
    {
        $this->room->update(['room_status' => 'Occupied']);
        $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 05:30:00');

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('Cleaning', $this->room->fresh()->room_status);
        $this->assertSame('Cleaning', $this->room->fresh()->computed_status);
    }

    public function test_room_is_available_after_one_hour_of_cleaning(): void
    {
        $this->room->update(['room_status' => 'Occupied']);
        $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 04:30:00');

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('Available', $this->room->fresh()->room_status);
        $this->assertSame('Available', $this->room->fresh()->computed_status);
    }

    public function test_back_to_back_booking_ends_a_and_starts_b_with_occupied_room_and_extend_button(): void
    {
        $a = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 06:00:00', 'KZN-111111');
        $b = $this->makeBooking($this->room, 'Confirmed', '2026-10-21 06:00:00', '2026-10-21 11:00:00', 'KZN-222222');

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('Check-out', $a->fresh()->booking_status);
        $this->assertSame('Check-in', $b->fresh()->booking_status);
        $this->assertSame('Occupied', $this->room->fresh()->room_status);
        $this->assertSame('Occupied', $this->room->fresh()->computed_status);

        $this->actingAs($this->makeUser('Admin'))
            ->get(route('admin.status-kamar.index'))
            ->assertSee('Extend Pemesanan')
            ->assertSee(route('admin.pemesanan.extend.create', $b), false);
    }

    public function test_early_checked_out_room_of_active_multi_room_booking_is_not_occupied(): void
    {
        $second = $this->makeRoom('102');
        $booking = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 10:00:00');
        $booking->rooms()->attach($second->id, ['price' => 150000, 'checked_out_at' => Carbon::parse('2026-10-21 05:30:00', 'Asia/Jakarta')]);
        $second->update(['room_status' => 'Cleaning']);

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
        $this->assertSame('Occupied', $this->room->fresh()->computed_status);
        $this->assertSame('Cleaning', $second->fresh()->room_status);
        $this->assertSame('Cleaning', $second->fresh()->computed_status);

        Carbon::setTestNow(Carbon::parse('2026-10-21 07:00:00', 'Asia/Jakarta'));
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('Available', $second->fresh()->room_status);
        $this->assertSame('Available', $second->fresh()->computed_status);
        $this->assertSame('Occupied', $this->room->fresh()->room_status);
    }

    public function test_next_booking_on_early_checked_out_room_makes_it_occupied_again(): void
    {
        $second = $this->makeRoom('102');
        $a = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 10:00:00', 'KZN-111111');
        $a->rooms()->attach($second->id, ['price' => 150000, 'checked_out_at' => Carbon::parse('2026-10-21 05:30:00', 'Asia/Jakarta')]);
        $c = $this->makeBooking($second, 'Confirmed', '2026-10-21 06:00:00', '2026-10-21 11:00:00', 'KZN-333333');

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('Check-in', $c->fresh()->booking_status);
        $this->assertSame('Occupied', $second->fresh()->room_status);
        $this->assertSame('Occupied', $second->fresh()->computed_status);
        $this->assertSame('Occupied', $this->room->fresh()->computed_status);
    }

    public function test_manual_cleaning_keeps_priority_when_next_booking_starts(): void
    {
        $this->room->update([
            'room_status' => 'Cleaning',
            'cleaning_started_at' => Carbon::parse('2026-10-21 05:30:00', 'Asia/Jakarta'),
            'cleaning_finished_at' => null,
        ]);
        $booking = $this->makeBooking($this->room, 'Confirmed', '2026-10-21 06:00:00', '2026-10-21 11:00:00');

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
        $this->assertSame('Cleaning', $this->room->fresh()->room_status);
        $this->assertSame('Cleaning', $this->room->fresh()->computed_status);
    }

    public function test_scheduler_runs_check_out_before_check_in_before_room_sync(): void
    {
        $this->room->update(['room_status' => 'Occupied']);
        $a = $this->makeBooking($this->room, 'Check-in', '2026-10-21 01:00:00', '2026-10-21 06:00:00', 'KZN-111111');

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('Check-out', $a->fresh()->booking_status);
        $this->assertSame('Cleaning', $this->room->fresh()->room_status);
    }

    private function pivotCheckout(Booking $booking, Room $room): ?string
    {
        $value = DB::table('booking_rooms')
            ->where('booking_id', $booking->id)
            ->where('room_id', $room->id)
            ->value('checked_out_at');

        return $value === null ? null : Carbon::parse($value)->format('Y-m-d H:i:s');
    }

    private function makeUser(string $role): User
    {
        return User::create([
            'user_name' => $role.' Hotel',
            'username' => strtolower($role).'_hotel',
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function makeRoom(string $number): Room
    {
        return Room::create([
            'room_number' => $number,
            'room_type' => 'King',
            'room_status' => 'Available',
            'price_5_hours' => 150000,
            'price_8_hours' => 200000,
            'full_day_price' => 350000,
        ]);
    }

    private function makeBooking(
        Room $room,
        string $status,
        string $in = '2026-10-21 01:00:00',
        string $out = '2026-10-21 05:00:00',
        ?string $code = null,
        bool $withPivot = true,
    ): Booking {
        $booking = Booking::create([
            'room_id' => $room->id,
            'customer_id' => $this->customer->id,
            'booking_code' => $code ?? 'KZN-'.random_int(100000, 799999),
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => Carbon::parse($in, 'Asia/Jakarta'),
            'check_out_time' => Carbon::parse($out, 'Asia/Jakarta'),
            'booking_status' => $status,
            'total_price' => 150000,
            'source' => 'Offline',
        ]);

        if ($withPivot) {
            $booking->rooms()->attach($room->id, ['price' => 150000]);
        }

        return $booking;
    }
}
