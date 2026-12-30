<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Room items lent to a guest (ALL OUT, IRON BOX ...), returned at checkout.
     * room_items = master list; room_item_issues = each item given to a room (returned_at null = still pending).
     */
    public function up(): void
    {
        Schema::create('room_items', function (Blueprint $table) {
            $table->id();
            $table->string('item_name');
            $table->timestamps();
        });

        Schema::create('room_item_issues', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('room_item_id')->nullable();
            $table->string('item_name');
            $table->unsignedInteger('qty')->default(1);
            $table->unsignedBigInteger('check_in_id')->nullable()->index();
            $table->string('room_number', 50)->nullable();
            $table->string('guest_name')->nullable();
            $table->string('remarks')->nullable();
            $table->string('issued_by')->nullable();
            $table->dateTime('returned_at')->nullable()->index();
            $table->string('returned_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_item_issues');
        Schema::dropIfExists('room_items');
    }
};
