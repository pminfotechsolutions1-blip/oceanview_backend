<?php

namespace App\Http\Controllers;

use App\Models\CheckInTime;
use Illuminate\Http\Request;

class CheckInTimeController extends Controller
{
    /**
     * Store or Update Check-in Time via POST call.
     * Required inputs: checkin_id, time
     */
    public function store(Request $request)
    {
        $checkinId = $request->input('checkin_id') ?? $request->input('check_in_id') ?? $request->input('id');
        $timeInput = $request->input('time') ?? $request->input('check_in_time');

        if (empty($checkinId)) {
            return response()->json([
                'status'  => false,
                'message' => 'checkin_id is required.'
            ], 422);
        }

        if (empty($timeInput)) {
            return response()->json([
                'status'  => false,
                'message' => 'time is required.'
            ], 422);
        }

        $record = CheckInTime::updateOrCreate(
            ['checkin_id' => (string)$checkinId],
            ['time'       => (string)$timeInput]
        );

        return response()->json([
            'status'     => true,
            'message'    => 'Check-in time saved successfully.',
            'checkin_id' => $record->checkin_id,
            'time'       => $record->time,
            'data'       => $record
        ], 200);
    }

    /**
     * Get Check-in Time via GET call.
     * Parameter: checkin_id (via URL param or query string ?checkin_id=123)
     */
    public function show(Request $request, $checkin_id = null)
    {
        $id = $checkin_id ?? $request->query('checkin_id') ?? $request->query('check_in_id') ?? $request->query('id');

        if ($id) {
            $record = CheckInTime::where('checkin_id', (string)$id)->latest()->first();

            if (!$record) {
                return response()->json([
                    'status'  => false,
                    'message' => "No record found for checkin_id: {$id}"
                ], 404);
            }

            return response()->json([
                'status'     => true,
                'checkin_id' => $record->checkin_id,
                'time'       => $record->time,
                'data'       => $record
            ], 200);
        }

        $allRecords = CheckInTime::orderBy('id', 'desc')->get();

        return response()->json([
            'status' => true,
            'count'  => $allRecords->count(),
            'data'   => $allRecords
        ], 200);
    }
}
