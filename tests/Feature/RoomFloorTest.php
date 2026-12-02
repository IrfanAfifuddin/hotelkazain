<?php

namespace Tests\Feature;

use App\Models\Room;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RoomFloorTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function roomNumberToFloorProvider(): array
    {
        return [
            'kamar 01 di lantai 1' => ['01', 1],
            'kamar 06 di lantai 1' => ['06', 1],
            'kamar 07 di lantai 2' => ['07', 2],
            'kamar 12 di lantai 2' => ['12', 2],
            'kamar 13 di lantai 3' => ['13', 3],
        ];
    }

    #[DataProvider('roomNumberToFloorProvider')]
    public function test_room_floor_number_is_computed_from_room_number(string $roomNumber, int $expectedFloor): void
    {
        $room = new Room(['room_number' => $roomNumber]);

        $this->assertSame($expectedFloor, $room->floor_number);
    }
}
