<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Masters -> Expenses -> Pay Modes: user creates the pay modes; one Account Name can have many pay modes
     * (expense_account_pay_modes). Replaces the single expense_accounts.pay_mode column.
     */
    public function up(): void
    {
        Schema::create('expense_pay_modes', function (Blueprint $table) {
            $table->id();
            $table->string('mode_name')->unique();
            $table->timestamps();
        });

        Schema::create('expense_account_pay_modes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_account_id')->constrained('expense_accounts')->cascadeOnDelete();
            $table->foreignId('expense_pay_mode_id')->constrained('expense_pay_modes')->restrictOnDelete();
            $table->unique(['expense_account_id', 'expense_pay_mode_id'], 'exp_acc_mode_unique');
        });

        // starting pay modes; can be edited / deleted in the master
        $now = now();
        foreach (['CASH', 'UPI', 'BANK'] as $m) {
            DB::table('expense_pay_modes')->insert(['mode_name' => $m, 'created_at' => $now, 'updated_at' => $now]);
        }

        // keep any old single pay mode as a link, then drop the column
        foreach (DB::table('expense_accounts')->whereNotNull('pay_mode')->get() as $a) {
            $modeId = DB::table('expense_pay_modes')->where('mode_name', $a->pay_mode)->value('id')
                ?? DB::table('expense_pay_modes')->insertGetId(['mode_name' => $a->pay_mode, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('expense_account_pay_modes')->insertOrIgnore(['expense_account_id' => $a->id, 'expense_pay_mode_id' => $modeId]);
        }
        Schema::table('expense_accounts', function (Blueprint $table) {
            $table->dropColumn('pay_mode');
        });
    }

    public function down(): void
    {
        Schema::table('expense_accounts', function (Blueprint $table) {
            $table->string('pay_mode', 20)->nullable();
        });
        Schema::dropIfExists('expense_account_pay_modes');
        Schema::dropIfExists('expense_pay_modes');
    }
};
