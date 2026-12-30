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
        if (!Schema::hasColumn('check_ins', 'invoice_no')) {
            Schema::table('check_ins', function (Blueprint $table) {
                $table->string('invoice_no')->nullable()->after('id');
            });
        }
        if (!Schema::hasColumn('reservations', 'invoice_no')) {
            Schema::table('reservations', function (Blueprint $table) {
                $table->string('invoice_no')->nullable()->after('id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn('invoice_no');
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn('invoice_no');
        });
    }
};
