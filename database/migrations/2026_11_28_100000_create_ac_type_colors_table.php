<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Masters: AC / NON AC colours. The dashboard room box border (beside the room number) takes the colour of the
// stay's room type (CLASSIC AC -> AC, CLASSIC NON AC -> NON AC: the longest name found in the room type wins).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ac_type_colors', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();   // AC, NON AC
            $table->string('color', 20);        // #RRGGBB
            $table->timestamps();
        });
        DB::table('ac_type_colors')->insert([
            ['name' => 'AC', 'color' => '#1E9BFF', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'NON AC', 'color' => '#F5E400', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('ac_type_colors');
    }
};
