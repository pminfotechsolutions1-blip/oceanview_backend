<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commission amounts edited on the Invoice Modification page, saved per check-in.
 * NULL = not edited: reports work it out from the company master percentages as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->decimal('inv_commission', 12, 2)->nullable();
            $table->decimal('inv_comm_gst', 12, 2)->nullable();
            $table->decimal('inv_tcs', 12, 2)->nullable();
            $table->decimal('inv_tds', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn(['inv_commission', 'inv_comm_gst', 'inv_tcs', 'inv_tds']);
        });
    }
};
