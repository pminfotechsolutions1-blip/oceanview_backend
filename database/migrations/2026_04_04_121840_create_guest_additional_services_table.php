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
        Schema::create('guest_additional_services', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->unsignedBigInteger('check_in_id')->nullable();
            $table->string('room_number');
            $table->string('guest_name');
            $table->string('phone_number')->nullable();
            $table->string('company_name')->nullable();
            $table->string('room_type')->nullable();
            $table->string('booking_type')->nullable();
            $table->string('service_name');
            $table->integer('no_of_days')->default(1);
            $table->decimal('price_per_day', 10, 2)->default(0.00);
            $table->decimal('total_charges', 10, 2)->default(0.00);
            $table->decimal('present_paid', 10, 2)->default(0.00);
            $table->decimal('remaining_balance', 10, 2)->default(0.00);
            $table->date('check_in_date')->nullable();
            $table->date('check_out_date')->nullable();
            $table->dateTime('transaction_date');
            $table->string('payment_mode')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('guest_additional_services');
    }
};
