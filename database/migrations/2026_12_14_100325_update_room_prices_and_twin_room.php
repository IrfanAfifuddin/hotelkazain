<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('rooms')->update([
            'price_5_hours' => 130000,
            'price_8_hours' => 170000,
            'full_day_price' => 220000,
        ]);

        DB::table('rooms')->where('room_number', '10')->update(['room_type' => 'Twin']);
        DB::table('rooms')->where('room_number', '12')->update(['room_type' => 'King']);
    }

    public function down(): void
    {
        DB::table('rooms')->update([
            'price_5_hours' => 150000,
            'price_8_hours' => 200000,
            'full_day_price' => 350000,
        ]);

        DB::table('rooms')->where('room_number', '12')->update([
            'price_5_hours' => 140000,
            'price_8_hours' => 190000,
            'full_day_price' => 330000,
        ]);
    }
};
