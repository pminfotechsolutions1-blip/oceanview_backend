<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Attendance: one row per employee per shift date. IN / OUT are taken with a photo at reception;
// the exact server time of each photo is kept. The shift and its timings are copied in at IN time
// so later changes to the employee's shifts don't rewrite history.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('attendance_date');                 // the shift's date (a night shift's OUT next morning stays on this date)
            $table->unsignedBigInteger('shift_timing_id')->nullable();
            $table->string('shift_name', 50)->nullable();
            $table->string('shift_in', 5)->nullable();       // "HH:mm" planned
            $table->string('shift_out', 5)->nullable();
            $table->string('late_after', 5)->nullable();
            $table->dateTime('in_at')->nullable();           // photo time
            $table->string('in_photo')->nullable();
            $table->string('in_by')->nullable();
            $table->dateTime('out_at')->nullable();
            $table->string('out_photo')->nullable();
            $table->string('out_by')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'attendance_date']);
            $table->index('attendance_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_attendances');
    }
};
