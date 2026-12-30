<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admin "Pending": an item not returned is allowed to stay pending (so the room can check out).
     * Keeps who did it (name + role), when, and who was on shift at that time.
     */
    public function up(): void
    {
        Schema::table('room_item_issues', function (Blueprint $table) {
            $table->string('pending_by')->nullable()->after('returned_by');
            $table->string('pending_role')->nullable()->after('pending_by');
            $table->dateTime('pending_at')->nullable()->after('pending_role');
            $table->string('pending_shift_user')->nullable()->after('pending_at');
        });
    }

    public function down(): void
    {
        Schema::table('room_item_issues', function (Blueprint $table) {
            $table->dropColumn(['pending_by', 'pending_role', 'pending_at', 'pending_shift_user']);
        });
    }
};
