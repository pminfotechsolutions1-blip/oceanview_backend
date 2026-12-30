<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Shift roster rows are of two kinds:
//  - monthly: from_day..to_day (1-31) repeats every month   (e.g. days 1-10 SHIFT A)
//  - date:    one exact date (from_date = to_date) override (e.g. 05-12-2026 SHIFT B)
// A date override wins over the monthly pattern.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_shift_rosters', function (Blueprint $table) {
            $table->string('type', 10)->default('monthly')->after('shift_timing_id');
            $table->unsignedTinyInteger('from_day')->nullable()->after('type');
            $table->unsignedTinyInteger('to_day')->nullable()->after('from_day');
        });
        DB::statement('ALTER TABLE employee_shift_rosters MODIFY from_date DATE NULL, MODIFY to_date DATE NULL');
    }

    public function down(): void
    {
        DB::table('employee_shift_rosters')->where('type', 'monthly')->delete();
        DB::statement('ALTER TABLE employee_shift_rosters MODIFY from_date DATE NOT NULL, MODIFY to_date DATE NOT NULL');
        Schema::table('employee_shift_rosters', function (Blueprint $table) {
            $table->dropColumn(['type', 'from_day', 'to_day']);
        });
    }
};
