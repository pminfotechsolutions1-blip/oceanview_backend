<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Global config: how many minutes before hourly checkout to start blinking.
     */
    public function up(): void
    {
        Schema::create('hourly_checkout_blinking_times', function (Blueprint $table) {
            $table->id();
            $table->integer('blinking_minutes');          // Minutes before checkout to blink
            $table->boolean('is_active')->default(true);  // Enable/disable blinking
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hourly_checkout_blinking_times');
    }
};
