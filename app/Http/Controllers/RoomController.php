<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Models\RoomMaster;
use Illuminate\Http\Request;

class RoomController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(Room::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'room_number' => 'required|string|max:50|unique:rooms',
        ]);

        $room = Room::create($validated);

        // --- Auto Create Entry in Room Master (Dashboard) ---
        RoomMaster::create([
            'room_id' => $room->id,
            'room_number' => $room->room_number,
            'status' => 'NOTREADY',
            'date' => date('Y-m-d'),
            'start_time' => '00:00:00',
            'end_time' => '23:59:59',
        ]);

        return response()->json($room, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Room $room)
    {
        return response()->json($room);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Room $room)
    {
        $validated = $request->validate([
            'room_number' => 'required|string|max:50|unique:rooms,room_number,' . $room->id,
        ]);

        $room->update($validated);

        // --- Auto Update Matching entries in Room Master ---
        RoomMaster::where('room_id', $room->id)->update([
            'room_number' => $room->room_number
        ]);

        return response()->json($room);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Room $room)
    {
        $room->delete();
        return response()->json(['message' => 'Room deleted successfully']);
    }
}
