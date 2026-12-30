<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Every change of a company's account name, so older transactions keep the account of their own time. */
    public function up(): void
    {
        Schema::create('company_account_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('old_account')->nullable();
            $table->string('new_account')->nullable();
            $table->dateTime('changed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_account_changes');
    }
};
