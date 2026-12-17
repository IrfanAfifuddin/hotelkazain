<?php

use App\Models\Booking;
use App\Models\Room;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('bookings:expire-pending', function () {
    $expiredCount = Booking::query()
        ->where('booking_status', 'Pending')
        ->where('payment_status', 'Pending')
        ->whereNotNull('payment_expires_at')
        ->where('payment_expires_at', '<=', now()->subMinutes(2))
        ->update([
            'booking_status' => 'Expired',
            'payment_status' => 'Expired',
        ]);

    $this->info("Expired {$expiredCount} pending booking(s).");
})->purpose('Expire pending bookings whose payment deadline has passed');

// Sync room status every minute
Schedule::call(function () {
    Booking::finishDueBookings();
    Booking::startDueBookings();

    Room::chunkById(100, function ($rooms) {
        foreach ($rooms as $room) {
            $room->syncStatus();
        }
    });
})->everyMinute()->name('rooms.sync-status')->withoutOverlapping();

Schedule::command('bookings:expire-pending')->everyMinute()->withoutOverlapping();
