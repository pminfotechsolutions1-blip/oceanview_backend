<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RoomStatusIconSeeder extends Seeder
{
    public function run(): void
    {
        $statuses = [
            ['name' => 'AVAILABLE', 'color' => '#28a745'],
            ['name' => 'RESERVED', 'color' => '#6f42c1'],
            ['name' => 'ROOM RESERVED', 'color' => '#8e44ad'],
            ['name' => 'CHECK IN AC', 'color' => '#dc3545'],
            ['name' => 'CHECK IN NON AC', 'color' => '#fd7e14'],
            ['name' => 'DAYUSE AC', 'color' => '#17a2b8'],
            ['name' => 'DAYUSE NON AC', 'color' => '#20c997'],
            ['name' => 'NOT READY', 'color' => '#ffc107'],
            ['name' => 'MAINTENANCE', 'color' => '#007bff'],
            ['name' => 'BLOCK', 'color' => '#6c757d'],
            ['name' => 'IN PROGRESS', 'color' => '#e83e8c'],
        ];

        foreach ($statuses as $status) {
            DB::table('room_status_icons')->updateOrInsert(
                ['name' => $status['name']],
                [
                    'color' => $status['color'],
                    'created_at' => now(),
                    'updated_at' => now()
                ]
            );
        }
    }
}
