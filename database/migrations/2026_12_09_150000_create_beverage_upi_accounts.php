<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Masters -> Beverages: which UPI account (MARINA / KAMALA ...) receives the beverages UPI money.
     * Every change is a new row (latest = current). Each UPI stock sale keeps the account of its own time
     * in stock_sales.account_name, so a change applies only to sales from then on.
     */
    public function up(): void
    {
        Schema::create('beverage_upi_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('account_name');
            $table->string('user_name')->nullable();
            $table->timestamps();
        });

        Schema::table('stock_sales', function (Blueprint $table) {
            $table->string('account_name')->nullable()->after('pay_mode');
        });

        // Until now beverages UPI went to the first account: keep that for the existing sales
        $first = DB::table('account_names')->orderBy('id')->value('account_name');
        if ($first) {
            $first = trim($first);
            DB::table('beverage_upi_accounts')->insert(['account_name' => $first, 'user_name' => 'SYSTEM', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('stock_sales')->whereRaw('UPPER(pay_mode) = ?', ['UPI'])->update(['account_name' => $first]);
        }
    }

    public function down(): void
    {
        Schema::table('stock_sales', function (Blueprint $table) {
            $table->dropColumn('account_name');
        });
        Schema::dropIfExists('beverage_upi_accounts');
    }
};
