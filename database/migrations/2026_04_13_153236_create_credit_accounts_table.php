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
        Schema::create('credit_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('check_in_id')->nullable();
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->string('invoice_no')->nullable();
            $table->string('guest_name')->nullable();
            $table->string('room_number')->nullable();
            $table->string('company_name')->nullable(); // Credit Company
            $table->string('booking_id')->nullable();
            $table->string('phone_no')->nullable();
            $table->date('check_in_date')->nullable();
            $table->date('check_out_date')->nullable();
            $table->decimal('total_bill', 10, 2)->default(0);
            $table->decimal('advance_paid', 10, 2)->default(0);
            $table->decimal('paid_amount', 10, 2)->default(0); // Amount cleared later
            $table->decimal('balance_amount', 10, 2)->default(0); // Current debt
            $table->string('status')->default('PENDING'); // PENDING, PAID
            $table->date('date')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('credit_accounts');
    }
};
