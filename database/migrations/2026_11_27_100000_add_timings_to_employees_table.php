<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Attendance: timings are entered per employee (no shift selection). Existing rows copy their shift's timings.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('in_time', 5)->nullable()->after('shift_timing_id');    // "HH:mm" 24h
            $table->string('out_time', 5)->nullable()->after('in_time');
            $table->string('late_after', 5)->nullable()->after('out_time');
        });

        DB::table('employees as e')
            ->join('shift_timings as s', 's.id', '=', 'e.shift_timing_id')
            ->update([
                'e.in_time' => DB::raw('LEFT(s.in_time, 5)'),
                'e.out_time' => DB::raw('LEFT(s.out_time, 5)'),
                'e.late_after' => DB::raw('LEFT(s.late_after, 5)'),
            ]);
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['in_time', 'out_time', 'late_after']);
        });
    }
};
