<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Attendance: per-employee timings for each of their shifts
// shift_times = [{"id": shift_timing_id, "in_time": "HH:mm", "out_time": "HH:mm", "late_after": "HH:mm"|null}, ...]
// Existing rows are filled from the shift master timings.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->json('shift_times')->nullable()->after('shift_timing_ids');
        });

        foreach (DB::table('employees')->get(['id', 'shift_timing_ids']) as $e) {
            $ids = json_decode($e->shift_timing_ids ?? '[]', true) ?: [];
            $rows = DB::table('shift_timings')->whereIn('id', $ids)->orderBy('in_time')->get()
                ->map(fn ($s) => [
                    'id' => (int) $s->id,
                    'in_time' => substr((string) $s->in_time, 0, 5),
                    'out_time' => substr((string) $s->out_time, 0, 5),
                    'late_after' => $s->late_after ? substr((string) $s->late_after, 0, 5) : null,
                ])->values()->all();
            DB::table('employees')->where('id', $e->id)->update(['shift_times' => json_encode($rows)]);
        }
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('shift_times');
        });
    }
};
