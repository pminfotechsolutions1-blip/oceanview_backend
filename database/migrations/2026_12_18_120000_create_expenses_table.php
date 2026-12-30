<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Expenses Details entries (sidebar EXPENSES -> EXPENSES DETAILS).
     * Ids point to the Expenses masters; the names are copied too so an old entry still shows
     * the names of its own time if a master is renamed or deleted later.
     */
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('expense_hotel_id')->nullable();
            $table->string('hotel_name')->nullable();
            $table->unsignedBigInteger('expense_head_id')->nullable();
            $table->string('head_name')->nullable();
            $table->unsignedBigInteger('expense_sub_head_id')->nullable();
            $table->string('sub_head_name')->nullable();
            $table->unsignedBigInteger('expense_account_id')->nullable();
            $table->string('account_name')->nullable();
            $table->string('pay_mode', 50)->nullable();
            $table->string('room_no', 20)->nullable();
            $table->date('expense_date');
            $table->decimal('amount', 12, 2)->default(0);
            $table->text('remarks')->nullable();
            $table->string('image')->nullable();
            $table->string('user_name')->nullable();
            $table->timestamps();
            $table->index('expense_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
