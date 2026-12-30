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
        Schema::create('room_wise_ledgers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('check_in_id')->nullable();
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->string('company_name')->nullable();
            $table->string('booking_id')->nullable();
            $table->string('guest_name')->nullable();
            $table->string('room_number')->nullable();
            $table->decimal('bill_amt', 10, 2)->default(0);
            $table->decimal('addl_serv', 10, 2)->default(0);
            $table->decimal('total', 10, 2)->default(0);
            $table->decimal('cash', 10, 2)->default(0);
            $table->decimal('upi', 10, 2)->default(0);
            $table->decimal('bank', 10, 2)->default(0);
            $table->decimal('balance', 10, 2)->default(0);
            $table->decimal('btc', 10, 2)->default(0);
            $table->decimal('refund', 10, 2)->default(0);
            $table->string('status')->default('Checked-In');
            $table->date('date')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('room_wise_ledgers');
    }
};
