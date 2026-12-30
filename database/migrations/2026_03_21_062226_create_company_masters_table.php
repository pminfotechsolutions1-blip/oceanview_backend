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
        Schema::create('company_masters', function (Blueprint $table) {
            $table->id();
            $table->string('company_name')->unique();
            $table->string('payment_type')->default('UnPaid');
            $table->string('bill_generate')->default('No');
            
            // Text fields to store names (Radio button results)
            $table->string('guest_name')->nullable();
            $table->string('phone_no')->nullable();
            $table->string('booking_id_method')->nullable();
            $table->string('booking_id_code')->nullable();
            $table->string('remarks')->nullable();
            $table->string('reference')->nullable();
            $table->string('gross_amount')->nullable();
            
            // Text fields for checkboxes (Multi-select names as comma-separated or JSON)
            $table->text('breakfast_plans')->nullable();
            $table->text('room_types')->nullable();
            $table->text('booking_types')->nullable();
            $table->text('payment_modes')->nullable();
            
            // Percentage fields
            $table->decimal('commission_percentage', 5, 2)->default(0);
            $table->decimal('gst_on_commission_percentage', 5, 2)->default(0);
            $table->decimal('tds_percentage', 5, 2)->default(0);
            $table->decimal('tcs_percentage', 5, 2)->default(0);
            $table->decimal('gst_percentage', 5, 2)->default(0);
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_masters');
    }
};
