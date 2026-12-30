<?php

namespace App\Http\Controllers;

use App\Models\RoomStatusIcon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class RoomStatusIconController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(RoomStatusIcon::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:room_status_icons',
            'color' => 'nullable|string|max:20',
        ]);

        $roomStatusIcon = RoomStatusIcon::create($validated);

        return response()->json($roomStatusIcon, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(RoomStatusIcon $roomStatusIcon)
    {
        return response()->json($roomStatusIcon);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, RoomStatusIcon $roomStatusIcon)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:room_status_icons,name,' . $roomStatusIcon->id,
            'color' => 'nullable|string|max:20',
        ]);

        $roomStatusIcon->update($validated);

        return response()->json($roomStatusIcon);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(RoomStatusIcon $roomStatusIcon)
    {
        $roomStatusIcon->delete();
        return response()->json(['message' => 'Room status icon deleted successfully']);
    }
}
