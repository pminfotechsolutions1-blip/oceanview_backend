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
        Schema::table('room_wise_ledgers', function (Blueprint $table) {
            $table->decimal('addl_paid', 10, 2)->default(0)->after('addl_serv');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('room_wise_ledgers', function (Blueprint $table) {
            $table->dropColumn('addl_paid');
        });
    }
};
