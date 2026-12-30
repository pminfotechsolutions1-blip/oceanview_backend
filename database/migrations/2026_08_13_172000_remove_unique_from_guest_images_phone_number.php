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
        Schema::table('guest_images', function (Blueprint $table) {
            try {
                $table->dropUnique('guest_images_phone_number_unique');
            } catch (\Throwable $e) {
                // index may already be dropped
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('guest_images', function (Blueprint $table) {
            $table->string('phone_number')->unique()->change();
        });
    }
};
