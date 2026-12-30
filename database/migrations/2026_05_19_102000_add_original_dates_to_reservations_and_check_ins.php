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
            $table->date('original_check_in_date')->nullable();
            $table->date('original_check_out_date')->nullable();
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->date('original_check_in_date')->nullable();
            $table->date('original_check_out_date')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn(['original_check_in_date', 'original_check_out_date']);
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn(['original_check_in_date', 'original_check_out_date']);
        });
    }
};
