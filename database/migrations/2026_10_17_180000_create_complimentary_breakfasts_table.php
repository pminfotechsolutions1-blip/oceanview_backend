<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Complimentary Breakfast report: how many CP guests of a stay ate / did not eat breakfast on a date
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complimentary_breakfasts', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->unsignedBigInteger('check_in_id');
            $table->string('booking_id')->nullable();
            $table->string('room_number')->nullable();
            $table->unsignedInteger('persons')->default(0);
            $table->unsignedInteger('ate')->default(0);
            $table->unsignedInteger('not_ate')->default(0);
            $table->string('user_name')->nullable();
            $table->timestamps();

            $table->unique(['date', 'check_in_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complimentary_breakfasts');
    }
};
