<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One sale of a stock item (e.g. 2 water bottles to room 204)
        Schema::create('stock_sales', function (Blueprint $table) {
            $table->id();
            $table->date('sale_date');
            $table->unsignedBigInteger('stock_item_id');
            $table->string('item_name');
            $table->unsignedInteger('qty');
            $table->decimal('rate', 10, 2)->default(0);
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('room_number')->nullable();
            $table->string('guest_name')->nullable();
            $table->string('pay_mode')->nullable();
            $table->string('remarks')->nullable();
            $table->string('user_name')->nullable();
            $table->timestamps();
            $table->index('sale_date');
            $table->index('stock_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_sales');
    }
};
