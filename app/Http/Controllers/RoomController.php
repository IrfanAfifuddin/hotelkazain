<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\BookingExtension;
use App\Models\Room;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RoomController extends Controller
{
    /**
     * Tampilkan daftar status kamar (bisa diakses Admin & Resepsionis).
     * Status dihitung otomatis berdasarkan waktu check-in/check-out dan masa cleaning 1 jam.
     */
    public function index(Request $request)
    {
        $status = $request->query('status');

        $query = Room::query()->with(['bookings' => function ($q) {
            $q->whereIn('booking_status', ['Confirmed', 'Check-in', 'Check-out'])
                ->orderBy('check_in_time', 'desc');
        }])->orderBy('room_number');

        $rooms = $query->get()->map(function ($room) {
            // Compute current status on-the-fly
            $room->current_status = $room->computed_status;
            $room->cleaning_ends_at = $room->cleaning_ends_at;
            $room->active_booking = $room->active_booking;

            return $room;
        });

        if ($status && in_array($status, ['Available', 'Occupied', 'Cleaning'])) {
            $rooms = $rooms->filter(fn ($room) => $room->current_status === $status);
        }

        // Hitung statistik ruangan berdasarkan status terkomputasi
        $stats = [
            'total' => Room::count(),
            'available' => $rooms->where('current_status', 'Available')->count(),
            'occupied' => $rooms->where('current_status', 'Occupied')->count(),
            'cleaning' => $rooms->where('current_status', 'Cleaning')->count(),
        ];

        return view('rooms.index', compact('rooms', 'stats', 'status'));
    }

    /**
     * Perbarui status kamar secara manual (Misal: selesai dibersihkan jadi Available, atau early check-out).
     */
    public function updateStatus(Request $request, Room $room): RedirectResponse
    {
        $validated = $request->validate([
            'room_status' => 'required|in:Available,Occupied,Cleaning',
        ]);

        $requestedStatus = $validated['room_status'];
        $activeBooking = $room->active_booking;

        if ($requestedStatus === 'Occupied' && ! $activeBooking) {
            return $this->statusUpdateRejected(
                $request,
                'Tidak dapat mengubah status menjadi Terisi karena tidak ada booking aktif.',
            );
        }

        if (in_array($requestedStatus, ['Cleaning', 'Available'], true) && $activeBooking) {
            $now = Carbon::now('Asia/Jakarta');

            DB::transaction(function () use ($activeBooking, $room, $now): void {
                Room::whereKey($room->id)->lockForUpdate()->first();

                $activeBooking->rooms()->syncWithoutDetaching([$room->id => ['checked_out_at' => $now] + [
                    'price' => $activeBooking->rooms()->whereKey($room->id)->first()?->pivot->price ?? 0,
                ]]);

                $room->update(['room_status' => 'Cleaning']);

                $remainingRooms = $activeBooking->rooms()->wherePivotNull('checked_out_at')->count();

                if ($remainingRooms === 0) {
                    $activeBooking->update([
                        'booking_status' => 'Check-out',
                        'check_out_time' => $now,
                    ]);
                }
            });

            $prefix = auth()->user()->role === 'Admin' ? 'admin' : 'receptionist';

            return redirect()
                ->route($prefix.'.status-kamar.index')
                ->with('success', $requestedStatus === 'Cleaning'
                    ? 'Kamar '.$room->room_number.' dihapus tamu dan masuk status Cleaning selama 1 jam.'
                    : 'Early check-out berhasil untuk Kamar '.$room->room_number.'. Kamar masuk status Cleaning selama 1 jam.');
        }
        $now = Carbon::now('Asia/Jakarta');
        $attributes = ['room_status' => $requestedStatus];

        if ($requestedStatus === 'Cleaning') {
            $attributes['cleaning_started_at'] = $now;
            $attributes['cleaning_finished_at'] = null;
        }

        if ($requestedStatus === 'Available') {
            $attributes['cleaning_finished_at'] = $now;
            $attributes['cleaning_started_at'] = null;
        }

        $room->update($attributes);

        $prefix = auth()->user()->role === 'Admin' ? 'admin' : 'receptionist';

        return redirect()->route($prefix.'.status-kamar.index')->with('success', 'Status Kamar '.$room->room_number.' berhasil diperbarui.');
    }

    private function statusUpdateRejected(Request $request, string $message): RedirectResponse
    {
        if ($request->expectsJson()) {
            throw ValidationException::withMessages(['room_status' => $message]);
        }

        $prefix = auth()->user()->role === 'Admin' ? 'admin' : 'receptionist';

        return redirect()->route($prefix.'.status-kamar.index')
            ->withErrors(['room_status' => $message])
            ->withInput();
    }

    /**
     * Proses Perpanjangan Waktu Inap (Extend Booking) dengan validasi konflik jadwal.
     */
    public function extend(Request $request, Room $room)
    {
        $request->validate([
            'hours' => 'required|integer|min:1|max:24',
        ]);

        $now = Carbon::now('Asia/Jakarta');

        $booking = Booking::query()
            ->where(function ($query) use ($room): void {
                $query->where('room_id', $room->id)
                    ->orWhereHas('rooms', fn ($q) => $q->where('rooms.id', $room->id));
            })
            ->where(function ($query) use ($now): void {
                $query->where('booking_status', 'Check-in')
                    ->orWhere(function ($q) use ($now): void {
                        $q->where('booking_status', 'Confirmed')
                            ->where('check_in_time', '<=', $now)
                            ->where('check_out_time', '>', $now);
                    });
            })
            ->latest('check_in_time')
            ->first();

        if (! $booking) {
            return back()->withErrors(['extend' => 'Kamar tidak memiliki booking aktif untuk diperpanjang.']);
        }

        $hours = (int) $request->hours;
        $currentCheckOut = Carbon::parse($booking->check_out_time);
        $newCheckOut = (clone $currentCheckOut)->addHours($hours);

        $activeRooms = $booking->roomsIncludingPrimary()
            ->filter(fn (Room $bookedRoom): bool => data_get($bookedRoom, 'pivot.checked_out_at') === null);

        $bookingRoomIds = $activeRooms
            ->pluck('id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        $additionalPrice = $activeRooms
            ->sum(fn (Room $bookedRoom): float => round(($bookedRoom->price_5_hours / 5) * $hours));

        try {
            DB::transaction(function () use ($booking, $bookingRoomIds, $hours, $currentCheckOut, $newCheckOut, $additionalPrice): void {
                // Query pertama di transaksi: kunci kamar (urut id) sebelum cek overlap.
                Room::whereIn('id', $bookingRoomIds)->orderBy('id')->lockForUpdate()->get(['id']);

                $booking = Booking::query()->with(['rooms', 'room'])->whereKey($booking->id)->lockForUpdate()->firstOrFail();

                if ($booking->booking_status !== 'Check-in' && ! $booking->isInProgress()) {
                    throw ValidationException::withMessages(['extend' => 'Kamar tidak memiliki booking aktif untuk diperpanjang.']);
                }

                // Jemput booking Confirmed yang sudah berjalan; rollback bila extend gagal.
                if ($booking->booking_status === 'Confirmed') {
                    $booking->startStay();
                }

                $conflict = array_intersect(
                    $bookingRoomIds,
                    Booking::overlappingRoomIds($currentCheckOut, $newCheckOut, $booking->id),
                ) !== [];

                if ($conflict) {
                    throw ValidationException::withMessages(['extend' => 'Gagal memperpanjang waktu: Kamar sudah dipesan oleh tamu lain pada rentang waktu tersebut.']);
                }

                $booking->update(['check_out_time' => $newCheckOut]);

                BookingExtension::create([
                    'booking_id' => $booking->id,
                    'extension_type' => 'Short Time',
                    'duration_hours' => $hours,
                    'amount' => (int) $additionalPrice,
                    'check_out_before' => $currentCheckOut,
                    'check_out_after' => $newCheckOut,
                    'payment_method' => 'Cash',
                    'payment_status' => 'Paid',
                    'payment_time' => now('Asia/Jakarta'),
                ]);
            });
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $prefix = auth()->user()->role === 'Admin' ? 'admin' : 'receptionist';

        return redirect()->route($prefix.'.status-kamar.index')->with('success', 'Waktu inap berhasil diperpanjang +'.$hours.' jam.');
    }
}
