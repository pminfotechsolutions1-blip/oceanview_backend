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
        Schema::table('advances', function (Blueprint $table) {
            $table->string('check_in_guest_name')->nullable()->after('guest_name');
            $table->string('guest_phone_no')->nullable()->after('phone_no');
        });

        Schema::table('guest_additional_services', function (Blueprint $table) {
            $table->string('check_in_guest_name')->nullable()->after('guest_name');
            $table->string('guest_phone_no')->nullable()->after('phone_number');
        });

        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->string('check_in_guest_name')->nullable()->after('guest_name');
            $table->string('guest_phone_no')->nullable()->after('guest_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('advances', function (Blueprint $table) {
            $table->dropColumn(['check_in_guest_name', 'guest_phone_no']);
        });

        Schema::table('guest_additional_services', function (Blueprint $table) {
            $table->dropColumn(['check_in_guest_name', 'guest_phone_no']);
        });

        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->dropColumn(['check_in_guest_name', 'guest_phone_no']);
        });
    }
};
