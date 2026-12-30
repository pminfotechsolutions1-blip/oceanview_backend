<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Company Settings rates: NULL = not applicable (person count not offered, shown N/A); 0 = a real 0 rate
// (e.g. HOUSE GUEST). The columns were NOT NULL DEFAULT 0, so an empty / unticked rate was saved as 0.
return new class extends Migration
{
    private array $cols = ['single_person_rate', 'double_person_rate', 'triple_person_rate', 'quad_person_rate'];

    public function up(): void
    {
        foreach ($this->cols as $c) {
            DB::statement("ALTER TABLE company_masters MODIFY {$c} DECIMAL(10,2) NULL DEFAULT NULL");
        }
    }

    public function down(): void
    {
        foreach ($this->cols as $c) {
            DB::statement("UPDATE company_masters SET {$c} = 0 WHERE {$c} IS NULL");
            DB::statement("ALTER TABLE company_masters MODIFY {$c} DECIMAL(10,2) NOT NULL DEFAULT 0.00");
        }
    }
};
