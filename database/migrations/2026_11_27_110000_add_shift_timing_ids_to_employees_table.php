<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Attendance: an employee can work more than one shift (e.g. SHIFT A and SHIFT B). Existing rows keep their one shift.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->json('shift_timing_ids')->nullable()->after('shift_timing_id');
        });

        foreach (DB::table('employees')->whereNotNull('shift_timing_id')->get(['id', 'shift_timing_id']) as $e) {
            DB::table('employees')->where('id', $e->id)->update(['shift_timing_ids' => json_encode([(int) $e->shift_timing_id])]);
        }
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('shift_timing_ids');
        });
    }
};
