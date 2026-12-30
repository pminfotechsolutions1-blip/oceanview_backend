<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additional-service payments (ADS receipts) used the service id as the receipt number, which was also
     * the only link back to the service. Link them by a column instead, so ADS receipts can follow the
     * common receipt serial (the transaction id) like Rcp receipts.
     */
    public function up(): void
    {
        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('guest_additional_service_id')->nullable()->after('reservation_id')->index();
        });

        // Backfill: "ADS-0003-UPI 400/-" -> service 3, receipt renumbered to the transaction id
        DB::table('day_amount_transactions')->where('receipt_no', 'LIKE', 'ADS-%')->orderBy('id')
            ->get(['id', 'receipt_no'])
            ->each(function ($tx) {
                if (!preg_match('/^ADS-(\d+)(-.*)?$/i', (string) $tx->receipt_no, $m)) {
                    return;
                }
                DB::table('day_amount_transactions')->where('id', $tx->id)->update([
                    'guest_additional_service_id' => (int) $m[1],
                    'receipt_no' => 'ADS-' . str_pad($tx->id, 4, '0', STR_PAD_LEFT) . ($m[2] ?? ''),
                ]);
            });
    }

    public function down(): void
    {
        // Restore the service-id numbering before dropping the link
        DB::table('day_amount_transactions')->whereNotNull('guest_additional_service_id')
            ->where('receipt_no', 'LIKE', 'ADS-%')
            ->get(['id', 'receipt_no', 'guest_additional_service_id'])
            ->each(function ($tx) {
                DB::table('day_amount_transactions')->where('id', $tx->id)->update([
                    'receipt_no' => preg_replace('/^ADS-\d+/i', 'ADS-' . str_pad($tx->guest_additional_service_id, 4, '0', STR_PAD_LEFT), $tx->receipt_no),
                ]);
            });

        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->dropIndex(['guest_additional_service_id']);
            $table->dropColumn('guest_additional_service_id');
        });
    }
};
