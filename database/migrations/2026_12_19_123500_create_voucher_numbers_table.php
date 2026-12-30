<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One VOC-000N series for refund vouchers (refund_reports.id) and expenses (expenses.voucher_number).
     * voucher_numbers has one row, locked while a number is given (ExpenseController::nextVoucherNumber).
     */
    public function up(): void
    {
        $next = max(
            (int) DB::table('refund_reports')->max('id'),
            (int) DB::table('expenses')->max('refund_report_id')
        ) + 1;

        Schema::create('voucher_numbers', function (Blueprint $table) {
            $table->id();
            $table->timestamp('created_at')->nullable();
        });
        Schema::table('expenses', function (Blueprint $table) {
            $table->unsignedBigInteger('voucher_number')->nullable()->unique()->after('refund_report_id');
        });

        // expenses entered before this continue the series, oldest first (refund ones keep their own number)
        foreach (DB::table('expenses')->whereNull('refund_report_id')->orderBy('id')->pluck('id') as $id) {
            DB::table('expenses')->where('id', $id)->update(['voucher_number' => $next++]);
        }
        DB::table('voucher_numbers')->insert(['id' => $next - 1 ?: 1, 'created_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('voucher_number');
        });
        Schema::dropIfExists('voucher_numbers');
    }
};