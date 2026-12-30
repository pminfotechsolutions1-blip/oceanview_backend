<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Columns used in models/controllers that had no migration.
     * Guarded with hasColumn so it is safe on DBs where they were added manually.
     */
    private array $columns = [
        'check_ins' => [
            'original_gross'       => ['decimal', 'total_gross'],
            'hike_price'           => ['decimal', 'original_gross'],
            'low_price'            => ['boolean', 'tariff_by'],
            'low_price_approved'   => ['boolean', 'low_price'],
            'low_price_changed_by' => ['string', 'low_price_approved'],
        ],
        'reservations' => [
            'low_price'          => ['boolean', 'tariff_by'],
            'low_price_approved' => ['boolean', 'low_price'],
        ],
        'hotels' => [
            'gst_no' => ['string', 'address'],
        ],
        'advances' => [
            'food_plan' => ['string', 'ep_cp_plan'],
        ],
        'guest_images' => [
            'guest_name' => ['string', 'room_number'],
            'user_name'  => ['string', 'status'],
        ],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach ($this->columns as $tableName => $cols) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $cols) {
                foreach ($cols as $name => [$type, $after]) {
                    if (Schema::hasColumn($tableName, $name)) {
                        continue;
                    }
                    $column = match ($type) {
                        'decimal' => $table->decimal($name, 10, 2)->nullable(),
                        'boolean' => $table->boolean($name)->default(false),
                        default   => $table->string($name)->nullable(),
                    };
                    if (Schema::hasColumn($tableName, $after)) {
                        $column->after($after);
                    }
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach ($this->columns as $tableName => $cols) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $cols) {
                $existing = array_filter(array_keys($cols), fn ($c) => Schema::hasColumn($tableName, $c));
                if ($existing) {
                    $table->dropColumn(array_values($existing));
                }
            });
        }
    }
};
