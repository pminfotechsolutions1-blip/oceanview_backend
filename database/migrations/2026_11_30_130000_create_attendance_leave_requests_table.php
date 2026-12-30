<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Leave / weekly off requests: raised at reception (or by admin), admin approves or rejects.
// Only approved days show W / L on the monthly attendance grid.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('type', 2);                 // W = weekly off, L = leave
            $table->date('from_date');
            $table->date('to_date');
            $table->string('reason', 500)->nullable();
            $table->string('status', 10)->default('PENDING'); // PENDING / APPROVED / REJECTED
            $table->string('requested_by')->nullable();
            $table->string('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('admin_note', 500)->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'from_date', 'to_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_leave_requests');
    }
};
