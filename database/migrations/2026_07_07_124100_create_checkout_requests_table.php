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
        Schema::create('checkout_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('check_in_id');
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->string('room_number');
            $table->string('guest_name');
            $table->string('guest_phone_no')->nullable();
            $table->string('booking_type')->nullable();
            $table->string('status')->default('PENDING'); // PENDING, COMPLETED, CANCELLED
            $table->string('requested_by'); // Name of user who clicked dummy checkout
            $table->dateTime('requested_at'); // Time when button was clicked
            $table->string('completed_by')->nullable(); // Admin who did actual checkout
            $table->dateTime('completed_at')->nullable(); // Time of actual checkout
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->index('check_in_id');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('checkout_requests');
    }
};
