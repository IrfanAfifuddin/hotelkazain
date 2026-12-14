<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Perpanjangan dulu ditambahkan ke bookings.total_price sekaligus dicatat di booking_extensions.
     * Kembalikan total_price menjadi harga awal dengan mengurangi perpanjangan Paid.
     */
    public function up(): void
    {
        $paidTotals = DB::table('booking_extensions')
            ->where('payment_status', 'Paid')
            ->groupBy('booking_id')
            ->selectRaw('booking_id, SUM(amount) as paid_amount')
            ->pluck('paid_amount', 'booking_id');

        foreach ($paidTotals as $bookingId => $paidAmount) {
            $booking = DB::table('bookings')->where('id', $bookingId)->first(['id', 'booking_code', 'total_price']);

            if ($booking === null || (int) $booking->total_price < (int) $paidAmount) {
                continue;
            }

            $newTotal = (int) $booking->total_price - (int) $paidAmount;

            echo sprintf(
                "  %s: total_price %s -> %s (perpanjangan Paid %s)\n",
                $booking->booking_code,
                number_format((int) $booking->total_price, 0, ',', '.'),
                number_format($newTotal, 0, ',', '.'),
                number_format((int) $paidAmount, 0, ',', '.'),
            );

            DB::table('bookings')->where('id', $bookingId)->update(['total_price' => $newTotal]);
        }
    }

    public function down(): void
    {
        $paidTotals = DB::table('booking_extensions')
            ->where('payment_status', 'Paid')
            ->groupBy('booking_id')
            ->selectRaw('booking_id, SUM(amount) as paid_amount')
            ->pluck('paid_amount', 'booking_id');

        foreach ($paidTotals as $bookingId => $paidAmount) {
            DB::table('bookings')->where('id', $bookingId)->increment('total_price', (int) $paidAmount);
        }
    }
};
