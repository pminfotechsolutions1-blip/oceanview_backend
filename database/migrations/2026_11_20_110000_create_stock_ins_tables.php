<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One stock-in entry (a purchase / delivery), like one filled sheet
        Schema::create('stock_ins', function (Blueprint $table) {
            $table->id();
            $table->date('entry_date');
            $table->string('remarks')->nullable();
            $table->unsignedInteger('total_qty')->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('user_name')->nullable();
            $table->timestamps();
            $table->index('entry_date');
        });

        // The item lines of an entry: item, qty received, amount paid
        Schema::create('stock_in_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_in_id')->constrained('stock_ins')->cascadeOnDelete();
            $table->unsignedBigInteger('stock_item_id')->nullable();
            $table->string('item_name');
            $table->unsignedInteger('qty');
            $table->decimal('amount', 12, 2)->default(0);
            $table->timestamps();
            $table->index('stock_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_in_items');
        Schema::dropIfExists('stock_ins');
    }
};
