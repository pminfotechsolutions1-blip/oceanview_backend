<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A multi-room No Show is billed per room: one invoice number per room ({"204": "HOV-..", ...}).
     * invoice_no keeps the first room's number.
     */
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->text('room_invoice_nos')->nullable()->after('invoice_no');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn('room_invoice_nos');
        });
    }
};
