<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_clearances', function (Blueprint $table) {
            $table->string('receipt_no')->nullable()->after('trans_no');   // CR-0001
            $table->string('pay_mode')->default('BANK')->after('receipt_no');
        });
    }

    public function down(): void
    {
        Schema::table('credit_clearances', function (Blueprint $table) {
            $table->dropColumn(['receipt_no', 'pay_mode']);
        });
    }
};
