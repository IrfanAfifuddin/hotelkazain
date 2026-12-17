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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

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

    /**
     * Booking Confirmed yang jam menginapnya sedang berjalan.
     */
    public function scopeInProgress(Builder $query): void
    {
        $now = Carbon::now('Asia/Jakarta');

        $query
            ->where('booking_status', 'Confirmed')
            ->where('check_in_time', '<=', $now)
            ->where('check_out_time', '>', $now);
    }

    public function isInProgress(): bool
    {
        $now = Carbon::now('Asia/Jakarta');

        return $this->booking_status === 'Confirmed'
            && $this->check_in_time->lessThanOrEqualTo($now)
            && $this->check_out_time->greaterThan($now);
    }

    /**
     * ID kamar yang masih dihuni booking ini (belum early check-out), urut ID.
     *
     * @return array<int, int>
     */
    public function activeRoomIds(): array
    {
        return $this->roomsIncludingPrimary()
            ->filter(fn (Room $room): bool => data_get($room, 'pivot.checked_out_at') === null)
            ->pluck('id')
            ->map(fn (int|string $roomId): int => (int) $roomId)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Ubah booking menjadi Check-in dan kamar aktifnya menjadi Occupied.
     * Panggil di dalam transaksi setelah kamar dan booking dikunci.
     */
    public function startStay(): void
    {
        $this->update(['booking_status' => 'Check-in']);

        Room::whereIn('id', $this->activeRoomIds())->update(['room_status' => 'Occupied']);
    }

    /**
     * Check-in otomatis untuk seluruh booking Confirmed yang jamnya sudah mulai.
     * Satu transaksi per booking; kunci kamar (urut ID) dulu, baru booking. Aman dijalankan berulang.
     */
    public static function startDueBookings(): int
    {
        $started = 0;

        foreach (self::query()->inProgress()->pluck('id') as $bookingId) {
            try {
                $started += DB::transaction(function () use ($bookingId): int {
                    $candidate = self::query()->with(['rooms', 'room'])->find($bookingId);

                    if (! $candidate) {
                        return 0;
                    }

                    Room::whereIn('id', $candidate->activeRoomIds())->orderBy('id')->lockForUpdate()->get(['id']);

                    $booking = self::query()->with(['rooms', 'room'])->whereKey($bookingId)->lockForUpdate()->first();

                    if (! $booking || ! $booking->isInProgress()) {
                        return 0;
                    }

                    $booking->startStay();

                    return 1;
                });
            } catch (Throwable $exception) {
                Log::error('Auto check-in gagal untuk booking.', [
                    'booking_id' => $bookingId,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $started;
    }

    /**
     * Check-out otomatis untuk booking Check-in yang check_out_time-nya sudah lewat.
     * Tidak mengubah room_status; sinkron kamar yang mengisinya dari computed_status.
     * Satu transaksi per booking; kunci kamar (urut ID) dulu, lalu booking. Aman dijalankan berulang.
     */
    public static function finishDueBookings(): int
    {
        $finished = 0;

        $candidateIds = self::query()
            ->where('booking_status', 'Check-in')
            ->where('check_out_time', '<=', Carbon::now('Asia/Jakarta'))
            ->pluck('id');

        foreach ($candidateIds as $bookingId) {
            try {
                $finished += DB::transaction(function () use ($bookingId): int {
                    $candidate = self::query()->with(['rooms', 'room'])->find($bookingId);

                    if (! $candidate) {
                        return 0;
                    }

                    $roomIds = $candidate->roomsIncludingPrimary()
                        ->pluck('id')
                        ->map(fn (int|string $roomId): int => (int) $roomId)
                        ->unique()
                        ->sort()
                        ->values()
                        ->all();

                    Room::whereIn('id', $roomIds)->orderBy('id')->lockForUpdate()->get(['id']);

                    $booking = self::query()->whereKey($bookingId)->lockForUpdate()->first();

                    if (! $booking
                        || $booking->booking_status !== 'Check-in'
                        || $booking->check_out_time->greaterThan(Carbon::now('Asia/Jakarta'))) {
                        return 0;
                    }

                    DB::table('booking_rooms')
                        ->where('booking_id', $booking->id)
                        ->whereNull('checked_out_at')
                        ->update([
                            'checked_out_at' => $booking->check_out_time,
                            'updated_at' => Carbon::now('Asia/Jakarta'),
                        ]);

                    $booking->update(['booking_status' => 'Check-out']);

                    return 1;
                });
            } catch (Throwable $exception) {
                Log::error('Auto check-out gagal untuk booking.', [
                    'booking_id' => $bookingId,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $finished;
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
