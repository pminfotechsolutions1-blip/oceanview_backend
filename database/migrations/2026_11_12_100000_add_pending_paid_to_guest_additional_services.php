<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additional Services → PENDING: the Present Paid typed when the charge was saved as pending (not received yet).
// It is shown again in Present Paid when the record is opened, to be paid with UPDATE.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_additional_services', function (Blueprint $table) {
            $table->decimal('pending_paid', 12, 2)->nullable()->after('present_paid');
        });
    }

    public function down(): void
    {
        Schema::table('guest_additional_services', function (Blueprint $table) {
            $table->dropColumn('pending_paid');
        });
    }
};
