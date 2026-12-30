<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How many of each room item the hotel has (e.g. 10 ALL OUT). Available = total - given and not returned. */
    public function up(): void
    {
        Schema::table('room_items', function (Blueprint $table) {
            $table->unsignedInteger('total_qty')->default(0)->after('item_name');
        });
    }

    public function down(): void
    {
        Schema::table('room_items', function (Blueprint $table) {
            $table->dropColumn('total_qty');
        });
    }
};
