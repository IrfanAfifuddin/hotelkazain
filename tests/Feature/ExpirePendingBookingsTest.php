<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Room;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpirePendingBookingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_expire_pending_command_expires_only_overdue_pending_bookings(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(10, 0));

        $room = Room::create([
            'room_number' => '101',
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

        $expiredPending = Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-100001',
            'booking_type' => 'Full Day',
            'check_in_time' => '2026-10-16 14:00:00',
            'check_out_time' => '2026-10-17 12:00:00',
            'booking_status' => 'Pending',
            'payment_method' => 'Virtual Account',
            'payment_status' => 'Pending',
            'payment_expires_at' => now()->subMinutes(3),
            'total_price' => 350000,
            'source' => 'Website',
        ]);

        $activePending = Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-100002',
            'booking_type' => 'Full Day',
            'check_in_time' => '2026-10-18 14:00:00',
            'check_out_time' => '2026-10-19 12:00:00',
            'booking_status' => 'Pending',
            'payment_method' => 'Virtual Account',
            'payment_status' => 'Pending',
            'payment_expires_at' => now()->addMinutes(10),
            'total_price' => 350000,
            'source' => 'Website',
        ]);

        $pendingWithoutExpiry = Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-100003',
            'booking_type' => 'Full Day',
            'check_in_time' => '2026-10-20 14:00:00',
            'check_out_time' => '2026-10-21 12:00:00',
            'booking_status' => 'Pending',
            'payment_method' => 'Cash',
            'payment_status' => 'Pending',
            'payment_expires_at' => null,
            'total_price' => 350000,
            'source' => 'Offline',
        ]);

        $confirmedBooking = Booking::create([
            'room_id' => $room->id,
            'customer_id' => $customer->id,
            'booking_code' => 'KZN-100004',
            'booking_type' => 'Full Day',
            'check_in_time' => '2026-10-22 14:00:00',
            'check_out_time' => '2026-10-23 12:00:00',
            'booking_status' => 'Confirmed',
            'payment_method' => 'Virtual Account',
            'payment_status' => 'Paid',
            'payment_expires_at' => now()->subHour(),
            'total_price' => 350000,
            'source' => 'Website',
        ]);

        $this->artisan('bookings:expire-pending')
            ->expectsOutput('Expired 1 pending booking(s).')
            ->assertExitCode(0);

        $this->assertDatabaseHas('bookings', [
            'id' => $expiredPending->id,
            'booking_status' => 'Expired',
            'payment_status' => 'Expired',
        ]);

        $this->assertDatabaseHas('bookings', [
            'id' => $activePending->id,
            'booking_status' => 'Pending',
            'payment_status' => 'Pending',
        ]);

        $this->assertDatabaseHas('bookings', [
            'id' => $pendingWithoutExpiry->id,
            'booking_status' => 'Pending',
            'payment_status' => 'Pending',
        ]);

        $this->assertDatabaseHas('bookings', [
            'id' => $confirmedBooking->id,
            'booking_status' => 'Confirmed',
            'payment_status' => 'Paid',
        ]);
    }

    public function test_expire_pending_command_is_scheduled_every_minute(): void
    {
        $events = collect(app(Schedule::class)->events());

        $scheduledEvent = $events->first(
            fn (Event $event): bool => str_contains((string) $event->command, 'bookings:expire-pending'),
        );

        $this->assertNotNull($scheduledEvent);
        $this->assertSame('* * * * *', $scheduledEvent->expression);
    }
}
