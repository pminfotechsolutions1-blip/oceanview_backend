<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Credit Clearance: an OTA / company bank transfer (amount, date, transaction no) and the
// credit bookings (check-ins) it pays, with the amount paid to each.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_clearances', function (Blueprint $table) {
            $table->id();
            $table->decimal('amount', 12, 2)->default(0);        // total transferred
            $table->date('trans_date')->nullable();
            $table->string('trans_no')->nullable()->index();
            $table->string('credit_company')->nullable();
            $table->decimal('total_paid', 12, 2)->default(0);    // sum of the items' paid amounts
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->timestamps();
        });

        Schema::create('credit_clearance_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('credit_clearance_id')->index();
            $table->unsignedBigInteger('check_in_id')->nullable()->index();
            $table->string('room_number')->nullable();
            $table->string('company_name')->nullable();
            $table->string('guest_name')->nullable();
            $table->string('booking_id')->nullable()->index();
            $table->decimal('gross_amount', 12, 2)->default(0);
            $table->decimal('advance_amount', 12, 2)->default(0);
            $table->decimal('balance_before', 12, 2)->default(0); // credit still due before this payment
            $table->decimal('paid_amount', 12, 2)->default(0);    // OTA pay
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_clearance_items');
        Schema::dropIfExists('credit_clearances');
    }
};
