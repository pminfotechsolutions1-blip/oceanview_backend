<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dummy (draft) guest submissions: ID photos / details collected from a customer before the stay.
     * Kept apart from guest_images so check-in never picks them up; moved to guest_images on demand.
     */
    public function up(): void
    {
        Schema::create('guest_image_drafts', function (Blueprint $table) {
            $table->id();
            $table->string('phone_number', 20);
            $table->string('guest_name')->nullable();
            $table->string('company_name')->nullable();
            $table->string('booking_id')->nullable();
            $table->string('room_number')->nullable();
            $table->text('images')->nullable();
            $table->string('user_name')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('DRAFT'); // DRAFT | MOVED
            $table->unsignedBigInteger('moved_to_id')->nullable(); // guest_images.id after the move
            $table->timestamp('moved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index('phone_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_image_drafts');
    }
};
