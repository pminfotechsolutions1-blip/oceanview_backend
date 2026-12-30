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
        Schema::table('company_masters', function (Blueprint $table) {
            // Add new columns
            $table->string('booking_type')->nullable()->after('company_name');
            $table->string('room_type')->nullable()->after('booking_type');
            
            // Drop existing unique constraint
            $table->dropUnique(['company_name']);
            
            // Add new composite unique constraint
            $table->unique(['company_name', 'booking_type', 'room_type'], 'company_booking_room_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('company_masters', function (Blueprint $table) {
            $table->dropUnique('company_booking_room_unique');
            $table->unique(['company_name']);
            $table->dropColumn(['booking_type', 'room_type']);
        });
    }
};
