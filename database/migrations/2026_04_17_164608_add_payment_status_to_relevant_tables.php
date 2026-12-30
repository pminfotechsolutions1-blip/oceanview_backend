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
        Schema::table('reservations', function (Blueprint $table) {
            $table->string('payment_status')->nullable()->after('status');
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->string('payment_status', 50)->nullable()->default('PENDING')->after('status');
        });

        Schema::table('room_wise_ledgers', function (Blueprint $table) {
            $table->string('payment_status', 50)->nullable()->after('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn('payment_status');
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn('payment_status');
        });

        Schema::table('room_wise_ledgers', function (Blueprint $table) {
            $table->dropColumn('payment_status');
        });
    }
};
