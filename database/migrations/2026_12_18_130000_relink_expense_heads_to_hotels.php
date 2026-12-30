<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Masters -> Expenses new links:
     *   Hotel Name -> Head -> Sub Head
     *   Account Name -> Pay Modes (accounts are no longer linked to a hotel or to heads)
     * Each existing head takes the hotel of the account it was under.
     */
    public function up(): void
    {
        Schema::table('expense_heads', function (Blueprint $table) {
            $table->foreignId('expense_hotel_id')->nullable()->after('id')
                ->constrained('expense_hotels')->restrictOnDelete();
        });

        foreach (DB::table('expense_heads as h')->join('expense_accounts as a', 'a.id', '=', 'h.expense_account_id')
            ->get(['h.id', 'a.expense_hotel_id']) as $r) {
            DB::table('expense_heads')->where('id', $r->id)->update(['expense_hotel_id' => $r->expense_hotel_id]);
        }

        Schema::table('expense_heads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('expense_account_id');
        });
        Schema::table('expense_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('expense_hotel_id');
        });
    }

    public function down(): void
    {
        Schema::table('expense_accounts', function (Blueprint $table) {
            $table->foreignId('expense_hotel_id')->nullable()->after('id')->constrained('expense_hotels')->restrictOnDelete();
        });
        Schema::table('expense_heads', function (Blueprint $table) {
            $table->foreignId('expense_account_id')->nullable()->after('id')->constrained('expense_accounts')->restrictOnDelete();
            $table->dropConstrainedForeignId('expense_hotel_id');
        });
    }
};
