<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // No Show: who marked it and when (the Shift History row shows this, not the booking's user / time)
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->string('no_show_by')->nullable();
            $table->timestamp('no_show_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn(['no_show_by', 'no_show_at']);
        });
    }
};
