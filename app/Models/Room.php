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
    ];

    protected $casts = [
        'room_status' => 'string',
        'cleaning_finished_at' => 'datetime',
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
        // Cleaning takes precedence over manual 'Available' status,
        // unless staff marked cleaning finished after the checkout.
        if ($this->getRecentCheckoutBooking()) {
            return 'Cleaning';
        }

        // 3. Check for active booking
        $activeBooking = $this->getActiveBookingAttribute();
        if ($activeBooking) {
            return 'Occupied';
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
        $recentBooking = $this->getRecentCheckoutBooking();

        if ($recentBooking) {
            return Carbon::parse($recentBooking->check_out_time, 'Asia/Jakarta')->addHour();
        }

        return null;
    }

    /**
     * Booking yang check-out dalam 1 jam terakhir dan cleaningnya belum ditandai selesai.
     */
    private function getRecentCheckoutBooking(): ?Booking
    {
        $now = Carbon::now('Asia/Jakarta');

        $recentBooking = $this->bookingsIncludingPivot()
            ->whereIn('booking_status', ['Confirmed', 'Check-in', 'Check-out'])
            ->where('check_out_time', '<=', $now)
            ->where('check_out_time', '>', $now->copy()->subHour())
            ->latest('check_out_time')
            ->first();

        if ($recentBooking
            && $this->cleaning_finished_at
            && $this->cleaning_finished_at->greaterThanOrEqualTo($recentBooking->check_out_time)) {
            return null;
        }

        return $recentBooking;
    }

    /**
     * Get the active booking currently occupying the room.
     */
    public function getActiveBookingAttribute(): ?Booking
    {
        $now = Carbon::now('Asia/Jakarta');

        return $this->bookingsIncludingPivot()
            ->with('customer')
            ->whereIn('booking_status', ['Confirmed', 'Check-in'])
            ->where('check_in_time', '<=', $now)
            ->where('check_out_time', '>', $now)
            ->latest('check_in_time')
            ->first();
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
