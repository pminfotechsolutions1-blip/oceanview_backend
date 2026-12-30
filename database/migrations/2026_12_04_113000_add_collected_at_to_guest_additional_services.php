<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // ALL OUT: when it was taken back from the room (YES in the COLLECT ALL OUT popup)
    public function up(): void
    {
        Schema::table('guest_additional_services', function (Blueprint $table) {
            $table->timestamp('collected_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('guest_additional_services', function (Blueprint $table) {
            $table->dropColumn('collected_at');
        });
    }
};
