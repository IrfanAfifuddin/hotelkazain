<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoomControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_receptionist_see_room_counts_and_status_buttons_for_all_rooms(): void
    {
        $now = Carbon::now('Asia/Jakarta');

        // Create a customer for bookings
        $customer = Customer::create([
            'customer_name' => 'Test Customer',
            'phone_number' => '081234567890',
            'email' => 'test@gmail.com',
        ]);

        // Create 12 rooms
        foreach (range(1, 12) as $i) {
            $roomNumber = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            Room::create([
                'room_number' => $roomNumber,
                'room_type' => 'King',
                'room_status' => 'Available', // Initial status, will be computed
                'price_5_hours' => 150000,
                'price_8_hours' => 200000,
                'full_day_price' => 350000,
            ]);
        }

        // Create bookings to match expected computed statuses:
        // Rooms 01-08: Available (no active bookings)
        // Rooms 09-11: Occupied (active booking, check-in <= now < check-out)
        // Room 12: Cleaning (recent check-out within 1 hour)

        foreach (range(9, 11) as $i) {
            $roomNumber = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $room = Room::where('room_number', $roomNumber)->first();

            Booking::create([
                'room_id' => $room->id,
                'customer_id' => $customer->id,
                'booking_code' => 'KZN-TEST-'.str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'booking_type' => 'Full Day',
                'check_in_time' => $now->copy()->subHours(2),
                'check_out_time' => $now->copy()->addHours(2),
                'booking_status' => 'Check-in',
                'payment_method' => 'Cash',
                'payment_status' => 'Paid',
                'total_price' => 350000,
                'source' => 'Offline',
            ]);
        }

        // Room 12: Cleaning (check-out was 30 minutes ago)
        $room12 = Room::where('room_number', '12')->first();
        Booking::create([
            'room_id' => $room12->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-TEST-CLEANING',
            'booking_type' => 'Full Day',
            'check_in_time' => $now->copy()->subHours(26),
            'check_out_time' => $now->copy()->subMinutes(30),
            'booking_status' => 'Check-out',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'total_price' => 350000,
            'source' => 'Offline',
        ]);

        $usersAndRoutes = [
            [User::factory()->create(['role' => 'Admin']), 'admin.status-kamar.index'],
            [User::factory()->create(['role' => 'Receptionist']), 'receptionist.status-kamar.index'],
        ];

        foreach ($usersAndRoutes as [$user, $routeName]) {
            $response = $this->actingAs($user)->get(route($routeName));

            $response->assertOk();
            $response->assertSee('12 dari 12 kamar');
            $response->assertSee('aria-label="Tersedia: 8 kamar"', false);
            $response->assertSee('aria-label="Terisi: 3 kamar"', false);
            $response->assertSee('aria-label="Cleaning: 1 kamar"', false);
            $response->assertDontSee('<select name="room_status"', false);

            foreach (range(1, 12) as $roomNumber) {
                $formattedRoomNumber = str_pad((string) $roomNumber, 2, '0', STR_PAD_LEFT);
                $response->assertSee('Kamar '.$formattedRoomNumber);
                $response->assertSee('name="room_status"', false);
                $response->assertSee('value="Available"', false);
                $response->assertSee('value="Occupied"', false);
                $response->assertSee('value="Cleaning"', false);
            }

            $response->assertSee("onsubmit=\"return confirm('Apakah Anda yakin ingin mengubah status kamar ini?')\"", false);
            $response->assertSee('data-room-status-blocked', false);
            $response->assertSee('data-blocked-message="Tidak dapat mengubah status menjadi Terisi karena tidak ada booking aktif."', false);
        }
    }

    public function test_room_status_cannot_be_changed_to_cleaning_while_guest_is_active(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $room = Room::create([
            'room_number' => '99',
            'room_type' => 'Deluxe',
            'room_status' => 'Occupied',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);

        $customer = Customer::create([
            'customer_name' => 'Active Guest',
            'phone_number' => '081234567890',
            'email' => 'active@gmail.com',
        ]);

        $booking = Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'user_id' => $admin->id,
            'booking_code' => 'BK-TEST-ACTIVE',
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => now('Asia/Jakarta')->subHour(),
            'check_out_time' => now('Asia/Jakarta')->addHours(2),
            'booking_status' => 'Check-in',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'total_price' => 150000,
            'source' => 'Offline',
        ]);

        $response = $this->actingAs($admin)->patch(route('admin.status-kamar.update', $room), [
            'room_status' => 'Available',
        ]);

        $response->assertRedirect(route('admin.status-kamar.index'));
        $response->assertSessionHas('success');

        // Kamar masuk masa Cleaning dulu (bukan langsung Available), karena check-out baru terjadi.
        $this->assertEquals('Cleaning', $room->fresh()->room_status);
        $this->assertEquals('Check-out', $booking->fresh()->booking_status);
        $this->assertNotNull($booking->fresh()->check_out_time);
    }

    public function test_admin_sees_error_when_marking_room_occupied_without_active_booking(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $room = Room::create([
            'room_number' => '97',
            'room_type' => 'Deluxe',
            'room_status' => 'Available',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);

        $response = $this->actingAs($admin)
            ->followingRedirects()
            ->patch(route('admin.status-kamar.update', $room), [
                'room_status' => 'Occupied',
            ]);

        $response->assertOk()
            ->assertSee('Tidak dapat mengubah status menjadi Terisi karena tidak ada booking aktif.');
        $this->assertSame('Available', $room->fresh()->room_status);
    }

    public function test_receptionist_sees_error_when_marking_room_occupied_without_active_booking(): void
    {
        $receptionist = User::factory()->create(['role' => 'Receptionist']);
        $room = Room::create([
            'room_number' => '96',
            'room_type' => 'Deluxe',
            'room_status' => 'Available',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);

        $response = $this->actingAs($receptionist)
            ->followingRedirects()
            ->patch(route('receptionist.status-kamar.update', $room), [
                'room_status' => 'Occupied',
            ]);

        $response->assertOk()
            ->assertSee('Tidak dapat mengubah status menjadi Terisi karena tidak ada booking aktif.');
        $this->assertSame('Available', $room->fresh()->room_status);
    }

    public function test_cleaning_room_can_be_marked_available_before_one_hour_and_new_checkout_cleans_again(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $room = Room::create([
            'room_number' => '94',
            'room_type' => 'Deluxe',
            'room_status' => 'Cleaning',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);
        $customer = Customer::create([
            'customer_name' => 'Tamu',
            'phone_number' => '081234567890',
            'email' => 'tamu94@gmail.com',
        ]);
        $now = Carbon::now('Asia/Jakarta');

        $makeBooking = fn (string $code, Carbon $checkIn, Carbon $checkOut, string $status): Booking => Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'booking_code' => $code,
            'booking_type' => 'Full Day',
            'check_in_time' => $checkIn,
            'check_out_time' => $checkOut,
            'booking_status' => $status,
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'total_price' => 200000,
        ]);

        $makeBooking('KZN-CLEAN-1', $now->copy()->subHours(5), $now->copy()->subMinutes(10), 'Check-out');
        $this->assertSame('Cleaning', $room->fresh()->computed_status);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $room), ['room_status' => 'Available'])
            ->assertRedirect();

        $room = $room->fresh();
        $this->assertSame('Available', $room->room_status);
        $this->assertNotNull($room->cleaning_finished_at);
        $this->assertSame('Available', $room->computed_status);
        $this->assertNull($room->cleaning_ends_at);

        $this->travel(5)->minutes();
        $makeBooking('KZN-CLEAN-2', Carbon::now('Asia/Jakarta')->subHours(5), Carbon::now('Asia/Jakarta')->subMinute(), 'Check-out');
        $this->assertSame('Cleaning', $room->fresh()->computed_status);
    }

    public function test_available_room_can_be_marked_cleaning_without_time_limit_until_marked_done(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $room = Room::create([
            'room_number' => '91',
            'room_type' => 'Deluxe',
            'room_status' => 'Available',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $room), ['room_status' => 'Cleaning'])
            ->assertRedirect();

        $room = $room->fresh();
        $this->assertSame('Cleaning', $room->computed_status);
        $this->assertNull($room->cleaning_ends_at);

        $this->travel(5)->hours();
        $this->assertSame('Cleaning', $room->fresh()->computed_status);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $room), ['room_status' => 'Available'])
            ->assertRedirect();

        $room = $room->fresh();
        $this->assertNull($room->cleaning_started_at);
        $this->assertSame('Available', $room->computed_status);
    }

    public function test_stale_cleaning_column_does_not_block_room_after_cleaning_window(): void
    {
        $room = Room::create([
            'room_number' => '93',
            'room_type' => 'Deluxe',
            'room_status' => 'Cleaning',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);

        $this->assertSame('Available', $room->fresh()->computed_status);
    }

    public function test_room_after_early_checkout_is_cleaning_then_available_for_booking_when_marked_done(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $room = $this->createRoomWithActiveBooking('92', $admin);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $room), ['room_status' => 'Available']);
        $this->assertSame('Cleaning', $room->fresh()->computed_status);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $room), ['room_status' => 'Available'])
            ->assertRedirect();

        $room = $room->fresh();
        $this->assertSame('Available', $room->room_status);
        $this->assertSame('Available', $room->computed_status);
        $this->assertNull($room->cleaning_ends_at);

        $this->actingAs($admin)
            ->getJson(route('admin.pemesanan.available-rooms', [
                'booking_type' => 'Short Time 5 Jam',
                'check_in_time' => Carbon::now('Asia/Jakarta')->addMinutes(5)->format('Y-m-d H:i:s'),
            ]))
            ->assertOk()
            ->assertJsonFragment(['room_number' => '92', 'is_available' => true]);
    }

    public function test_admin_can_early_checkout_occupied_room(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $room = $this->createRoomWithActiveBooking('95', $admin);
        $booking = Booking::where('room_id', $room->id)->first();

        $response = $this->actingAs($admin)
            ->followingRedirects()
            ->patch(route('admin.status-kamar.update', $room), [
                'room_status' => 'Available',
            ]);

        $response->assertOk()
            ->assertSee('Early check-out berhasil');
        $this->assertSame('Cleaning', $room->fresh()->room_status);
        $this->assertSame('Check-out', $booking->fresh()->booking_status);
    }

    public function test_receptionist_can_early_checkout_occupied_room(): void
    {
        $receptionist = User::factory()->create(['role' => 'Receptionist']);
        $room = $this->createRoomWithActiveBooking('94', $receptionist);
        $booking = Booking::where('room_id', $room->id)->first();

        $response = $this->actingAs($receptionist)
            ->followingRedirects()
            ->patch(route('receptionist.status-kamar.update', $room), [
                'room_status' => 'Available',
            ]);

        $response->assertOk()
            ->assertSee('Early check-out berhasil');
        $this->assertSame('Cleaning', $room->fresh()->room_status);
        $this->assertSame('Check-out', $booking->fresh()->booking_status);
    }

    public function test_status_update_returns_json_validation_error_for_json_requests(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $room = Room::create([
            'room_number' => '93',
            'room_type' => 'Deluxe',
            'room_status' => 'Available',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);

        $response = $this->actingAs($admin)
            ->patchJson(route('admin.status-kamar.update', $room), [
                'room_status' => 'Occupied',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['room_status'])
            ->assertJsonPath('errors.room_status.0', 'Tidak dapat mengubah status menjadi Terisi karena tidak ada booking aktif.');
        $this->assertSame('Available', $room->fresh()->room_status);
    }

    public function test_editing_booking_keeps_checked_out_room_marker_and_shows_it_in_booking_list(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $primaryRoom = $this->createRoomWithActiveBooking('71', $admin);
        $secondRoom = Room::create([
            'room_number' => '70',
            'room_type' => 'Deluxe',
            'room_status' => 'Available',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);
        $booking = Booking::where('room_id', $primaryRoom->id)->with('customer')->first();
        $booking->rooms()->attach([
            $primaryRoom->id => ['price' => 100000],
            $secondRoom->id => ['price' => 100000],
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $secondRoom), ['room_status' => 'Available']);

        $this->actingAs($admin)
            ->get(route('admin.pemesanan.index'))
            ->assertOk()
            ->assertSee('Sudah check-out: 70');

        $this->actingAs($admin)
            ->putJson(route('admin.pemesanan.update', $booking), [
                'customer_name' => 'Tamu Uji Coba',
                'phone_number' => $booking->customer->phone_number,
                'email' => $booking->customer->email,
                'room_ids' => [$primaryRoom->id, $secondRoom->id],
                'booking_type' => 'Short Time 5 Jam',
                'check_in_time' => $booking->check_in_time->format('Y-m-d H:i:s'),
                'check_out_time' => $booking->check_out_time->format('Y-m-d H:i:s'),
                'booking_status' => 'Check-in',
                'payment_status' => 'Paid',
                'payment_method' => 'Cash',
                'number_of_guests' => 1,
            ])
            ->assertRedirect(route('admin.pemesanan.index'));

        $this->assertNotNull($booking->rooms()->whereKey($secondRoom->id)->first()->pivot->checked_out_at);
        $this->assertNull($booking->rooms()->whereKey($primaryRoom->id)->first()->pivot->checked_out_at);
        $this->assertSame('Occupied', $primaryRoom->fresh()->computed_status);
        $this->assertNotSame('Occupied', $secondRoom->fresh()->computed_status);
    }

    public function test_extend_after_one_room_checked_out_only_charges_active_rooms(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $primaryRoom = $this->createRoomWithActiveBooking('81', $admin);
        $secondRoom = Room::create([
            'room_number' => '80',
            'room_type' => 'Deluxe',
            'room_status' => 'Available',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);
        $booking = Booking::where('room_id', $primaryRoom->id)->first();
        $booking->rooms()->attach([
            $primaryRoom->id => ['price' => 100000],
            $secondRoom->id => ['price' => 100000],
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $secondRoom), ['room_status' => 'Available']);

        $this->actingAs($admin)
            ->post(route('admin.status-kamar.extend', $primaryRoom), ['hours' => 5])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('booking_extensions', [
            'booking_id' => $booking->id,
            'amount' => 100000,
        ]);
    }

    public function test_second_room_of_multi_room_booking_is_shown_occupied_and_can_early_checkout(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $primaryRoom = $this->createRoomWithActiveBooking('91', $admin);
        $secondRoom = Room::create([
            'room_number' => '90',
            'room_type' => 'Deluxe',
            'room_status' => 'Available',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);
        $booking = Booking::where('room_id', $primaryRoom->id)->first();
        $booking->rooms()->attach([
            $primaryRoom->id => ['price' => 100000],
            $secondRoom->id => ['price' => 100000],
        ]);

        $this->assertSame('Occupied', $secondRoom->fresh()->computed_status);
        $this->assertSame($booking->id, $secondRoom->fresh()->active_booking?->id);

        $this->actingAs($admin)
            ->get(route('admin.status-kamar.index'))
            ->assertOk()
            ->assertSee('Terisi')
            ->assertSee('Early check-out hanya untuk Kamar 90', false);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $secondRoom), ['room_status' => 'Available'])
            ->assertSessionHas('success');

        $this->assertSame('Check-in', $booking->fresh()->booking_status);
        $this->assertSame('Occupied', $primaryRoom->fresh()->computed_status);
        $this->assertSame('Cleaning', $secondRoom->fresh()->room_status);
        $this->assertSame('Cleaning', $secondRoom->fresh()->computed_status);
        $this->assertNotNull($secondRoom->fresh()->cleaning_ends_at);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $secondRoom), ['room_status' => 'Available'])
            ->assertRedirect();
        $this->assertSame('Available', $secondRoom->fresh()->computed_status);
        $this->assertSame('Occupied', $primaryRoom->fresh()->computed_status);

        $this->actingAs($admin)
            ->getJson(route('admin.pemesanan.available-rooms', [
                'booking_type' => 'Short Time 5 Jam',
                'check_in_time' => Carbon::now('Asia/Jakarta')->addMinute()->format('Y-m-d H:i:s'),
            ]))
            ->assertOk()
            ->assertJsonFragment(['room_number' => '90', 'is_available' => true])
            ->assertJsonFragment(['room_number' => '91', 'is_available' => false]);

        $this->actingAs($admin)
            ->patch(route('admin.status-kamar.update', $primaryRoom), ['room_status' => 'Available'])
            ->assertSessionHas('success');

        $this->assertSame('Check-out', $booking->fresh()->booking_status);
        $this->assertSame('Cleaning', $primaryRoom->fresh()->computed_status);
    }

    private function createRoomWithActiveBooking(string $roomNumber, User $user): Room
    {
        $room = Room::create([
            'room_number' => $roomNumber,
            'room_type' => 'Deluxe',
            'room_status' => 'Occupied',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);
        $customer = Customer::create([
            'customer_name' => 'Active Guest '.$roomNumber,
            'phone_number' => '081234567890',
            'email' => 'active'.$roomNumber.'@gmail.com',
        ]);
        Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'user_id' => $user->id,
            'booking_code' => 'BK-TEST-'.$roomNumber,
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => now('Asia/Jakarta')->subHour(),
            'check_out_time' => now('Asia/Jakarta')->addHours(2),
            'booking_status' => 'Check-in',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'total_price' => 150000,
            'source' => 'Offline',
        ]);

        return $room;
    }

    public function test_room_status_can_be_changed_to_available_when_booking_has_checked_out(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $room = Room::create([
            'room_number' => '98',
            'room_type' => 'Deluxe',
            'room_status' => 'Occupied',
            'price_5_hours' => 100000,
            'price_8_hours' => 150000,
            'full_day_price' => 200000,
        ]);

        $customer = Customer::create([
            'customer_name' => 'Past Guest',
            'phone_number' => '081234567890',
            'email' => 'past@gmail.com',
        ]);

        Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'user_id' => $admin->id,
            'booking_code' => 'BK-TEST-PAST',
            'booking_type' => 'Short Time 5 Jam',
            'check_in_time' => now('Asia/Jakarta')->subHours(5),
            'check_out_time' => now('Asia/Jakarta')->subHours(2),
            'booking_status' => 'Check-out',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'total_price' => 150000,
            'source' => 'Offline',
        ]);

        $response = $this->actingAs($admin)->patch(route('admin.status-kamar.update', $room), [
            'room_status' => 'Available',
        ]);

        $response->assertRedirect(route('admin.status-kamar.index'));
        $response->assertSessionHas('success');

        $this->assertEquals('Available', $room->fresh()->room_status);
    }
}
