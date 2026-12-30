<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Attendance: employee types (FRONT OFFICE, HOUSE KEEPING, SERVICE BOY ...).
// Shift timings belong to a type, since each type has its own A / B / C timings.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_types', function (Blueprint $table) {
            $table->id();
            $table->string('type_name')->unique();
            $table->timestamps();
        });

        Schema::table('shift_timings', function (Blueprint $table) {
            $table->foreignId('employee_type_id')->nullable()->after('id')
                ->constrained('employee_types')->nullOnDelete();
            $table->dropUnique('shift_timings_shift_name_unique');
            $table->unique(['employee_type_id', 'shift_name']);
        });
    }

    public function down(): void
    {
        Schema::table('shift_timings', function (Blueprint $table) {
            $table->dropUnique(['employee_type_id', 'shift_name']);
            $table->dropConstrainedForeignId('employee_type_id');
            $table->unique('shift_name');
        });
        Schema::dropIfExists('employee_types');
    }
};
