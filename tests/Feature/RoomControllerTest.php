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
            $response->assertSee('data-blocked-message="Tidak dapat mengubah status menjadi Tersedia karena masih ada tamu / booking aktif."', false);
        }
    }

    public function test_room_status_cannot_be_changed_to_available_when_active_booking_exists(): void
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

        Booking::create([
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
        $response->assertSessionHasErrors(['room_status']);

        $this->assertEquals('Occupied', $room->fresh()->room_status);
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

    public function test_admin_sees_error_when_marking_occupied_room_available_with_active_booking(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $room = $this->createRoomWithActiveBooking('95', $admin);

        $response = $this->actingAs($admin)
            ->followingRedirects()
            ->patch(route('admin.status-kamar.update', $room), [
                'room_status' => 'Available',
            ]);

        $response->assertOk()
            ->assertSee('Tidak dapat mengubah status menjadi Tersedia karena masih ada tamu / booking aktif.');
        $this->assertSame('Occupied', $room->fresh()->room_status);
    }

    public function test_receptionist_sees_error_when_marking_occupied_room_available_with_active_booking(): void
    {
        $receptionist = User::factory()->create(['role' => 'Receptionist']);
        $room = $this->createRoomWithActiveBooking('94', $receptionist);

        $response = $this->actingAs($receptionist)
            ->followingRedirects()
            ->patch(route('receptionist.status-kamar.update', $room), [
                'room_status' => 'Available',
            ]);

        $response->assertOk()
            ->assertSee('Tidak dapat mengubah status menjadi Tersedia karena masih ada tamu / booking aktif.');
        $this->assertSame('Occupied', $room->fresh()->room_status);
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
