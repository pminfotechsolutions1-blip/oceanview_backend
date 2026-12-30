<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::dropIfExists('pending_amounts');
        Schema::create('pending_amounts', function (Blueprint $table) {
            $table->id();
            $table->string('original_id');
            $table->string('room_number')->nullable();
            $table->string('company_name')->nullable();
            $table->string('booking_id')->nullable();
            $table->string('guest_name')->nullable();
            $table->string('status')->nullable();
            $table->decimal('bill_amt', 10, 2)->nullable();
            $table->decimal('pay', 10, 2)->nullable();
            $table->decimal('total_balance', 10, 2)->nullable();
            $table->string('type')->nullable();
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->string('user_name')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pending_amounts');
    }
};
