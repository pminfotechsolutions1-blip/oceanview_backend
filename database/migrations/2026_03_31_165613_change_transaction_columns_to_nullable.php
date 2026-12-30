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
            $table->decimal('cash', 10, 2)->nullable()->default(null)->change();
            $table->decimal('upi', 10, 2)->nullable()->default(null)->change();
            $table->decimal('card', 10, 2)->nullable()->default(null)->change();
            $table->decimal('credit', 10, 2)->nullable()->default(null)->change();
            $table->decimal('cheque', 10, 2)->nullable()->default(null)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('day_amount_transactions', function (Blueprint $table) {
            $table->decimal('cash', 10, 2)->default(0)->change();
            $table->decimal('upi', 10, 2)->default(0)->change();
            $table->decimal('card', 10, 2)->default(0)->change();
            $table->decimal('credit', 10, 2)->default(0)->change();
            $table->decimal('cheque', 10, 2)->default(0)->change();
        });
    }
};
