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
        Schema::table('company_masters', function (Blueprint $table) {
            // Rates
            $table->decimal('single_person_rate', 10, 2)->default(0)->after('gst_percentage');
            $table->decimal('double_person_rate', 10, 2)->default(0)->after('single_person_rate');
            $table->decimal('triple_person_rate', 10, 2)->default(0)->after('double_person_rate');
            $table->decimal('quad_person_rate', 10, 2)->default(0)->after('triple_person_rate');
            
            // Timings
            $table->string('check_in_time')->nullable()->after('quad_person_rate');
            $table->string('check_out_time')->nullable()->after('check_in_time');
            $table->string('time_set')->nullable()->after('check_out_time');
            
            // Early Check In Settings
            $table->string('early_check_in_start_time')->nullable()->after('time_set');
            $table->string('early_check_in_end_time')->nullable()->after('early_check_in_start_time');
            $table->decimal('early_check_in_amount', 10, 2)->default(0)->after('early_check_in_end_time');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('company_masters', function (Blueprint $table) {
            $table->dropColumn([
                'single_person_rate',
                'double_person_rate',
                'triple_person_rate',
                'quad_person_rate',
                'check_in_time',
                'check_out_time',
                'time_set',
                'early_check_in_start_time',
                'early_check_in_end_time',
                'early_check_in_amount'
            ]);
        });
    }
};
