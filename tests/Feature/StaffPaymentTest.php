<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_creating_midtrans_payment_for_unsupported_booking_gets_an_error_instead_of_a_server_error(): void
    {
        config(['services.midtrans.server_key' => 'test-server-key']);

        $now = Carbon::now('Asia/Jakarta');
        $customer = Customer::create([
            'customer_name' => 'Test Customer',
            'phone_number' => '081234567890',
            'email' => 'test@gmail.com',
        ]);
        $room = Room::create([
            'room_number' => '01',
            'room_type' => 'King',
            'room_status' => 'Available',
            'price_5_hours' => 150000,
            'price_8_hours' => 200000,
            'full_day_price' => 350000,
        ]);
        $booking = Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-TEST-STAFFPAY',
            'booking_type' => 'Full Day',
            'check_in_time' => $now->copy()->addHour(),
            'check_out_time' => $now->copy()->addDay(),
            'booking_status' => 'Confirmed',
            'payment_method' => 'Cash',
            'payment_status' => 'Pending',
            'total_price' => 350000,
            'source' => 'Offline',
        ]);

        foreach (['Admin' => 'admin.pemesanan.payment.create', 'Receptionist' => 'receptionist.pemesanan.payment.create'] as $role => $routeName) {
            $response = $this->actingAs(User::factory()->create(['role' => $role]))
                ->from('/previous')
                ->post(route($routeName, $booking));

            $response->assertRedirect('/previous')
                ->assertSessionHasErrors('payment');
        }
    }
}
