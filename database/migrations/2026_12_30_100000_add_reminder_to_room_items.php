<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Room Items reminder: every day between remind_from and remind_to, the "COLLECT ITEM" popup comes remind_count times
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_items', function (Blueprint $table) {
            if (!Schema::hasColumn('room_items', 'remind_from')) $table->time('remind_from')->nullable()->after('total_qty');
            if (!Schema::hasColumn('room_items', 'remind_to')) $table->time('remind_to')->nullable()->after('remind_from');
            if (!Schema::hasColumn('room_items', 'remind_count')) $table->unsignedSmallInteger('remind_count')->default(0)->after('remind_to');
        });
    }

    public function down(): void
    {
        Schema::table('room_items', function (Blueprint $table) {
            $table->dropColumn(['remind_from', 'remind_to', 'remind_count']);
        });
    }
};
