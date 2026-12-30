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
        Schema::create('room_availabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('rooms')->onDelete('cascade');
            $table->string('room_number'); // Keep for easy access
            $table->string('status')->default('VACANT'); // VACANT, OCCUPIED, RESERVED, MAINTENANCE, etc.
            $table->date('date');
            $table->string('guest_name')->nullable();
            $table->unsignedBigInteger('reservation_id')->nullable(); 
            $table->timestamps();
            
            // Allow only one status per room per day
            $table->unique(['room_id', 'date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('room_availabilities');
    }
};
