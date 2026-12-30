<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Admin access is now of two kinds: "in" = IN photo after the late time, "out" = OUT photo before the shift's out time.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_late_permits', function (Blueprint $table) {
            $table->string('kind', 5)->default('in')->after('permit_date');
        });
        Schema::table('attendance_late_permits', function (Blueprint $table) {
            $table->index('employee_id', 'alp_employee_idx'); // keeps the FK covered while the unique key changes
            $table->dropUnique(['employee_id', 'permit_date']);
            $table->unique(['employee_id', 'permit_date', 'kind']);
        });
        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->string('early_out_allowed_by')->nullable()->after('out_by');
        });
    }

    public function down(): void
    {
        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->dropColumn('early_out_allowed_by');
        });
        Schema::table('attendance_late_permits', function (Blueprint $table) {
            $table->dropUnique(['employee_id', 'permit_date', 'kind']);
            $table->unique(['employee_id', 'permit_date']);
            $table->dropIndex('alp_employee_idx');
            $table->dropColumn('kind');
        });
    }
};
