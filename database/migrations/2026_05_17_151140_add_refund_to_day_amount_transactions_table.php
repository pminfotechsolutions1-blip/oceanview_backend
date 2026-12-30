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
            if (!Schema::hasColumn('day_amount_transactions', 'refund')) {
                $table->decimal('refund', 10, 2)->default(0)->after('cheque');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('day_amount_transactions', function (Blueprint $table) {
            if (Schema::hasColumn('day_amount_transactions', 'refund')) {
                $table->dropColumn('refund');
            }
        });
    }
};
