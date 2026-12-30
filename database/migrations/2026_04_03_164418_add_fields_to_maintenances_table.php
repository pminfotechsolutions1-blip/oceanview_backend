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
        Schema::table('maintenances', function (Blueprint $table) {
            $table->unsignedBigInteger('room_id')->nullable();
            $table->string('room_number')->nullable();
            $table->string('shift_to')->nullable();
            $table->string('current_condition')->default('AVAILABLE'); // For display in table
            $table->string('status')->default('IN PROGRESS');
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('payment_mode')->nullable();
            $table->text('payment_remarks')->nullable();
            $table->timestamp('issue_time')->nullable();
            $table->string('user_name')->nullable();
            $table->date('date')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('maintenances', function (Blueprint $table) {
            //
        });
    }
};
