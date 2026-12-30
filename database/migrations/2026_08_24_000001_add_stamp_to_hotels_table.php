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
        if (!Schema::hasColumn('hotels', 'stamp')) {
            Schema::table('hotels', function (Blueprint $table) {
                $table->string('stamp', 255)->nullable()->after('logo');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('hotels', 'stamp')) {
            Schema::table('hotels', function (Blueprint $table) {
                $table->dropColumn('stamp');
            });
        }
    }
};
