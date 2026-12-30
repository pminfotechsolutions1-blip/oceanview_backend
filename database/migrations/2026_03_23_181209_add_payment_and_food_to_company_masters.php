<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Ensure columns exist and have correct lengths
        Schema::table('company_masters', function (Blueprint $table) {
            $table->string('company_name', 100)->change();
            $table->string('booking_type', 50)->nullable()->change();
            $table->string('room_type', 50)->nullable()->change();
            
            if (!Schema::hasColumn('company_masters', 'payment_mode')) {
                $table->string('payment_mode', 50)->nullable();
            } else {
                $table->string('payment_mode', 50)->nullable()->change();
            }

            if (!Schema::hasColumn('company_masters', 'food_plan')) {
                $table->string('food_plan', 50)->nullable();
            } else {
                $table->string('food_plan', 50)->nullable()->change();
            }
        });

        // 2. Manage Indices
        // We use a raw approach to be absolutely sure we don't crash on 'index doesn't exist'
        
        // Drop 'company_booking_room_unique' if it exists
        $indices = DB::select('SHOW INDEX FROM company_masters');
        $hasOldIndex = false;
        foreach ($indices as $index) {
            if ($index->Key_name === 'company_booking_room_unique') {
                $hasOldIndex = true;
                break;
            }
        }
        
        if ($hasOldIndex) {
            Schema::table('company_masters', function (Blueprint $table) {
                $table->dropUnique('company_booking_room_unique');
            });
        }

        // Add the new comprehensive unique index
        Schema::table('company_masters', function (Blueprint $table) {
            $table->unique(['company_name', 'booking_type', 'room_type', 'payment_mode', 'food_plan'], 'company_config_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('company_masters', function (Blueprint $table) {
            $table->dropUnique('company_config_unique');
            $table->unique(['company_name', 'booking_type', 'room_type'], 'company_booking_room_unique');
            $table->dropColumn(['payment_mode', 'food_plan']);
        });
    }
};
