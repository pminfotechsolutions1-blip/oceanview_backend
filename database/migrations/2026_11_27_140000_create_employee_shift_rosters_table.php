<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Attendance: which shift an employee works on which dates (e.g. 1st-10th SHIFT A).
// A shorter range wins over a longer one, so a single day (from = to) inside a range overrides it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_shift_rosters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('shift_timing_id')->constrained('shift_timings')->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->string('created_by')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'from_date', 'to_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_shift_rosters');
    }
};
