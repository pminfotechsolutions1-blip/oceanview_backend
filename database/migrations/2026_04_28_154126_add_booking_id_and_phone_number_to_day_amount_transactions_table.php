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
        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->string('booking_id')->nullable()->after('reservation_id');
            $table->string('phone_number')->nullable()->after('booking_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->dropColumn(['booking_id', 'phone_number']);
        });
    }
};
