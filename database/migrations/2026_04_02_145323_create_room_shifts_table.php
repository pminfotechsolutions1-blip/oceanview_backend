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
        Schema::create('room_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('old_room_id');
            $table->unsignedBigInteger('new_room_id');
            $table->string('old_room_number');
            $table->string('new_room_number');
            $table->date('shift_date');
            $table->time('shift_time');
            $table->string('department_name')->nullable();
            $table->string('category')->nullable();
            $table->string('issue_type')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->foreign('reservation_id')->references('id')->on('reservations')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('room_shifts');
    }
};
