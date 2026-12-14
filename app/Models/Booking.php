<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Booking extends Model
{
    protected $fillable = [
        'room_id',
        'customer_id',
        'booking_code',
        'midtrans_order_id',
        'midtrans_transaction_id',
        'midtrans_transaction_status',
        'midtrans_fraud_status',
        'midtrans_snap_token',
        'midtrans_redirect_url',
        'booking_type',
        'check_in_time',
        'check_out_time',
        'booking_status',
        'payment_method',
        'payment_status',
        'payment_time',
        'total_price',
        'source',
        'payment_expires_at',
        'number_of_guests',
        'needs_refund',
        'refund_completed_at',
    ];

    protected $casts = [
        'needs_refund' => 'boolean',
        'refund_completed_at' => 'datetime',
        'check_in_time' => 'datetime',
        'check_out_time' => 'datetime',
        'payment_time' => 'datetime',
        'payment_expires_at' => 'datetime',
        'booking_code_sent_at' => 'datetime',
        'number_of_guests' => 'integer',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function isPaymentOverdue(): bool
    {
        return $this->payment_status === 'Pending'
            && $this->payment_expires_at !== null
            && $this->payment_expires_at->lessThanOrEqualTo(now());
    }

    public function scopeActiveOverlapping(Builder $query, CarbonInterface $start, CarbonInterface $end): void
    {
        $query
            ->where('check_in_time', '<', $end)
            ->where('check_out_time', '>', $start)
            ->where(function (Builder $query): void {
                $query
                    ->whereIn('booking_status', ['Confirmed', 'Check-in'])
                    ->orWhere(function (Builder $query): void {
                        $query
                            ->where('booking_status', 'Pending')
                            ->where(function (Builder $query): void {
                                $query
                                    ->whereNull('payment_expires_at')
                                    ->orWhere('payment_expires_at', '>', now());
                            });
                    });
            });
    }

    /**
     * Dapatkan seluruh ID kamar yang memiliki pemesanan aktif pada rentang waktu tertentu.
     *
     * Pemesanan multi-kamar menyimpan kamar tambahan pada tabel pivot `booking_rooms`,
     * sehingga kamar utama (`bookings.room_id`) dan kamar tambahan harus ikut diperiksa.
     *
     * @return array<int, int>
     */
    public static function overlappingRoomIds(
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $excludingBookingId = null,
    ): array {
        $bookings = self::query()
            ->activeOverlapping($start, $end)
            ->when($excludingBookingId !== null, fn (Builder $query): Builder => $query->whereKeyNot($excludingBookingId))
            ->with('rooms')
            ->get(['id', 'room_id']);

        return $bookings
            ->flatMap(function (self $booking) use ($start): array {
                // Kamar yang sudah early check-out (pivot) bebas lagi sejak waktu check-out kamar itu.
                $releasedRoomIds = $booking->rooms
                    ->filter(fn (Room $room): bool => $room->pivot->checked_out_at !== null
                        && Carbon::parse($room->pivot->checked_out_at)->lessThanOrEqualTo($start))
                    ->pluck('id')
                    ->map(fn (int|string $roomId): int => (int) $roomId)
                    ->all();

                return array_diff(
                    array_map('intval', array_filter([
                        $booking->room_id,
                        ...$booking->rooms->pluck('id')->all(),
                    ])),
                    $releasedRoomIds,
                );
            })
            ->map(fn (int|string $roomId): int => (int) $roomId)
            ->unique()
            ->values()
            ->all();
    }

    public function extensions(): HasMany
    {
        return $this->hasMany(BookingExtension::class);
    }

    /**
     * Harga awal pemesanan ditambah seluruh perpanjangan yang sudah dibayar.
     *
     * @return Attribute<int|float, never>
     */
    protected function grandTotal(): Attribute
    {
        return Attribute::get(function (): int|float {
            $extensions = $this->relationLoaded('extensions') ? $this->extensions : $this->extensions()->get();

            return $this->total_price + $extensions->where('payment_status', 'Paid')->sum('amount');
        });
    }

    public function rooms(): BelongsToMany
    {
        return $this->belongsToMany(Room::class, 'booking_rooms')->withPivot('price', 'checked_out_at')->withTimestamps();
    }

    /**
     * Seluruh kamar pada booking, termasuk kamar utama untuk data lama tanpa baris pivot.
     *
     * @return Collection<int, Room>
     */
    public function roomsIncludingPrimary(): Collection
    {
        $rooms = $this->relationLoaded('rooms') ? $this->rooms : $this->rooms()->get();

        if ($this->room instanceof Room && ! $rooms->contains('id', $this->room->id)) {
            $rooms = $rooms->push($this->room);
        }

        return $rooms->values();
    }

    public static function generateCode(): string
    {
        do {
            $code = 'KZN-'.str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        } while (self::query()->where('booking_code', $code)->exists());

        return $code;
    }
}
