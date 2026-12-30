<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Attendance: after the shift's late time the IN photo is closed. Admin gives access for that employee on that
// date, then the reception user can take the IN photo. The attendance row keeps who allowed it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_late_permits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('permit_date');
            $table->string('allowed_by')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'permit_date']);
        });
        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->string('late_allowed_by')->nullable()->after('in_by');
        });
    }

    public function down(): void
    {
        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->dropColumn('late_allowed_by');
        });
        Schema::dropIfExists('attendance_late_permits');
    }
};
