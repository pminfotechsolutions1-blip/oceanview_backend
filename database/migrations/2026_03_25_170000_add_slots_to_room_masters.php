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
            // First, add a regular index on room_id so the foreign key is satisfied.
            $table->index('room_id', 'room_masters_room_id_index');
        });

        Schema::table('room_masters', function (Blueprint $table) {
            // Now, we can safely drop the unique constraint.
            try {
                $table->dropUnique('room_availabilities_room_id_date_unique');
            } catch (\Exception $e) {}

            $table->time('start_time')->default('00:00:00')->after('date');
            $table->time('end_time')->default('23:59:59')->after('start_time');
            
            // Add a proper multi-column index for new queries
            $table->index(['room_id', 'date', 'start_time', 'end_time'], 'room_masters_full_lookup_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('room_masters', function (Blueprint $table) {
            $table->dropColumn(['start_time', 'end_time', 'room_masters_full_lookup_index', 'room_masters_room_id_index']);
            $table->unique(['room_id', 'date'], 'room_availabilities_room_id_date_unique');
        });
    }
};
