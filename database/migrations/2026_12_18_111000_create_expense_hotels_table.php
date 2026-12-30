<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Masters -> Expenses: Hotel Name -> Account Name (+ pay modes) -> Head -> Sub Head.
     * Accounts made before this have no hotel (null) until edited.
     */
    public function up(): void
    {
        Schema::create('expense_hotels', function (Blueprint $table) {
            $table->id();
            $table->string('hotel_name')->unique();
            $table->timestamps();
        });

        Schema::table('expense_accounts', function (Blueprint $table) {
            $table->foreignId('expense_hotel_id')->nullable()->after('id')
                ->constrained('expense_hotels')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expense_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('expense_hotel_id');
        });
        Schema::dropIfExists('expense_hotels');
    }
};
