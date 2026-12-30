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
            $table->string('bank')->nullable()->after('pay_mode');
        });
        Schema::table('advances', function (Blueprint $table) {
            $table->string('bank')->nullable()->after('pay_mode');
        });
        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->string('bank')->nullable()->after('upi');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn('bank');
        });
        Schema::table('advances', function (Blueprint $table) {
            $table->dropColumn('bank');
        });
        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->dropColumn('bank');
        });
    }
};
