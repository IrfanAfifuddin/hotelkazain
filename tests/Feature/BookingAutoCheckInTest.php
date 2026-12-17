<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class BookingAutoCheckInTest extends TestCase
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
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_running_confirmed_booking_becomes_check_in_and_room_occupied(): void
    {
        $booking = $this->makeBooking($this->room, 'Confirmed');

        $this->assertSame(1, Booking::startDueBookings());

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
        $this->assertSame('Occupied', $this->room->fresh()->room_status);
    }

    public function test_multi_room_booking_marks_all_active_rooms_occupied_but_not_checked_out_room(): void
    {
        $second = $this->makeRoom('102');
        $released = $this->makeRoom('103');
        $booking = $this->makeBooking($this->room, 'Confirmed');
        $booking->rooms()->attach($second->id, ['price' => 150000]);
        $booking->rooms()->attach($released->id, ['price' => 150000, 'checked_out_at' => Carbon::now('Asia/Jakarta')]);

        Booking::startDueBookings();

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
        $this->assertSame('Occupied', $this->room->fresh()->room_status);
        $this->assertSame('Occupied', $second->fresh()->room_status);
        $this->assertSame('Available', $released->fresh()->room_status);
    }

    public function test_running_twice_is_idempotent(): void
    {
        $booking = $this->makeBooking($this->room, 'Confirmed');

        $this->assertSame(1, Booking::startDueBookings());
        $this->assertSame(0, Booking::startDueBookings());

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
    }

    public function test_other_statuses_and_out_of_window_bookings_are_untouched(): void
    {
        $untouched = [];

        foreach (['Pending', 'Expired', 'Cancelled', 'Check-out'] as $index => $status) {
            $untouched[$status] = $this->makeBooking($this->makeRoom('2'.$index), $status);
        }

        $future = $this->makeBooking($this->makeRoom('301'), 'Confirmed', '2026-10-21 08:00:00', '2026-10-21 12:00:00');
        $past = $this->makeBooking($this->makeRoom('302'), 'Confirmed', '2026-10-21 01:00:00', '2026-10-21 05:00:00');

        $this->assertSame(0, Booking::startDueBookings());

        foreach ($untouched as $status => $booking) {
            $this->assertSame($status, $booking->fresh()->booking_status);
        }
        $this->assertSame('Confirmed', $future->fresh()->booking_status);
        $this->assertSame('Confirmed', $past->fresh()->booking_status);
    }

    public function test_one_failing_booking_does_not_stop_others(): void
    {
        $first = $this->makeBooking($this->room, 'Confirmed');
        $second = $this->makeBooking($this->makeRoom('102'), 'Confirmed');

        $failingId = $first->id;
        Booking::updating(function (Booking $booking) use ($failingId): void {
            if ($booking->id === $failingId) {
                throw new \RuntimeException('boom');
            }
        });

        $this->assertSame(1, Booking::startDueBookings());

        $this->assertSame('Confirmed', $first->fresh()->booking_status);
        $this->assertSame('Check-in', $second->fresh()->booking_status);
    }

    public function test_scheduler_runs_auto_check_in(): void
    {
        $booking = $this->makeBooking($this->room, 'Confirmed');

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
    }

    public function test_extend_from_running_confirmed_booking_promotes_to_check_in(): void
    {
        $booking = $this->makeBooking($this->room, 'Confirmed');

        $this->actingAs($this->makeUser('Admin'))
            ->post(route('admin.pemesanan.extend.store', $booking), [
                'extension_type' => 'Short Time',
                'duration_hours' => 5,
                'payment_method' => 'Cash',
            ])
            ->assertRedirect(route('admin.pemesanan.index'))
            ->assertSessionHasNoErrors();

        $fresh = $booking->fresh();
        $this->assertSame('Check-in', $fresh->booking_status);
        $this->assertSame('2026-10-21 15:00:00', $fresh->check_out_time->format('Y-m-d H:i:s'));
        $this->assertSame('Occupied', $this->room->fresh()->room_status);
    }

    public function test_failed_extend_rolls_back_status_change(): void
    {
        $booking = $this->makeBooking($this->room, 'Confirmed');
        $this->makeBooking($this->room, 'Confirmed', '2026-10-21 10:00:00', '2026-10-21 15:00:00', 'KZN-900002');

        $this->actingAs($this->makeUser('Receptionist'))
            ->post(route('receptionist.pemesanan.extend.store', $booking), [
                'extension_type' => 'Short Time',
                'duration_hours' => 5,
                'payment_method' => 'Cash',
            ])
            ->assertSessionHasErrors('duration_hours');

        $this->assertSame('Confirmed', $booking->fresh()->booking_status);
        $this->assertSame('Available', $this->room->fresh()->room_status);
    }

    public function test_room_extend_endpoint_promotes_running_confirmed_booking(): void
    {
        $booking = $this->makeBooking($this->room, 'Confirmed');

        $this->actingAs($this->makeUser('Admin'))
            ->post(route('admin.status-kamar.extend', $this->room), ['hours' => 3])
            ->assertSessionHasNoErrors();

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
        $this->assertSame('2026-10-21 13:00:00', $booking->fresh()->check_out_time->format('Y-m-d H:i:s'));
    }

    public function test_extend_is_rejected_with_clear_message_for_ineligible_bookings(): void
    {
        $admin = $this->makeUser('Admin');

        $cases = [
            'Pending' => ['Pending', null, null, 'menunggu pembayaran'],
            'Expired' => ['Expired', null, null, 'kedaluwarsa'],
            'Cancelled' => ['Cancelled', null, null, 'dibatalkan'],
            'Check-out' => ['Check-out', null, null, 'sudah check-out'],
            'Future' => ['Confirmed', '2026-10-21 08:00:00', '2026-10-21 12:00:00', 'belum dimulai'],
            'Past' => ['Confirmed', '2026-10-21 01:00:00', '2026-10-21 05:00:00', 'sudah lewat'],
        ];

        $index = 0;
        foreach ($cases as [$status, $in, $out, $message]) {
            $booking = $this->makeBooking($this->makeRoom('4'.$index), $status, $in ?? '2026-10-21 05:00:00', $out ?? '2026-10-21 10:00:00', 'KZN-80000'.$index);
            $index++;

            $this->actingAs($admin)
                ->get(route('admin.pemesanan.extend.create', $booking))
                ->assertRedirect(route('admin.status-kamar.index'))
                ->assertSessionHasErrors('extend');

            $this->actingAs($admin)
                ->post(route('admin.pemesanan.extend.store', $booking), [
                    'extension_type' => 'Short Time',
                    'duration_hours' => 5,
                    'payment_method' => 'Cash',
                ])
                ->assertRedirect(route('admin.status-kamar.index'))
                ->assertSessionHasErrors('extend');

            $this->assertStringContainsString($message, session('errors')->first('extend'));
            $this->assertSame($status, $booking->fresh()->booking_status);
        }
    }

    public function test_rejection_message_is_visible_on_room_status_page(): void
    {
        $booking = $this->makeBooking($this->room, 'Cancelled');

        $this->followingRedirects()
            ->actingAs($this->makeUser('Admin'))
            ->get(route('admin.pemesanan.extend.create', $booking))
            ->assertSee('Pemesanan sudah dibatalkan');
    }

    public function test_extend_works_for_check_in_and_receptionist_can_open_page(): void
    {
        $booking = $this->makeBooking($this->room, 'Check-in');

        $this->actingAs($this->makeUser('Receptionist'))
            ->get(route('receptionist.pemesanan.extend.create', $booking))
            ->assertOk();
    }

    public function test_extend_button_shows_on_room_status_and_booking_list_for_running_bookings(): void
    {
        $admin = $this->makeUser('Admin');
        $booking = $this->makeBooking($this->room, 'Confirmed');

        $this->actingAs($admin)->get(route('admin.status-kamar.index'))
            ->assertSee('Extend Pemesanan')
            ->assertDontSee('Check-in Tamu');

        $this->actingAs($admin)->get(route('admin.pemesanan.index'))
            ->assertSee(route('admin.pemesanan.extend.create', $booking), false);

        $booking->update(['booking_status' => 'Check-in']);

        $this->actingAs($admin)->get(route('admin.status-kamar.index'))
            ->assertSee('Extend Pemesanan');
    }

    public function test_check_in_tamu_route_no_longer_exists(): void
    {
        $this->assertFalse(Route::has('admin.status-kamar.check-in'));
        $this->assertFalse(Route::has('receptionist.status-kamar.check-in'));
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
        string $in = '2026-10-21 05:00:00',
        string $out = '2026-10-21 10:00:00',
        ?string $code = null,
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
        $booking->rooms()->attach($room->id, ['price' => 150000]);

        return $booking;
    }
}
