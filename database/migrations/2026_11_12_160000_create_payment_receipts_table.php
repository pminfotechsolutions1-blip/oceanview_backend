<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_receipts')) {
            return;
        }
        Schema::create('payment_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_no', 30)->nullable()->index(); // PR-0001
            $table->string('name');
            $table->string('address', 500)->nullable();
            $table->text('description')->nullable();
            $table->date('receipt_date')->index();
            $table->time('receipt_time')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('pay_mode', 20);
            $table->unsignedBigInteger('account_id')->nullable();   // account_names.id (MARINA / KAMALA ...)
            $table->string('account_name')->nullable();
            $table->string('user_name')->nullable();
            $table->unsignedBigInteger('day_amount_transaction_id')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_receipts');
    }
};
