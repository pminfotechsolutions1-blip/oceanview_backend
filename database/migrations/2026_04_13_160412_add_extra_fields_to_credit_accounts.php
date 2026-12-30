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
        Schema::table('credit_accounts', function (Blueprint $table) {
            $table->time('check_in_time')->after('check_in_date')->nullable();
            $table->time('check_out_time')->after('check_out_date')->nullable();
            $table->integer('pax')->after('phone_no')->default(0);
            $table->string('room_type')->after('pax')->nullable();
            $table->string('booking_type')->after('room_type')->nullable();
            $table->decimal('tariff', 10, 2)->after('booking_type')->default(0);
            $table->integer('nights')->after('tariff')->default(0);
            $table->integer('ex_adult')->after('nights')->default(0);
            $table->integer('ad_nights')->after('ex_adult')->default(0);
            $table->decimal('total_rent', 10, 2)->after('ad_nights')->default(0);
            $table->decimal('total_tax', 10, 2)->after('total_rent')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('credit_accounts', function (Blueprint $table) {
            //
        });
    }
};
