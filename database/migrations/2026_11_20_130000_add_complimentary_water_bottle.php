<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Company Settings: YES = ask at check-in whether to give the complimentary water bottle
        Schema::table('company_masters', function (Blueprint $table) {
            $table->string('complimentary_water_bottle', 10)->default('NO')->after('bill_generate');
        });

        // The check-in a complimentary bottle was given for (one per check-in)
        Schema::table('stock_sales', function (Blueprint $table) {
            $table->unsignedBigInteger('check_in_id')->nullable()->after('stock_item_id');
            $table->index('check_in_id');
        });
    }

    public function down(): void
    {
        Schema::table('stock_sales', function (Blueprint $table) {
            $table->dropIndex(['check_in_id']);
            $table->dropColumn('check_in_id');
        });
        Schema::table('company_masters', function (Blueprint $table) {
            $table->dropColumn('complimentary_water_bottle');
        });
    }
};
