<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Attendance: the shift master is only employee type + shift name now; timings are set per employee.
// The old time columns stay (existing values are kept) but become optional.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE shift_timings MODIFY in_time TIME NULL, MODIFY out_time TIME NULL');
    }

    public function down(): void
    {
        DB::statement("UPDATE shift_timings SET in_time = COALESCE(in_time, '00:00:00'), out_time = COALESCE(out_time, '00:00:00')");
        DB::statement('ALTER TABLE shift_timings MODIFY in_time TIME NOT NULL, MODIFY out_time TIME NOT NULL');
    }
};
