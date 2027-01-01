<?php

namespace App\Http\Controllers;

use App\Models\Maintenance;
use Illuminate\Http\Request;

class MaintenanceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = Maintenance::query();

        if ($request->has('room_id')) {
            $query->where('room_id', $request->room_id);
        }

        if ($request->has('room_number')) {
            $query->where('room_number', $request->room_number);
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        return response()->json($query->orderBy('id', 'desc')->get());
    }

    public function store(Request $request)
    {
        \DB::beginTransaction();
        try {
            $validated = $request->validate([
                'room_id' => 'required|exists:rooms,id',
                'room_number' => 'required|string',
                'department_name' => 'required|string|max:255',
                'category' => 'required|string|max:255',
                'remark' => 'nullable|string',
                'date' => 'required|date',
                'issue_type' => 'nullable|string|max:255',
            ]);

            // Force date to strict Y-m-d format to prevent timestamp comparison bugs
            $validated['date'] = date('Y-m-d', strtotime($validated['date']));

            // --- 0. AUTO-SHIFT RESERVATIONS ---
            $overlappingReservations = \App\Models\RoomMaster::where('room_id', $validated['room_id'])
                ->where('date', '>=', $validated['date'])
                ->whereNotNull('reservation_id')
                ->with('reservation')
                ->get()
                ->groupBy('reservation_id');

            $roomMasterController = new \App\Http\Controllers\RoomMasterController();

            $hasActiveUnshiftedReservation = false;

            // Guests already shifted to another room: their old slot here must not keep the room "occupied"
            $shiftedOutIds = $overlappingReservations->keys()
                ->filter(fn ($id) => \App\Models\RoomMaster::guestShiftedOut($validated['room_id'], $id))->values()->all();
            $notShiftedOut = fn ($q) => $q->whereNull('reservation_id')->orWhereNotIn('reservation_id', $shiftedOutIds);

            foreach ($overlappingReservations as $reservationId => $slots) {
                if (in_array($reservationId, $shiftedOutIds)) continue;
                $reservation = $slots->first()->reservation;
                if (!$reservation) continue;

                // Skip checked-in guests, this requires manual room shift
                if (in_array(strtoupper($reservation->status), ['CHECKED-IN', 'PARTIALLY CHECKED-OUT'])) {
                    $hasActiveUnshiftedReservation = true;
                    continue; // Skip auto-shifting, let them check out normally
                }

                // Skip past/completed
                if (in_array(strtoupper($reservation->status), ['CHECKED-OUT', 'CANCELLED', 'NO SHOW'])) {
                    continue;
                }

                $checkInDate = $reservation->check_in_date instanceof \DateTimeInterface 
                                ? $reservation->check_in_date 
                                : new \DateTime($reservation->check_in_date);
                $checkOutDate = $reservation->check_out_date instanceof \DateTimeInterface 
                                ? $reservation->check_out_date 
                                : new \DateTime($reservation->check_out_date);
                
                $newRoom = null;
                
                $currentRoomsOfReservation = \App\Models\RoomMaster::where('reservation_id', $reservationId)
                    ->pluck('room_id')
                    ->toArray();

                // Find ANY available room in the hotel in numerical order, excluding rooms already part of this reservation
                $allOtherRooms = \App\Models\Room::where('id', '!=', $validated['room_id'])
                    ->whereNotIn('id', $currentRoomsOfReservation)
                    ->orderByRaw('CAST(room_number AS UNSIGNED) ASC')
                    ->orderBy('room_number', 'ASC')
                    ->get();
                foreach ($allOtherRooms as $altRoom) {
                    $isAvailable = $roomMasterController->checkRoomAvailability(
                        $altRoom->id, $checkInDate, $checkOutDate,
                        $reservation->original_check_in_time ?? $reservation->check_in_time ?? '12:00:00',
                        $reservation->original_check_out_time ?? $reservation->check_out_time ?? '11:00:00',
                        false, $reservationId
                    );
                    if ($isAvailable) {
                        $newRoom = $altRoom;
                        break;
                    }
                }

                if (!$newRoom) {
                    // Don't throw an Exception. Let the guest stay in the room.
                    // The system will automatically place the room in MAINTENANCE after checkout.
                    $hasActiveUnshiftedReservation = true;
                } else {
                    // Shift RoomMaster slots
                    \App\Models\RoomMaster::where('reservation_id', $reservationId)
                        ->where('room_id', $validated['room_id'])
                        ->update([
                            'room_id' => $newRoom->id,
                            'room_number' => $newRoom->room_number
                        ]);
                    
                    // Update Advances
                    \App\Models\Advance::where('reservation_id', $reservationId)
                        ->where('room_number', $validated['room_number'])
                        ->update(['room_number' => $newRoom->room_number]);

                    // Update DayAmountTransaction
                    \App\Models\DayAmountTransaction::where('reservation_id', $reservationId)
                        ->where('room_number', $validated['room_number'])
                        ->update(['room_number' => $newRoom->room_number]);
                }
            }

            // 0. Resolve current status for record keeping
            $currentStatus = \App\Models\RoomMaster::resolveStatus($validated['room_id'], $validated['date'])->status;

            $performingUser = $request->user() ? $request->user()->name : ($request->input('user_name') ?: 'ADMIN');

            // 1. Create Maintenance Record
            $maintenance = Maintenance::create([
                'room_id' => $validated['room_id'],
                'room_number' => $validated['room_number'],
                'department_name' => $validated['department_name'],
                'category' => $validated['category'],
                'remark' => $validated['remark'] ?? null,
                'date' => $validated['date'],
                // No default: the create form has no sub-category, and "CLEANING" was showing on every record
                'issue_type' => $validated['issue_type'] ?? '',
                'status' => 'Maintenance',
                'current_condition' => $currentStatus,
                'issue_time' => date('Y-m-d H:i:s'),
                'user_name' => $performingUser,
            ]);

            // Double check for direct check-ins (which have reservation_id = null)
            $activeOccupancy = \App\Models\RoomMaster::where('room_id', $validated['room_id'])
                ->where('date', '>=', $validated['date'])
                ->where($notShiftedOut)
                ->whereNotIn('status', ['AVAILABLE', 'Available', 'READY', 'IN PROGRESS AVAILABLE', 'NOTREADY', 'NOT READY', 'MAINTENANCE', 'BLOCK', 'BLOCKED', 'ROOM SHIFT', 'IN PROGRESS', 'WAITING', 'CLEANING', 'CLEARED', 'COMPLETED'])
                ->exists();

            if ($activeOccupancy) {
                $hasActiveUnshiftedReservation = true;
            }

            if (!$hasActiveUnshiftedReservation) {
                // 2. BLOCK the room in RoomMaster (Current Date) if it's not currently occupied
                $isOccupiedToday = \App\Models\RoomMaster::where('room_id', $validated['room_id'])
                    ->where('date', $validated['date'])
                ->where($notShiftedOut)
                ->where(function($q) {
                    $q->where('status', 'like', 'CHECK%')
                      ->orWhere('status', 'like', 'DAYUSE%')
                      ->orWhere('status', 'like', '%HOURS%')
                      ->orWhere('status', 'like', 'RESERVED%');
                })->exists();

            $priorityIssue = \App\Models\Maintenance::getPriorityIssue($validated['room_id']);
            $displayStatus = 'MAINTENANCE';
            $statusDescription = 'Under Maintenance: ' . ($validated['remark'] ?? 'Manual Complaint');

            if ($priorityIssue) {
                $displayStatus = $priorityIssue->status;
                if ($displayStatus === 'IN PROGRESS AVAILABLE') {
                    $displayStatus = 'IN PROGRESS NOT READY';
                }
                $statusDescription = $priorityIssue->remark;
            }

            if (!$isOccupiedToday) {
                \App\Models\RoomMaster::updateOrCreate(
                    [
                        'room_id' => $validated['room_id'],
                        'date' => $validated['date'],
                        'reservation_id' => null
                    ],
                    [
                        'room_number' => $validated['room_number'],
                        'status' => $displayStatus,
                        'start_time' => '00:00:00',
                        'end_time' => '23:59:59',
                        'guest_name' => $statusDescription,
                        'user_name' => $performingUser,
                        'tariff_by' => $performingUser,
                    ]
                );
            }

            // 3. Clear/Update FUTURE AVAILABLE slots to ensure inheritance works or shows status
            \App\Models\RoomMaster::where('room_id', $validated['room_id'])
                ->where('date', '>', $validated['date'])
                ->whereNull('reservation_id')
                ->whereIn('status', ['AVAILABLE', 'Available', 'NOTREADY', 'NOT READY', 'READY', 'WAITING', 'CLEANING', 'BLOCK', 'BLOCKED', 'CLEARED', 'COMPLETED', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'IN PROGRESS', 'MAINTENANCE', 'ROOM SHIFT'])
                ->update([
                    'status' => $displayStatus,
                    'guest_name' => $statusDescription,
                    'user_name' => $performingUser,
                    'tariff_by' => $performingUser,
                ]);
            }

            \DB::commit();
            return response()->json($maintenance, 201);
        } catch (\Exception $e) {
            \DB::rollBack();
            return response()->json([
                'error' => 'Failed to create maintenance record',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Maintenance $maintenance)
    {
        return response()->json($maintenance);
    }

    public function update(Request $request, Maintenance $maintenance)
    {
        \DB::beginTransaction();
        try {
            // Force capture input from multiple sources for PUT stability
            $input = $request->input();
            if (empty($input)) {
                $input = $request->json()->all();
            }
            if (empty($input)) {
                $decoded = json_decode($request->getContent(), true);
                if ($decoded)
                    $input = $decoded;
            }

            // If we still have NO data to update, don't pretend it worked
            if (empty($input) || !isset($input['status'])) {
                return response()->json([
                    'error' => 'No update data found in the request body.',
                    'received_raw' => substr($request->getContent(), 0, 100) // For debugging
                ], 422);
            }

            // Update the maintenance record
            $wasActive = !in_array(strtoupper($maintenance->status ?? ''), ['COMPLETED', 'CLEARED']);
            $maintenance->update($input);

            // 2. Resolve Overall Room Status
            $allMaintenanceRecords = \App\Models\Maintenance::where('room_id', $maintenance->room_id)->get();
            $activeIssues = $allMaintenanceRecords->filter(function ($rec) {
                $statusUpper = strtoupper($rec->status ?? '');
                return $statusUpper !== 'COMPLETED' && $statusUpper !== 'CLEARED';
            });

            // 3. Update/Cleanup RoomMaster Records
            if ($activeIssues->count() > 0) {
                // Room still has active issues. Sync this to the calendar based on priority!
                $hasBlock = $activeIssues->contains(function($rec) { return strtoupper($rec->status) === 'BLOCK'; });
                $hasRoomShift = $activeIssues->contains(function($rec) { return strtoupper($rec->status) === 'ROOM SHIFT'; });
                $hasMaintenance = $activeIssues->contains(function($rec) { return strtoupper($rec->status) === 'MAINTENANCE'; });
                
                if ($hasBlock) {
                    $displayStatus = 'BLOCK';
                    $priorityIssue = $activeIssues->first(function($rec) { return strtoupper($rec->status) === 'BLOCK'; });
                } elseif ($hasRoomShift) {
                    $displayStatus = 'ROOM SHIFT';
                    $priorityIssue = $activeIssues->first(function($rec) { return strtoupper($rec->status) === 'ROOM SHIFT'; });
                } elseif ($hasMaintenance) {
                    $displayStatus = 'MAINTENANCE';
                    $priorityIssue = $activeIssues->first(function($rec) { return strtoupper($rec->status) === 'MAINTENANCE'; });
                } else {
                    $priorityIssue = $activeIssues->sortByDesc('id')->first();
                    $displayStatus = strtoupper($priorityIssue->status ?? 'MAINTENANCE');
                }

                $statusDescription = 'Pending: ' . ($priorityIssue->remark ?? $priorityIssue->issue_type ?? 'Maintenance');

                // If the display status is 'IN PROGRESS AVAILABLE', we map it to 'IN PROGRESS NOT READY' in the calendar
                if ($displayStatus === 'IN PROGRESS AVAILABLE') {
                    $displayStatus = 'IN PROGRESS NOT READY';
                }

                $performingUser = $request->user() ? $request->user()->name : ($request->input('user_name') ?: ($maintenance->user_name ?: 'ADMIN'));

                \App\Models\RoomMaster::where('room_id', $maintenance->room_id)
                    ->where('date', '>=', $maintenance->date)
                    ->whereNull('reservation_id')
                    ->where(function ($q) {
                        $q->whereIn('status', ['MAINTENANCE', 'ROOM SHIFT', 'IN PROGRESS', 'NOTREADY', 'NOT READY', 'WAITING', 'AVAILABLE', 'Available', 'READY', 'Ready', 'BLOCK', 'BLOCKED', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'CLEARED', 'COMPLETED']);
                    })
                    ->update([
                        'status' => $displayStatus,
                        'guest_name' => $statusDescription,
                        'user_name' => $performingUser,
                        'tariff_by' => $performingUser,
                    ]);

                // If no record existed at all (edge case), create one to ensure the room is blocked
                $exists = \App\Models\RoomMaster::where('room_id', $maintenance->room_id)
                    ->where('date', $maintenance->date)
                    ->exists();

                if (!$exists) {
                    \App\Models\RoomMaster::create([
                        'room_id' => $maintenance->room_id,
                        'room_number' => $maintenance->room_number,
                        'status' => $displayStatus,
                        'date' => $maintenance->date,
                        'start_time' => '00:00:00',
                        'end_time' => '23:59:59',
                        'guest_name' => $statusDescription,
                        'user_name' => $performingUser,
                        'tariff_by' => $performingUser,
                    ]);
                }
            } else {
                $performingUser = $request->user() ? $request->user()->name : ($request->input('user_name') ?: ($maintenance->user_name ?: 'ADMIN'));

                // ALL issues are resolved. Update the block for this date and all FUTURE blocks
                // that might have been created by manual overrides or shifts to NOT READY (DO NOT DELETE)
                \App\Models\RoomMaster::where('room_id', $maintenance->room_id)
                    ->where('date', '>=', $maintenance->date)
                    ->whereIn('status', ['MAINTENANCE', 'ROOM SHIFT', 'IN PROGRESS', 'COMPLETED', 'CLEARED', 'BLOCK', 'BLOCKED', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'NOTREADY', 'NOT READY'])
                    ->whereNull('reservation_id')
                    ->update([
                        'status' => 'NOT READY',
                        'guest_name' => 'Cleared: ' . ($maintenance->remark ?? 'Maintenance Completed'),
                        'user_name' => $performingUser,
                        'tariff_by' => $performingUser,
                    ]);

                // The room had no block to update (e.g. it was removed by another booking change): still show
                // NOT READY today, unless a guest is in the room
                $today = date('Y-m-d');
                $hasManualSlot = \App\Models\RoomMaster::where('room_id', $maintenance->room_id)
                    ->whereBetween('date', [min($today, date('Y-m-d', strtotime($maintenance->date))), $today])
                    ->whereNull('reservation_id')
                    ->exists();
                $occupied = \App\Models\CheckIn::where('room_id', $maintenance->room_id)
                    ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out'])
                    ->exists();
                if ($wasActive && !$hasManualSlot && !$occupied) {
                    \App\Models\RoomMaster::create([
                        'room_id' => $maintenance->room_id,
                        'room_number' => $maintenance->room_number,
                        'status' => 'NOT READY',
                        'date' => $today,
                        'start_time' => '00:00:00',
                        'end_time' => '23:59:59',
                        'guest_name' => 'Cleared: ' . ($maintenance->remark ?? 'Maintenance Completed'),
                        'user_name' => $performingUser,
                        'tariff_by' => $performingUser,
                    ]);
                }
            }

            $shiftMessage = '';
            if (isset($reservationId) && $reservationId) {
                if (isset($newRoom) && $newRoom) {
                    $shiftMessage = ' Reservation shifted to ' . $newRoom->room_number . '.';
                } else {
                    $shiftMessage = ' No rooms available for shift; maintenance scheduled after checkout.';
                }
            }

            \DB::commit();
            return response()->json([
                'message' => 'Room and Maintenance status updated successfully.' . $shiftMessage,
                'maintenance' => $maintenance
            ]);
        } catch (\Exception $e) {
            \DB::rollBack();
            return response()->json(['error' => 'Update failed: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Maintenance $maintenance)
    {
        \DB::beginTransaction();
        try {
            $roomId = $maintenance->room_id;
            $maintenanceDate = $maintenance->date;

            // Delete the maintenance record
            $maintenance->delete();

            // Re-resolve Room Status: Check if there are other active maintenance records for this room
            $activeIssues = \App\Models\Maintenance::where('room_id', $roomId)
                ->where(function ($q) {
                    $q->whereNull('status')
                        ->orWhereNotIn('status', ['COMPLETED', 'Completed', 'completed', 'CLEARED', 'Cleared', 'cleared']);
                })
                ->get();

            if ($activeIssues->count() > 0) {
                // There are still active issues, sync to the latest one
                $latestActive = $activeIssues->sortByDesc('id')->first();
                $displayStatus = strtoupper($latestActive->status ?? 'MAINTENANCE');
                if (empty($displayStatus))
                    $displayStatus = 'MAINTENANCE';

                $statusDescription = 'Pending: ' . ($latestActive->remark ?? $latestActive->issue_type ?? 'Maintenance');

                \App\Models\RoomMaster::where('room_id', $roomId)
                    ->where('date', '>=', $maintenanceDate)
                    ->whereNull('reservation_id')
                    ->whereIn('status', ['MAINTENANCE', 'ROOM SHIFT', 'IN PROGRESS', 'NOTREADY', 'NOT READY', 'WAITING', 'AVAILABLE', 'Available', 'BLOCK', 'BLOCKED', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'CLEARED', 'COMPLETED'])
                    ->update([
                        'status' => $displayStatus,
                        'guest_name' => $statusDescription
                    ]);
            } else {
                // No active issues left for this room, delete maintenance-related blocks from RoomMaster
                \App\Models\RoomMaster::where('room_id', $roomId)
                    ->where('date', '>=', $maintenanceDate)
                    ->whereIn('status', ['MAINTENANCE', 'ROOM SHIFT', 'IN PROGRESS', 'COMPLETED', 'CLEARED', 'BLOCK', 'BLOCKED', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY'])
                    ->whereNull('reservation_id')
                    ->delete();
            }

            \DB::commit();
            return response()->json([
                'message' => 'Maintenance record deleted successfully and room status reverted.'
            ]);
        } catch (\Exception $e) {
            \DB::rollBack();
            return response()->json(['error' => 'Delete failed: ' . $e->getMessage()], 500);
        }
    }
}
