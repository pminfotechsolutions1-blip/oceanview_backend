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
            // Shorten reference for indexing
            $table->string('reference', 50)->nullable()->change();
            
            // Add singular remark if not exists
            if (!Schema::hasColumn('company_masters', 'remark')) {
                $table->string('remark', 50)->nullable()->after('remarks');
            } else {
                $table->string('remark', 50)->nullable()->change();
            }

            // Update Unique Index
            $table->dropUnique('company_config_unique');
            $table->unique(['company_name', 'booking_type', 'room_type', 'payment_mode', 'food_plan', 'reference', 'remark'], 'company_config_v2_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('company_masters', function (Blueprint $table) {
            $table->dropUnique('company_config_v2_unique');
            $table->unique(['company_name', 'booking_type', 'room_type', 'payment_mode', 'food_plan'], 'company_config_unique');
            
            $table->dropColumn(['remark']);
            $table->string('reference', 255)->nullable()->change();
        });
    }
};
