<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Room;
use Carbon\CarbonImmutable;

class AvailabilityService
{
    public const CHECK_IN_PASSED_MESSAGE = 'Jam check-in sudah lewat. Silakan pilih jam check-in yang masih tersedia.';

    /**
     * Aturan sama dengan isTimeAvailable di halaman Cek Ketersediaan: dibandingkan per menit
     * dalam Asia/Jakarta, dan jam check-in harus lebih besar dari menit saat ini.
     */
    public static function hasCheckInPassed(string $date, string $time): bool
    {
        $timezone = 'Asia/Jakarta';

        $checkIn = CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$time, $timezone);

        if ($checkIn === false) {
            return false;
        }

        return $checkIn->startOfMinute()->lessThanOrEqualTo(CarbonImmutable::now($timezone)->startOfMinute());
    }

    public function checkAvailability(
        string $date,
        ?string $checkInTime = null,
        ?string $bookingType = null,
        ?int $durationHours = null,
    ): array {
        $start = CarbonImmutable::parse($date)->startOfDay();
        $start = $checkInTime === null
            ? $start
            : CarbonImmutable::parse($date.' '.$checkInTime);
        $end = match (true) {
            $checkInTime === null => $start->addDay(),
            $bookingType === 'Full Day' => $start->addDays(intdiv((int) $durationHours, 24))->setTime(12, 0),
            default => $start->addHours((int) $durationHours),
        };
        $bookedRoomIds = Booking::overlappingRoomIds($start, $end);

        $rooms = Room::query()
            ->orderBy('room_number')
            ->get([
                'id',
                'room_number',
                'room_type',
                'room_status',
                'cleaning_finished_at',
                'price_5_hours',
                'price_8_hours',
                'full_day_price',
            ])
            ->map(function (Room $room) use ($bookedRoomIds): array {
                $hasActiveBooking = in_array($room->id, $bookedRoomIds, true);

                $isAvailable = ! $hasActiveBooking && $room->room_status !== 'Maintenance' && $room->computed_status !== 'Cleaning';

                // Status ditentukan dari rentang waktu yang diminta, bukan kondisi kamar saat ini.
                $roomStatus = match (true) {
                    $room->room_status === 'Maintenance' => 'Maintenance',
                    $room->computed_status === 'Cleaning' => 'Cleaning',
                    $hasActiveBooking => 'Booked',
                    default => 'Available',
                };

                // Convert DB type to display name
                $shortName = $room->room_type === 'King' ? 'King Bed' : $room->room_type.' Bed';

                return [
                    'room_id' => $room->id,
                    'room_number' => $room->room_number,
                    'room_type' => $shortName,
                    'room_status' => $roomStatus,
                    'is_available' => $isAvailable,
                    'price_5_hours' => $room->price_5_hours,
                    'price_8_hours' => $room->price_8_hours,
                    'full_day_price' => $room->full_day_price,
                ];
            });

        $roomTypes = $rooms
            ->groupBy('room_type')
            ->map(fn ($rooms): array => [
                'total' => $rooms->count(),
                'available' => $rooms->where('is_available', true)->count(),
            ]);

        return [
            'date' => $start->toDateString(),
            'data' => $rooms->values()->all(),
            'summary' => [
                'total_rooms' => $rooms->count(),
                'available_rooms' => $rooms->where('is_available', true)->count(),
                'by_room_type' => $roomTypes->all(),
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function roomTypes(): array
    {
        return Room::query()
            ->orderBy('room_number')
            ->get([
                'room_type',
                'price_5_hours',
                'price_8_hours',
                'full_day_price',
            ])
            ->groupBy('room_type')
            ->map(function ($rooms, string $type): array {
                $room = $rooms->first();
                $shortName = $type === 'King' ? 'King Bed' : $type.' Bed';

                return [
                    'type' => $shortName,
                    'name' => 'Kamar '.$shortName,
                    'short_name' => $shortName,
                    'description' => 'Kamar '.$type.' untuk 1–2 orang',
                    'capacity' => 2,
                    'total_rooms' => $rooms->count(),
                    'prices' => [
                        '5' => (int) $room->price_5_hours,
                        '8' => (int) $room->price_8_hours,
                        'full' => (int) $room->full_day_price,
                    ],
                    'facilities' => ['Kamar Mandi Dalam', 'Air Panas', 'AC', 'Wi-Fi Gratis'],
                    'image' => file_exists(public_path('images/kamar-'.strtolower($type).'.jpg'))
                        ? asset('images/kamar-'.strtolower($type).'.jpg')
                        : null,
                ];
            })
            ->values()
            ->all();
    }
}
