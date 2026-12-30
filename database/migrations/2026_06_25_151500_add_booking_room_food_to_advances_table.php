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
            $table->string('booking_id')->nullable()->after('reservation_id');
            $table->string('room_type')->nullable()->after('booking_type');
            $table->string('ep_cp_plan')->nullable()->after('room_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('advances', function (Blueprint $table) {
            $table->dropColumn(['booking_id', 'room_type', 'ep_cp_plan']);
        });
    }
};
