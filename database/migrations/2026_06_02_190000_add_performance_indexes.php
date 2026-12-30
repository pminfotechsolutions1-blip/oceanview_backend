<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * These indexes improve query performance for frequently used WHERE clauses.
     * No data is modified — only index structures are added.
     */
    public function up(): void
    {
        Schema::table('room_masters', function (Blueprint $table) {
            $table->index('reservation_id', 'rm_reservation_id_idx');
            $table->index(['date', 'room_id'], 'rm_date_room_idx');
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->index(['room_id', 'status'], 'ci_room_status_idx');
            $table->index(['reservation_id', 'status'], 'ci_reservation_status_idx');
            $table->index(['room_number', 'check_in_date', 'status'], 'ci_room_date_status_idx');
        });

        Schema::table('advances', function (Blueprint $table) {
            $table->index(['reservation_id', 'room_number'], 'adv_reservation_room_idx');
            $table->index('date', 'adv_date_idx');
        });

        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->index(['reservation_id', 'date'], 'dat_reservation_date_idx');
        });

        Schema::table('guest_additional_services', function (Blueprint $table) {
            $table->index(['reservation_id', 'check_in_id'], 'gas_reservation_checkin_idx');
            $table->index('room_number', 'gas_room_number_idx');
        });

        Schema::table('room_wise_ledgers', function (Blueprint $table) {
            $table->index('check_in_id', 'rwl_check_in_id_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('room_masters', function (Blueprint $table) {
            $table->dropIndex('rm_reservation_id_idx');
            $table->dropIndex('rm_date_room_idx');
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropIndex('ci_room_status_idx');
            $table->dropIndex('ci_reservation_status_idx');
            $table->dropIndex('ci_room_date_status_idx');
        });

        Schema::table('advances', function (Blueprint $table) {
            $table->dropIndex('adv_reservation_room_idx');
            $table->dropIndex('adv_date_idx');
        });

        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->dropIndex('dat_reservation_date_idx');
        });

        Schema::table('guest_additional_services', function (Blueprint $table) {
            $table->dropIndex('gas_reservation_checkin_idx');
            $table->dropIndex('gas_room_number_idx');
        });

        Schema::table('room_wise_ledgers', function (Blueprint $table) {
            $table->dropIndex('rwl_check_in_id_idx');
        });
    }
};
