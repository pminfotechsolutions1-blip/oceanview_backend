<?php

namespace App\Http\Controllers;

use App\Models\RoomAvailability;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RoomAvailabilityController extends Controller
{
    public function index(Request $request)
    {
        $date = $request->get('date', date('Y-m-d'));
        
        // Fetch all rooms and join with availability for the specific date
        $roomsWithStatus = \App\Models\Room::leftJoin('room_availabilities', function($join) use ($date) {
                                $join->on('rooms.id', '=', 'room_availabilities.room_id')
                                     ->where('room_availabilities.date', '=', $date);
                            })
                            // Join with room status icons (defaulting to AVAILABLE icon if no record exists)
                            ->leftJoin('room_status_icons', function($join) {
                                $join->on(DB::raw('COALESCE(room_availabilities.status, "AVAILABLE")'), '=', 'room_status_icons.name');
                            })
                            ->select(
                                'rooms.id as room_id', 
                                'rooms.room_number', 
                                DB::raw('COALESCE(room_availabilities.status, "AVAILABLE") as status'),
                                'room_status_icons.icon as status_icon',
                                DB::raw('COALESCE(room_availabilities.guest_name, "") as guest_name'),
                                'room_availabilities.reservation_id',
                                DB::raw("'$date' as date")
                            )
                            ->get();

        return response()->json($roomsWithStatus);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'room_id' => 'required|exists:rooms,id',
            'room_number' => 'required|string',
            'status' => 'required|string',
            'date' => 'required|date',
            'guest_name' => 'nullable|string',
            'reservation_id' => 'nullable|integer',
        ]);

        $availability = RoomAvailability::updateOrCreate(
            ['room_id' => $validated['room_id'], 'date' => $validated['date']],
            $validated
        );

        return response()->json($availability, 201);
    }

    public function show(RoomAvailability $roomAvailability)
    {
        return response()->json($roomAvailability);
    }

    public function update(Request $request, RoomAvailability $roomAvailability)
    {
        $validated = $request->validate([
            'status' => 'sometimes|string',
            'guest_name' => 'nullable|string',
            'reservation_id' => 'nullable|integer',
        ]);

        $roomAvailability->update($validated);

        return response()->json($roomAvailability);
    }

    public function summary(Request $request)
    {
        $date = $request->get('date', date('Y-m-d'));
        
        $totalRooms = \App\Models\Room::count();
        $statuses = RoomAvailability::where('date', $date)
                    ->select('status', DB::raw('count(*) as count'))
                    ->groupBy('status')
                    ->pluck('count', 'status');

        $occupiedReservedOther = $statuses->sum();
        $availableCount = $totalRooms - $occupiedReservedOther;

        // Add AVAILABLE status explicitly to the counts
        $finalStatusCounts = $statuses->toArray();
        $finalStatusCounts['AVAILABLE'] = $availableCount;

        return response()->json([
            'date' => $date,
            'total_rooms' => $totalRooms,
            'status_counts' => $finalStatusCounts,
            'available_calculated' => $availableCount
        ]);
    }

    public function destroy(RoomAvailability $roomAvailability)
    {
        $roomAvailability->delete();
        return response()->json(['message' => 'Status reset to VACANT (record deleted)']);
    }
}
