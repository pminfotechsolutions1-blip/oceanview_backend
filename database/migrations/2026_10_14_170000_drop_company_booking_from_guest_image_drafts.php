<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Dummy submissions do not collect company name / booking id */
    public function up(): void
    {
        Schema::table('guest_image_drafts', function (Blueprint $table) {
            $table->dropColumn(['company_name', 'booking_id']);
        });
    }

    public function down(): void
    {
        Schema::table('guest_image_drafts', function (Blueprint $table) {
            $table->string('company_name')->nullable()->after('guest_name');
            $table->string('booking_id')->nullable()->after('company_name');
        });
    }
};
