<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_visit_imports', function (Blueprint $table) {
            if (!Schema::hasColumn('guest_visit_imports', 'id_proof_type')) {
                $table->string('id_proof_type', 50)->nullable()->after('gross');
            }
            if (!Schema::hasColumn('guest_visit_imports', 'id_proof_no')) {
                $table->string('id_proof_no', 100)->nullable()->after('id_proof_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('guest_visit_imports', function (Blueprint $table) {
            $table->dropColumn(['id_proof_type', 'id_proof_no']);
        });
    }
};
