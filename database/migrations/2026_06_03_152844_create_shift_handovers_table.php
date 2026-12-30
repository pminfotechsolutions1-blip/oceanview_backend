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
        Schema::create('shift_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')->constrained()->onDelete('cascade');
            $table->string('handed_over_to')->nullable();
            
            $table->decimal('expected_cash', 15, 2)->default(0);
            $table->decimal('actual_cash', 15, 2)->default(0);
            
            $table->decimal('expected_upi', 15, 2)->default(0);
            $table->decimal('actual_upi', 15, 2)->default(0);
            
            $table->decimal('expected_card', 15, 2)->default(0);
            $table->decimal('actual_card', 15, 2)->default(0);
            
            $table->decimal('difference_amount', 15, 2)->default(0);
            $table->text('notes')->nullable();
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shift_handovers');
    }
};
