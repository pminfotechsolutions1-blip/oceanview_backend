<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * shifts.start_time was created as "TIMESTAMP ... ON UPDATE CURRENT_TIMESTAMP", so every update of a
     * shift row (close, user change) silently overwrote its start time. Keep the default, drop ON UPDATE.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE shifts MODIFY start_time TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE shifts MODIFY start_time TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    }
};
