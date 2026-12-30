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
        Schema::table('room_shifts', function (Blueprint $table) {
            $table->string('guest_name')->nullable()->after('reservation_id');
            $table->string('booking_type')->nullable()->after('guest_name');
            $table->string('room_type')->nullable()->after('booking_type');
            $table->date('check_in_date')->nullable()->after('room_type');
            $table->date('check_out_date')->nullable()->after('check_in_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('room_shifts', function (Blueprint $table) {
            $table->dropColumn(['guest_name', 'booking_type', 'room_type', 'check_in_date', 'check_out_date']);
        });
    }
};
