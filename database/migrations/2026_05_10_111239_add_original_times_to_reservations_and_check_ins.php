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
            $table->time('original_check_in_time')->nullable();
            $table->time('original_check_out_time')->nullable();
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->time('original_check_in_time')->nullable();
            $table->time('original_check_out_time')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn(['original_check_in_time', 'original_check_out_time']);
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn(['original_check_in_time', 'original_check_out_time']);
        });
    }
};
