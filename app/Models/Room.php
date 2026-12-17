<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends Model
{
    protected $fillable = [
        'room_number',
        'room_type',
        'room_status',
        'price_5_hours',
        'price_8_hours',
        'full_day_price',
        'cleaning_finished_at',
        'cleaning_started_at',
    ];

    protected $casts = [
        'room_status' => 'string',
        'cleaning_finished_at' => 'datetime',
        'cleaning_started_at' => 'datetime',
    ];

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * Booking pada kamar ini, baik sebagai kamar utama (bookings.room_id)
     * maupun kamar tambahan pada pesanan multi-kamar (pivot booking_rooms).
     *
     * @return Builder<Booking>
     */
    private function bookingsIncludingPivot(): Builder
    {
        return Booking::query()->where(function (Builder $query): void {
            $query->where('room_id', $this->id)
                ->orWhereHas('rooms', fn (Builder $roomQuery): Builder => $roomQuery->where('rooms.id', $this->id));
        });
    }

    /**
     * Nomor lantai kamar: 01–06 lantai 1, 07–12 lantai 2, dan seterusnya.
     */
    public function getFloorNumberAttribute(): int
    {
        return (int) ceil((int) $this->room_number / 6);
    }

    /**
     * Get the current computed room status based on bookings and time.
     * Returns: 'Available', 'Occupied', or 'Cleaning'
     */
    public function getComputedStatusAttribute(): string
    {
        if ($this->isManuallyCleaning()) {
            return 'Cleaning';
        }

        // Booking aktif didahulukan dari masa Cleaning otomatis: booking berikutnya yang
        // mulai tepat saat booking sebelumnya selesai tidak boleh tampil sebagai Cleaning.
        // Kamar yang sudah early check-out tidak dianggap aktif (lihat getActiveBookingAttribute).
        $activeBooking = $this->getActiveBookingAttribute();
        if ($activeBooking) {
            return 'Occupied';
        }

        // Cleaning takes precedence over manual 'Available' status,
        // unless staff marked cleaning finished after the checkout.
        if ($this->getRecentCheckout()) {
            return 'Cleaning';
        }

        // Cleaning hanya diturunkan dari check-out terakhir (1 jam), bukan dari kolom room_status,
        // supaya kamar tidak tersangkut Cleaning setelah masa bersih habis atau ditandai selesai.
        if ($this->room_status === 'Maintenance') {
            return $this->room_status;
        }

        return 'Available';
    }

    /**
     * Get the time when cleaning ends (if currently in Cleaning status).
     */
    public function getCleaningEndsAtAttribute(): ?Carbon
    {
        if ($this->isManuallyCleaning()) {
            return null;
        }

        $recentCheckout = $this->getRecentCheckout();

        return $recentCheckout?->copy()->addHour();
    }

    /**
     * Kamar ditandai Cleaning manual oleh staf (tanpa batas waktu) hingga ditandai selesai.
     */
    private function isManuallyCleaning(): bool
    {
        return $this->cleaning_started_at !== null
            && ($this->cleaning_finished_at === null
                || $this->cleaning_finished_at->lessThan($this->cleaning_started_at));
    }

    /**
     * Waktu check-out kamar ini pada pesanan: per kamar (pivot) bila sudah early check-out, selain itu jam check-out pesanan.
     */
    private function checkoutTimeIn(Booking $booking): Carbon
    {
        $pivotCheckout = data_get($booking->rooms->firstWhere('id', $this->id), 'pivot.checked_out_at');

        return Carbon::parse($pivotCheckout ?? $booking->check_out_time, 'Asia/Jakarta');
    }

    /**
     * Waktu check-out terakhir dalam 1 jam terakhir yang cleaningnya belum ditandai selesai.
     */
    private function getRecentCheckout(): ?Carbon
    {
        $now = Carbon::now('Asia/Jakarta');

        $recentCheckout = $this->bookingsIncludingPivot()
            ->with('rooms')
            ->whereIn('booking_status', ['Confirmed', 'Check-in', 'Check-out'])
            ->where('check_in_time', '<=', $now)
            ->where('check_out_time', '>', $now->copy()->subHour())
            ->get()
            ->map(fn (Booking $booking): Carbon => $this->checkoutTimeIn($booking))
            ->filter(fn (Carbon $checkedOutAt): bool => $checkedOutAt->lessThanOrEqualTo($now) && $checkedOutAt->greaterThan($now->copy()->subHour()))
            ->sortDesc()
            ->first();

        if ($recentCheckout
            && $this->cleaning_finished_at
            && $this->cleaning_finished_at->greaterThanOrEqualTo($recentCheckout)) {
            return null;
        }

        return $recentCheckout;
    }

    /**
     * Get the active booking currently occupying the room.
     */
    public function getActiveBookingAttribute(): ?Booking
    {
        $now = Carbon::now('Asia/Jakarta');

        return $this->bookingsIncludingPivot()
            ->with(['customer', 'rooms'])
            ->whereIn('booking_status', ['Confirmed', 'Check-in'])
            ->where('check_in_time', '<=', $now)
            ->where('check_out_time', '>', $now)
            ->latest('check_in_time')
            ->get()
            ->first(fn (Booking $booking): bool => data_get($booking->rooms->firstWhere('id', $this->id), 'pivot.checked_out_at') === null);
    }

    /**
     * Update the stored room_status based on computed status.
     * This should be called by the scheduler.
     */
    public function syncStatus(): void
    {
        $computedStatus = $this->computed_status;

        if ($this->room_status !== $computedStatus) {
            $this->update(['room_status' => $computedStatus]);
        }
    }
}
