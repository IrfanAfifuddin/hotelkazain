<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\BookingExtension;
use App\Models\Room;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BookingExtensionController extends Controller
{
    public function create(Booking $booking): View|RedirectResponse
    {
        $booking->load(['customer', 'rooms']);

        $rejection = $this->rejectionMessage($booking);

        if ($rejection !== null) {
            return $this->rejectedResponse($rejection);
        }

        return view('bookings.extend', compact('booking'));
    }

    /**
     * Pesan penolakan jika booking tidak boleh diperpanjang; null jika boleh.
     * Boleh: Check-in, atau Confirmed yang jamnya sedang berjalan.
     */
    private function rejectionMessage(Booking $booking): ?string
    {
        if ($booking->booking_status === 'Check-in' || $booking->isInProgress()) {
            return null;
        }

        if ($booking->booking_status === 'Confirmed') {
            return $booking->check_in_time->greaterThan(now('Asia/Jakarta'))
                ? 'Pemesanan belum dimulai, jadi belum bisa diperpanjang.'
                : 'Waktu pemesanan sudah lewat, jadi tidak bisa diperpanjang.';
        }

        return match ($booking->booking_status) {
            'Pending' => 'Pemesanan masih menunggu pembayaran, jadi tidak bisa diperpanjang.',
            'Expired' => 'Pemesanan sudah kedaluwarsa, jadi tidak bisa diperpanjang.',
            'Cancelled' => 'Pemesanan sudah dibatalkan, jadi tidak bisa diperpanjang.',
            'Check-out' => 'Tamu sudah check-out, jadi pemesanan tidak bisa diperpanjang.',
            default => 'Status pemesanan tidak memungkinkan perpanjangan.',
        };
    }

    private function rejectedResponse(string $message): RedirectResponse
    {
        $prefix = auth()->user()->role === 'Admin' ? 'admin' : 'receptionist';

        return redirect()->route($prefix.'.status-kamar.index')
            ->withErrors(['extend' => $message]);
    }

    public function store(Request $request, Booking $booking): RedirectResponse
    {
        $validated = $request->validate([
            'extension_type' => 'required|in:Short Time,Full Day',
            'duration_hours' => 'required|integer|in:5,8,24',
            'payment_method' => 'required|in:Cash,Transfer',
        ]);

        $booking->load(['rooms', 'customer']);
        $rejection = $this->rejectionMessage($booking);

        if ($rejection !== null) {
            return $this->rejectedResponse($rejection);
        }

        $duration = (int) $validated['duration_hours'];
        if ($validated['extension_type'] === 'Short Time' && ! in_array($duration, [5, 8], true)) {
            throw ValidationException::withMessages(['duration_hours' => 'Durasi Short Time hanya 5 atau 8 jam.']);
        }

        if ($validated['extension_type'] === 'Full Day' && $duration !== 24) {
            throw ValidationException::withMessages(['duration_hours' => 'Durasi Full Day harus 24 jam.']);
        }

        $roomIds = $booking->rooms->whereNull('pivot.checked_out_at')->pluck('id')
            ->push($booking->room_id)
            ->filter()
            ->unique()
            ->map(fn (int|string $roomId): int => (int) $roomId)
            ->all();

        try {
            $amount = $this->storeExtension($booking, $validated, $duration, $roomIds);
        } catch (ValidationException $exception) {
            if (array_key_exists('extend', $exception->errors())) {
                return $this->rejectedResponse($exception->errors()['extend'][0]);
            }

            throw $exception;
        }

        $prefix = auth()->user()->role === 'Admin' ? 'admin' : 'receptionist';

        return redirect()->route($prefix.'.pemesanan.index')->with('success', 'Extend berhasil disimpan. Total biaya: Rp '.number_format($amount, 0, ',', '.'));
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<int, int>  $roomIds
     */
    private function storeExtension(Booking $booking, array $validated, int $duration, array $roomIds): int
    {
        return DB::transaction(function () use ($booking, $validated, $duration, $roomIds): int {
            // Urutan lock sama dengan auto check-in: kamar (urut id) dulu, lalu booking.
            Room::whereIn('id', $roomIds)->orderBy('id')->lockForUpdate()->get(['id']);

            $booking = Booking::query()->with(['rooms', 'room', 'customer'])->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            $rejection = $this->rejectionMessage($booking);

            if ($rejection !== null) {
                throw ValidationException::withMessages(['extend' => $rejection]);
            }

            // Scheduler bisa terlambat: jemput booking Confirmed yang sudah berjalan.
            // Jika extend gagal di bawah, transaksi rollback dan status ikut batal.
            if ($booking->booking_status === 'Confirmed') {
                $booking->startStay();
            }

            $checkoutBefore = $booking->check_out_time->copy();
            $checkoutAfter = $validated['extension_type'] === 'Full Day'
                ? $checkoutBefore->copy()->addDay()->startOfDay()->addHours(12)
                : $checkoutBefore->copy()->addHours($duration);

            // Periksa kamar utama dan semua kamar pivot dengan aturan overlap yang sama.
            $conflictingRoomIds = array_values(array_intersect(
                $roomIds,
                Booking::overlappingRoomIds($checkoutBefore, $checkoutAfter, $booking->id),
            ));

            if ($conflictingRoomIds !== []) {
                throw ValidationException::withMessages(['duration_hours' => 'Kamar tidak tersedia untuk durasi perpanjangan tersebut karena berbenturan dengan pemesanan lain.']);
            }

            // Calculate total extension amount untuk semua rooms (multi-room support)
            $amount = (int) $booking->rooms()
                ->wherePivotNull('checked_out_at')
                ->get()
                ->reduce(function ($sum, $room) use ($validated) {
                    $roomPrice = match ([$validated['extension_type'], (int) $validated['duration_hours']]) {
                        ['Short Time', 5] => $room->price_5_hours,
                        ['Short Time', 8] => $room->price_8_hours,
                        default => $room->full_day_price,
                    };

                    return $sum + $roomPrice;
                }, 0);

            $paymentStatus = $validated['payment_method'] === 'Cash' ? 'Paid' : 'Pending';
            $paymentTime = $paymentStatus === 'Paid' ? now('Asia/Jakarta') : null;

            $booking->update([
                'check_out_time' => $checkoutAfter,
            ]);

            BookingExtension::create([
                'booking_id' => $booking->id,
                'extension_type' => $validated['extension_type'],
                'duration_hours' => $duration,
                'amount' => $amount,
                'check_out_before' => $checkoutBefore,
                'check_out_after' => $checkoutAfter,
                'payment_method' => $validated['payment_method'],
                'payment_status' => $paymentStatus,
                'payment_time' => $paymentTime,
            ]);

            return $amount;
        });
    }
}
