<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Monthly attendance grid: the admin can change a day's code (P / H = half day / L = leave / W = weekly off).
// Without a mark the code is worked out from the IN / OUT records.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_day_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('mark_date');
            $table->string('code', 2);
            $table->string('marked_by')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'mark_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_day_marks');
    }
};
