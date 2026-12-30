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
        Schema::table('day_amount_transactions', function (Blueprint $table) {
            // Guard each column with hasColumn() to avoid duplicate errors

            if (!Schema::hasColumn('day_amount_transactions', 'booking_type')) {
                $table->string('booking_type')->nullable()->after('guest_phone_no');
            }
            if (!Schema::hasColumn('day_amount_transactions', 'room_type')) {
                $table->string('room_type')->nullable()->after('booking_type');
            }
            if (!Schema::hasColumn('day_amount_transactions', 'old_amount')) {
                $table->decimal('old_amount', 10, 2)->nullable()->after('cheque');
            }
            if (!Schema::hasColumn('day_amount_transactions', 'old_pay_mode')) {
                $table->string('old_pay_mode')->nullable()->after('old_amount');
            }
            if (!Schema::hasColumn('day_amount_transactions', 'adv_type')) {
                $table->string('adv_type')->nullable()->after('old_pay_mode');
            }
            if (!Schema::hasColumn('day_amount_transactions', 'tariff_by')) {
                $table->string('tariff_by')->nullable()->after('adv_type');
            }
            if (!Schema::hasColumn('day_amount_transactions', 'receipt_date')) {
                $table->date('receipt_date')->nullable()->after('tariff_by');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->dropColumn([
                'check_in_guest_name',
                'guest_phone_no',
                'booking_type',
                'room_type',
                'old_amount',
                'old_pay_mode',
                'adv_type',
                'tariff_by',
                'receipt_date',
            ]);
        });
    }
};
