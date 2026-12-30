<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Attendance: employee details (with shift and the 4 document uploads)
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('employee_name');
            $table->string('phone_no', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('designation')->nullable();
            $table->foreignId('employee_type_id')->nullable()->constrained('employee_types')->nullOnDelete();
            $table->foreignId('shift_timing_id')->nullable()->constrained('shift_timings')->nullOnDelete();
            $table->unsignedTinyInteger('weekly_off')->default(4);   // weekly off days in a month
            $table->decimal('salary', 12, 2)->default(0);
            $table->text('remark')->nullable();
            $table->string('person_photo')->nullable();   // image / pdf paths on the public disk
            $table->string('aadhar_proof')->nullable();
            $table->string('bio_data')->nullable();
            $table->string('bank_details')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};
