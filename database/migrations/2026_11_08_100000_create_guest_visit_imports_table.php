<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Old guest visits uploaded from Excel (Customer Visits History → UPLOAD). Kept apart from check_ins so the
// old data shows in the guest's history only and never in reports / billing.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_visit_imports', function (Blueprint $table) {
            $table->id();
            $table->string('guest_name')->nullable();
            $table->string('phone_no', 30)->nullable();
            $table->string('phone_key', 15)->index();
            $table->string('room_no', 20)->nullable();
            $table->string('company_name')->nullable();
            $table->string('booking_id')->nullable();
            $table->date('check_in_date')->nullable();
            $table->date('check_out_date')->nullable();
            $table->string('visiting_purpose')->nullable();
            $table->string('booking_type')->nullable(); // DAY USE / MULTIPLE DAY
            $table->string('room_type')->nullable();    // CLASSIC AC
            $table->string('ep_cp', 20)->nullable();
            $table->decimal('oneday_rate', 12, 2)->default(0);
            $table->integer('nights')->default(1);
            $table->decimal('gross', 12, 2)->default(0);
            $table->string('source_file')->nullable();
            $table->string('uploaded_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_visit_imports');
    }
};
