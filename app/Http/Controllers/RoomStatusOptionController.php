<?php

namespace App\Http\Controllers;

use App\Models\RoomStatusOption;
use Illuminate\Http\Request;

class RoomStatusOptionController extends Controller
{
    public function index()
    {
        return response()->json(RoomStatusOption::where('is_active', true)->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|unique:room_status_options,name',
            'is_active' => 'sometimes|boolean',
        ]);

        $option = RoomStatusOption::create($validated);
        return response()->json($option, 201);
    }

    public function destroy(RoomStatusOption $roomStatusOption)
    {
        $roomStatusOption->delete();
        return response()->json(['message' => 'Option deleted successfully']);
    }

    /**
     * Initial Seed based on provided image
     */
    public function seedDefaults()
    {
        $options = [
            'AVAILABLE',
            'CHECK IN AC',
            'CHECK IN NON AC',
            'CONTINUE AC',
            'CONTINUE NON AC',
            'DAYUSE AC',
            'DAYUSE NON AC',
            'EXP AC',
            'EXP NON AC',
            'EXTRA ROOM',
            'NOTREADY',
            'RESERVED ROOM',
            'ROOMSHIFT',
            'MAINTENANCE',
            'DAYUSE AC',
            'DAYUSE NON AC',
            '3 HOURS AC',
            '3 HOURS NON AC',
            '6 HOURS AC',
            '6 HOURS NON AC',
            'NON AC ROOM',
            'BLOCK',
            'IN PROGRESS',
            'IN PROGRESS AVAILABLE',
            'IN PROGRESS NOTREADY',
        ];

        foreach ($options as $name) {
            RoomStatusOption::firstOrCreate(['name' => $name]);
        }

        return response()->json(['message' => 'Status options seeded successfully']);
    }
}
