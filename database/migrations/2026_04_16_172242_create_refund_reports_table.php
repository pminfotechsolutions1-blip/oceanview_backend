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
        Schema::create('refund_reports', function (Blueprint $table) {
            $table->id();
            $table->string('room_number')->nullable();
            $table->string('company_name')->nullable();
            $table->string('booking_id')->nullable();
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->unsignedBigInteger('check_in_id')->nullable();
            $table->decimal('refund_amount', 15, 2)->default(0);
            $table->string('pay_mode')->nullable();
            $table->string('phone_pay_number')->nullable();
            $table->string('phone_pay_name')->nullable();
            $table->string('pay_by')->nullable(); // Admin name or user name
            $table->date('date')->nullable();
            $table->time('time')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('refund_reports');
    }
};
