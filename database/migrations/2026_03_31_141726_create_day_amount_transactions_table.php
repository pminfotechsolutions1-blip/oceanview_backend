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
        Schema::create('day_amount_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->string('room_number')->nullable();
            $table->string('company_name')->nullable();
            $table->string('guest_name')->nullable();
            $table->string('payment_type')->nullable(); // e.g., 'Advance Payment'
            $table->decimal('cash', 10, 2)->default(0);
            $table->decimal('upi', 10, 2)->default(0);
            $table->decimal('card', 10, 2)->default(0);
            $table->decimal('credit', 10, 2)->default(0);
            $table->decimal('cheque', 10, 2)->default(0);
            $table->string('user_name')->nullable();
            $table->date('date');
            $table->time('time');
            $table->string('receipt_no')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('day_amount_transactions');
    }
};
