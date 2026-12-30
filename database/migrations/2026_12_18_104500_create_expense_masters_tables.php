<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Masters -> Expenses: Account Name (with pay mode CASH / UPI / BANK) -> Head -> Sub Head.
     * Separate from account_names (those are the UPI receiving accounts of the day transactions).
     */
    public function up(): void
    {
        Schema::create('expense_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('account_name');
            $table->string('pay_mode', 20);
            $table->timestamps();
        });

        Schema::create('expense_heads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_account_id')->constrained('expense_accounts')->restrictOnDelete();
            $table->string('head_name');
            $table->timestamps();
        });

        Schema::create('expense_sub_heads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_head_id')->constrained('expense_heads')->restrictOnDelete();
            $table->string('sub_head_name');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_sub_heads');
        Schema::dropIfExists('expense_heads');
        Schema::dropIfExists('expense_accounts');
    }
};
