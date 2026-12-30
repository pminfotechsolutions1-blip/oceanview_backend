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
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->string('company_name')->nullable();
            $table->string('guest_name')->nullable();
            $table->string('booking_id')->nullable();
            $table->string('phone_no')->nullable();
            $table->string('booking_type')->nullable();
            $table->string('room_type')->nullable();
            $table->string('food_plan')->nullable(); // EP/CP Plan
            $table->string('reference')->nullable();
            $table->text('remark')->nullable();
            
            // Dates & Times
            $table->date('check_in_date')->nullable();
            $table->date('check_out_date')->nullable();
            $table->integer('no_of_nights')->default(0);
            $table->time('check_in_time')->nullable();
            $table->time('check_out_time')->nullable();
            
            // Counts
            $table->integer('no_of_rooms')->default(0);
            $table->integer('no_of_persons')->default(0);
            
            // Financials
            $table->decimal('total_gross_amt', 10, 2)->default(0);
            $table->decimal('advance_amt', 10, 2)->default(0);
            $table->decimal('balance_amt', 10, 2)->default(0);
            $table->string('pay_mode')->nullable();
            
            // Status (for buttons like No Show, Cancel etc)
            $table->string('status')->default('Confirmed'); // Confirmed, Cancelled, No Show
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};
