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
        Schema::table('room_masters', function (Blueprint $table) {
            if (!Schema::hasColumn('room_masters', 'user_name')) {
                $table->string('user_name')->nullable()->after('reservation_id');
            }
            if (!Schema::hasColumn('room_masters', 'tariff_by')) {
                $table->string('tariff_by')->nullable()->after('user_name');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('room_masters', function (Blueprint $table) {
            if (Schema::hasColumn('room_masters', 'user_name')) {
                $table->dropColumn('user_name');
            }
            if (Schema::hasColumn('room_masters', 'tariff_by')) {
                $table->dropColumn('tariff_by');
            }
        });
    }
};
