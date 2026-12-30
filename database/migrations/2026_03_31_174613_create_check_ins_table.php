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
        Schema::create('check_ins', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->string('room_number')->nullable();
            $table->string('booking_guest_name')->nullable();
            $table->string('booking_phone_no')->nullable();
            $table->string('check_in_guest_name')->nullable();
            $table->string('guest_phone_no')->nullable();
            $table->string('id_proof_no')->nullable();
            $table->string('id_proof_type')->nullable();
            $table->string('state')->nullable();
            $table->string('city_name')->nullable();
            $table->text('address')->nullable();
            $table->date('check_in_date');
            $table->date('check_out_date');
            $table->string('visiting_purpose')->nullable();
            $table->string('booking_type')->nullable();
            $table->string('room_type')->nullable();
            $table->string('ep_cp_plan')->nullable();
            $table->string('company_name')->nullable();
            $table->string('booking_id')->nullable();
            $table->integer('no_of_nights')->nullable();
            $table->integer('no_of_guests')->nullable();
            $table->integer('child')->default(0);
            $table->string('citizenship')->default('INDIAN');
            $table->string('country_name')->default('INDIA');
            $table->string('status')->default('Checked-In');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('check_ins');
    }
};
