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
        if (Schema::hasTable('old_summary_reports')) {
            return;
        }

        Schema::create('old_summary_reports', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_no')->nullable();
            $table->string('guest_name')->nullable();
            $table->string('room_no')->nullable();
            $table->string('company_name')->nullable();
            $table->string('booking_id')->nullable();
            $table->string('phone_no')->nullable();
            $table->date('check_in_date')->nullable();
            $table->time('check_in_time')->nullable();
            $table->date('check_out_date')->nullable();
            $table->time('check_out_time')->nullable();
            $table->integer('persons')->nullable();
            $table->string('room_type')->nullable();
            $table->string('booking_type')->nullable();
            $table->string('food_plan')->nullable();
            $table->decimal('charges', 10, 2)->nullable();
            $table->integer('nights')->nullable();
            $table->decimal('total_charges', 10, 2)->nullable();
            $table->decimal('total_gross', 10, 2)->nullable();
            $table->decimal('total_tax', 10, 2)->nullable();
            $table->decimal('total_invoice', 10, 2)->nullable();
            $table->decimal('total_adv', 10, 2)->nullable();
            $table->decimal('balance_amt', 10, 2)->nullable();
            $table->text('advance_payment_details')->nullable();
            $table->text('additional_services_details')->nullable();
            $table->decimal('cash', 10, 2)->nullable();
            $table->decimal('upi', 10, 2)->nullable();
            $table->decimal('card', 10, 2)->nullable();
            $table->decimal('cheque', 10, 2)->nullable();
            $table->decimal('bank', 10, 2)->nullable();
            $table->decimal('credit', 10, 2)->nullable();
            $table->decimal('refund', 10, 2)->nullable();
            $table->string('pay_mode')->nullable();
            $table->string('user_name')->nullable();
            $table->string('reference')->nullable();
            $table->text('remark')->nullable();
            $table->json('extra_data')->nullable();
            $table->timestamps();

            $table->index('check_out_date');
            $table->index('invoice_no');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('old_summary_reports');
    }
};
