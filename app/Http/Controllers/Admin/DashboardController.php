<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Room;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;

class DashboardController extends Controller
{
    /**
     * Tampilkan Dashboard Admin lengkap beserta data kamar tersedia untuk form pemesanan.
     */
    public function index(): View
    {
        $rooms = Room::query()
            ->orderBy('room_number')
            ->get();

        $today = Carbon::now('Asia/Jakarta')->toDateString();
        $now = Carbon::now('Asia/Jakarta');

        $availableRooms = $rooms;

        $occupiedCount = $rooms->filter(fn ($r) => $r->computed_status === 'Occupied')->count();
        $cleaningCount = $rooms->filter(fn ($r) => $r->computed_status === 'Cleaning')->count();
        $availableCount = $rooms->count() - $occupiedCount - $cleaningCount;
        $todayCheckInCount = Booking::whereDate('check_in_time', $today)
            ->whereIn('booking_status', ['Confirmed', 'Check-in'])
            ->count();
        $todayCheckOutCount = Booking::whereDate('check_out_time', $today)
            ->whereIn('booking_status', ['Confirmed', 'Check-in', 'Check-out'])
            ->count();
        $recentBookings = Booking::with(['customer', 'room', 'rooms'])
            ->where(function ($query) use ($today, $now) {
                $query->whereDate('check_in_time', $today)
                    ->orWhere(function ($query) use ($now) {
                        $query->where('check_in_time', '<=', $now)
                            ->where('check_out_time', '>=', $now);
                    });
            })
            ->whereIn('booking_status', ['Confirmed', 'Check-in'])
            ->orderBy('check_in_time')
            ->get();

        return view('dashboard', compact(
            'availableRooms',
            'availableCount',
            'occupiedCount',
            'cleaningCount',
            'todayCheckInCount',
            'todayCheckOutCount',
            'recentBookings'
        ));
    }
}
