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
        Schema::table('guest_images', function (Blueprint $table) {
            $table->string('company_name')->nullable()->after('room_number');
            $table->string('booking_id')->nullable()->after('company_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('guest_images', function (Blueprint $table) {
            $table->dropColumn(['company_name', 'booking_id']);
        });
    }
};
