<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Each cleared booking also posts a "CREDIT CLEARANCE" Day Amount row (the money received in bank);
// the link lets a deleted clearance remove its Day Amount rows too.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_clearance_items', function (Blueprint $table) {
            $table->unsignedBigInteger('day_amount_transaction_id')->nullable()->after('paid_amount');
        });
    }

    public function down(): void
    {
        Schema::table('credit_clearance_items', function (Blueprint $table) {
            $table->dropColumn('day_amount_transaction_id');
        });
    }
};
