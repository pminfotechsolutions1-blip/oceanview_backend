<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Attendance: admin can change the IN / OUT time or photo; keep who changed it and when.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->string('edited_by')->nullable()->after('out_by');
            $table->dateTime('edited_at')->nullable()->after('edited_by');
            $table->string('edit_note', 500)->nullable()->after('edited_at');
        });
    }

    public function down(): void
    {
        Schema::table('employee_attendances', function (Blueprint $table) {
            $table->dropColumn(['edited_by', 'edited_at', 'edit_note']);
        });
    }
};
