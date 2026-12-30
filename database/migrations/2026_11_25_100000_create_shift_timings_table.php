<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Attendance: employee shift timings master (DAY SHIFT / NIGHT SHIFT ...)
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_timings', function (Blueprint $table) {
            $table->id();
            $table->string('shift_name')->unique();     // DAY SHIFT, NIGHT SHIFT
            $table->time('in_time');                     // e.g. 09:00
            $table->time('out_time');                    // e.g. 18:00 (a night shift may end the next day)
            $table->time('late_after')->nullable();      // coming after this time = late, e.g. 09:15
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_timings');
    }
};
