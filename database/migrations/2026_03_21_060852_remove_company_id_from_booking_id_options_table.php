<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
   public function down()
{
    Schema::table('booking_id_options', function (Blueprint $table) {
        if (!Schema::hasColumn('booking_id_options', 'company_id')) {
            $table->unsignedBigInteger('company_id')->nullable();
        }
    });
}
};
