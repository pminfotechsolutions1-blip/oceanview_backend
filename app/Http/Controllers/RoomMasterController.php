<?php

namespace App\Http\Controllers;

use App\Models\RoomMaster;
use App\Models\Room;
use App\Models\Reservation;
use App\Models\RoomShift;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RoomMasterController extends Controller
{
    public function index(Request $request)
    {
        $date = $request->get('date', date('Y-m-d'));
        $rooms = \App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $response = [];

        // Pre-fetch all status icons and normalize keys to uppercase for performance
        $icons = \App\Models\RoomStatusIcon::all()->mapWithKeys(function ($item) {
            return [strtoupper($item->name) => $item];
        });

        foreach ($rooms as $room) {
            $statusRes = $this->resolveStatus($room->id, $date);
            $status = $statusRes['status'];
            $icon = $icons->get(strtoupper($status));

            $response[] = [
                'room_id' => $room->id,
                'room_number' => $room->room_number,
                'status' => $status,
                'status_icon' => $icon ? $icon->icon : null,
                'guest_name' => $statusRes['guest_name'],
                'reservation_id' => $statusRes['reservation_id'],
                'date' => $date
            ];
        }

        return response()->json($response);
    }

    public function checkRoomAvailability($roomId, $startDate, $endDate, $startTime = '12:00:00', $endTime = '11:00:00', $isCheckIn = false, $ignoreReservationId = null)
    {
        $ignoreIds = is_array($ignoreReservationId) ? $ignoreReservationId : ($ignoreReservationId ? [$ignoreReservationId] : []);
        
        // Clone dates to avoid modifying original objects
        $calcStartDate = clone $startDate;
        $calcEndDate = clone $endDate;

        $interval = new \DateInterval('P1D');
        $endForLoop = (clone $calcEndDate)->modify('+1 day');
        $dateRange = new \DatePeriod($calcStartDate, $interval, $endForLoop);

        $checkInStr = $calcStartDate->format('Y-m-d');
        $checkOutStr = $calcEndDate->format('Y-m-d');

        foreach ($dateRange as $date) {
            $dateStr = $date->format('Y-m-d');

            $searchStart = '00:00:00';
            $searchEnd = '23:59:59';

            if ($checkInStr === $checkOutStr) {
                $searchStart = $startTime;
                $searchEnd = $endTime;
            } else {
                if ($dateStr === $checkInStr)
                    $searchStart = $startTime;
                if ($dateStr === $checkOutStr)
                    $searchEnd = $endTime;
            }

            // 1. Check current resolved status for manual hard blocks
            $resolved = RoomMaster::resolveStatus($roomId, $dateStr, $searchStart);
            $currentStatus = strtoupper($resolved->status);

            if ($currentStatus === 'BLOCK' || $currentStatus === 'MAINTENANCE') {
                // Check if this is a carry-forward status from a previous date (not an explicit block for today)
                $isCarryForward = false;
                if (isset($resolved->date)) {
                    $resolvedDate = $resolved->date instanceof \DateTimeInterface 
                        ? $resolved->date->format('Y-m-d') : substr($resolved->date, 0, 10);
                    if ($resolvedDate !== $dateStr) {
                        $isCarryForward = true;
                    }
                }
                
                // If it's a carry-forward AND the room already has the incoming reservation on this date, allow it
                if ($isCarryForward && !empty($ignoreIds)) {
                    $hasOwnReservation = RoomMaster::where('room_id', $roomId)
                        ->where('date', $dateStr)
                        ->whereIn('reservation_id', $ignoreIds)
                        ->exists();
                    if ($hasOwnReservation) {
                        // The room has our own reservation — carry-forward MAINTENANCE doesn't apply
                        // (the reservation was already placed here, so it's valid)
                    } else {
                        return false;
                    }
                } else if (!$isCarryForward) {
                    // Explicit BLOCK/MAINTENANCE for this specific date — always block
                    return false;
                } else {
                    // Carry-forward but no reservation to ignore — still block
                    return false;
                }
            }

            // 2. Check for active Check-Ins in the CheckIn table (Source of truth for Occupancy)
            $activeCheckIn = \App\Models\CheckIn::where('room_id', $roomId)
                ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out'])
                ->where('check_in_date', '<=', $dateStr)
                ->where('check_out_date', '>', $dateStr)
                ->when(!empty($ignoreIds), function ($q) use ($ignoreIds) {
                    $q->whereNotIn('reservation_id', $ignoreIds);
                })
                ->exists();

            if ($activeCheckIn) {
                return false;
            }

            // 3. Check for overlapping reservation or manual status records in RoomMaster
            $overlap = RoomMaster::where('room_id', $roomId)
                ->where('date', $dateStr)
                ->where(function ($q) use ($ignoreIds) {
                    // Non-blocking statuses: room is empty but may need cleaning/housekeeping, still rentable
                    $q->whereNotIn('status', [
                        'AVAILABLE', 'Available', 'READY', 'Ready', 
                        'NOTREADY', 'NOT READY', 'IN PROGRESS', 'IN PROGRESS NOT READY', 
                        'IN PROGRESS NOTREADY', 'IN PROGRESS AVAILABLE', 'in progress available',
                        'CLEANING', 'WAITING'
                    ]);

                    if (!empty($ignoreIds)) {
                        $q->where(function ($sub) use ($ignoreIds) {
                            $sub->whereNotIn('reservation_id', $ignoreIds)
                                ->orWhereNull('reservation_id');
                        });
                    }
                })
                ->where(function ($q) use ($searchStart, $searchEnd) {
                    $q->whereRaw('(? < end_time) AND (start_time < ?)', [$searchStart, $searchEnd]);
                })
                ->exists();

            if ($overlap) {
                // Double check if the overlapping record is actually a Checked-Out guest
                // If it is Checked-Out, it's not a real overlap for a new check-in/shift
                $overlapRecords = RoomMaster::where('room_id', $roomId)
                    ->where('date', $dateStr)
                    ->where(function ($q) use ($searchStart, $searchEnd) {
                        $q->whereRaw('(? < end_time) AND (start_time < ?)', [$searchStart, $searchEnd]);
                    })
                    ->whereNotNull('reservation_id')
                    ->when(!empty($ignoreIds), function ($q) use ($ignoreIds) {
                        $q->whereNotIn('reservation_id', $ignoreIds);
                    })
                    ->get();

                if ($overlapRecords->isEmpty()) {
                    // Overlap was true but no reservation_id found. It must be a manual block like MAINTENANCE or BLOCK.
                    return false;
                }

                $realOverlap = false;
                foreach ($overlapRecords as $record) {
                    // Check if the specific room and reservation has checked out
                    $checkInRecord = \App\Models\CheckIn::where('room_id', $roomId)
                        ->where('reservation_id', $record->reservation_id)
                        ->latest()
                        ->first();

                    if ($checkInRecord) {
                        if (strtoupper($checkInRecord->status) !== 'CHECKED-OUT') {
                            $realOverlap = true;
                            break;
                        }
                    } else {
                        // Fallback to checking the parent reservation status
                        $res = \App\Models\Reservation::find($record->reservation_id);
                        if (!$res || !in_array(strtoupper($res->status), ['CHECKED-OUT', 'CANCELLED', 'NO SHOW'])) {
                            $realOverlap = true;
                            break;
                        }
                    }
                }

                if ($realOverlap) {
                    return false;
                }
            }
        }
        return true;
    }


    private function resolveStatus($roomId, $date, $ignoreReservationIds = [])
    {
        $res = RoomMaster::resolveStatus($roomId, $date, null, $ignoreReservationIds);
        return [
            'status' => $res->status,
            'guest_name' => $res->guest_name ?? '',
            'reservation_id' => $res->reservation_id
        ];
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'room_id' => 'required|exists:rooms,id',
            'room_number' => 'required|string',
            'status' => 'required|string',
            'date' => 'required', // Can be a date or 'all'
            'guest_name' => 'nullable|string',
            'reservation_id' => 'nullable|integer',
            'user_name' => 'nullable|string',
            'tariff_by' => 'nullable|string',
        ]);

        $performingUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('user_name') ?? $request->input('tariff_by') ?? 'Admin');
        $validated['user_name'] = $performingUser;
        $validated['tariff_by'] = $performingUser;

        if ($validated['date'] === 'all') {
            // Update for next 30 days
            $statusInput = strtoupper(trim($validated['status']));
            $isAvailable = in_array($statusInput, ['AVAILABLE', 'READY']);

            if ($isAvailable) {
                // Check for any active maintenance issues and resolve priority
                $priorityIssue = \App\Models\Maintenance::getPriorityIssue($validated['room_id']);

                if ($priorityIssue) {
                    $statusInput = $priorityIssue->status;
                    if ($statusInput === 'IN PROGRESS AVAILABLE') {
                        $statusInput = 'IN PROGRESS AVAILABLE';
                    } elseif (in_array($statusInput, ['MAINTENANCE', 'BLOCK', 'ROOM SHIFT'])) {
                        $isAvailable = false;
                    }
                    $validated['status'] = $statusInput;
                }
            }

            $isNotReady = in_array($statusInput, ['NOTREADY', 'NOT READY']);
            if ($isNotReady) {
                $priorityIssue = \App\Models\Maintenance::getPriorityIssue($validated['room_id']);

                if ($priorityIssue && in_array($priorityIssue->status, ['IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'IN PROGRESS', 'MAINTENANCE'])) {
                    $statusInput = 'IN PROGRESS NOT READY';
                    if (in_array($priorityIssue->status, ['MAINTENANCE', 'BLOCK', 'ROOM SHIFT'])) {
                        $statusInput = $priorityIssue->status;
                    }
                    $validated['status'] = $statusInput;
                }
            }

            $results = [];
            for ($i = 0; $i < 30; $i++) {
                $dateStr = date('Y-m-d', strtotime("+$i days"));

                // Clear existing slots for that day to set a full-day manual status
                // But keep stay records
                RoomMaster::where('room_id', $validated['room_id'])
                    ->where('date', $dateStr)
                    ->whereNull('reservation_id')
                    ->whereIn('status', ['BLOCK', 'BLOCKED', 'MAINTENANCE', 'NOTREADY', 'NOT READY', 'ROOM SHIFT', 'CLEANING', 'IN PROGRESS', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY'])
                    ->delete();

                $results[] = RoomMaster::create(array_merge($validated, [
                    'date' => $dateStr,
                    'status' => $statusInput,
                    'start_time' => '00:00:00',
                    'end_time' => '23:59:59'
                ]));
            }
            return response()->json(['message' => 'Status updated for next 30 days and previous slots cleared', 'data' => $results], 201);
        }

        // --- Single day update (NOW OUTSIDE THE IF-ALL BLOCK) ---
        $statusInput = strtoupper(trim($validated['status']));
        $isAvailable = in_array($statusInput, ['AVAILABLE', 'READY']);

        if ($isAvailable) {
            $priorityIssue = \App\Models\Maintenance::getPriorityIssue($validated['room_id']);

            if ($priorityIssue) {
                $statusInput = $priorityIssue->status;
                if ($statusInput === 'IN PROGRESS AVAILABLE') {
                    $statusInput = 'IN PROGRESS AVAILABLE';
                }
                $validated['status'] = $statusInput;
                $isAvailable = false; // Treat it as manual status record to show it on calendar
            }
        }

        $isNotReady = in_array($statusInput, ['NOTREADY', 'NOT READY']);
        if ($isNotReady) {
            $priorityIssue = \App\Models\Maintenance::getPriorityIssue($validated['room_id']);

            if ($priorityIssue && in_array($priorityIssue->status, ['IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'IN PROGRESS', 'MAINTENANCE'])) {
                $statusInput = 'IN PROGRESS NOT READY';
                if (in_array($priorityIssue->status, ['MAINTENANCE', 'BLOCK', 'ROOM SHIFT'])) {
                    $statusInput = $priorityIssue->status;
                }
                $validated['status'] = $statusInput;
            }
        }

        // --- Execute Single Day Update ---      
        $todaySlots = RoomMaster::where('room_id', $validated['room_id'])->where('date', $validated['date'])->get();

        if ($todaySlots->count() > 0) {
            if ($isAvailable) {
                // If setting to AVAILABLE, we clear manual blocks for this date AND FUTURE DATES
                // to break the carry-forward chain and ensure the room remains available.
                RoomMaster::where('room_id', $validated['room_id'])
                    ->where('date', '>=', $validated['date'])
                    ->whereNull('reservation_id')
                    ->whereIn('status', ['NOTREADY', 'NOT READY', 'MAINTENANCE', 'ROOM SHIFT', 'IN PROGRESS', 'BLOCK', 'CLEANING', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY'])
                    ->delete();

                // After clearing, check if an explicit manual record for this status already exists for the day.
                // If so, update it to AVAILABLE, else create it.
                $manualSlot = RoomMaster::where('room_id', $validated['room_id'])
                    ->where('date', $validated['date'])
                    ->whereNull('reservation_id')
                    ->first();

                if ($manualSlot) {
                    $manualSlot->update([
                        'status' => $statusInput,
                        'guest_name' => '',
                        'user_name' => $performingUser,
                        'tariff_by' => $performingUser,
                    ]);
                } else {
                    RoomMaster::create(array_merge($validated, [
                        'start_time' => '00:00:00',
                        'end_time' => '23:59:59'
                    ]));
                }
            } else {
                // Setting to a different manual status (MAINTENANCE, BLOCK, NOTREADY, etc.):
                // We clear ALL existing manual status records for this date AND FUTURE DATES
                // to allow the new status to propagate and replace any previous manual overrides.
                RoomMaster::where('room_id', $validated['room_id'])
                    ->where('date', '>=', $validated['date'])
                    ->whereNull('reservation_id')
                    ->whereIn('status', ['BLOCK', 'BLOCKED', 'MAINTENANCE', 'NOTREADY', 'NOT READY', 'ROOM SHIFT', 'CLEANING', 'IN PROGRESS', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY'])
                    ->delete();

                RoomMaster::create(array_merge($validated, [
                    'start_time' => '00:00:00',
                    'end_time' => '23:59:59'
                ]));
            }
        } else {
            // No slots existed, create full day record
            RoomMaster::create(array_merge($validated, [
                'start_time' => '00:00:00',
                'end_time' => '23:59:59'
            ]));
        }

        return response()->json(['message' => 'Status updated.']);
    }

    public function show(RoomMaster $roomMaster)
    {
        return response()->json($roomMaster);
    }

    public function update(Request $request, RoomMaster $roomMaster)
    {
        $validated = $request->validate([
            'status' => 'sometimes|string',
            'guest_name' => 'nullable|string',
            'reservation_id' => 'nullable|integer',
            'user_name' => 'nullable|string',
            'tariff_by' => 'nullable|string',
        ]);

        $performingUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('user_name') ?? $request->input('tariff_by') ?? 'Admin');
        $validated['user_name'] = $performingUser;
        $validated['tariff_by'] = $performingUser;

        $roomMaster->update($validated);

        return response()->json($roomMaster);
    }

    public function summary(Request $request)
    {
        $date = $request->get('date', date('Y-m-d'));

        $rooms = \App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $totalRooms = $rooms->count();

        $report = [
            'Occupied' => 0,
            'Available' => 0,
            'Reserved' => 0,
            'NotReady' => 0,
            'Maintenance' => 0,
            'Block' => 0,
        ];

        $availableRoomsList = [];

        foreach ($rooms as $room) {
            $statusRes = $this->resolveStatus($room->id, $date);
            $statusRaw = strtoupper($statusRes['status']);
            $resId = $statusRes['reservation_id'];

            if ($resId) {
                $checkIn = \App\Models\CheckIn::where('reservation_id', $resId)
                    ->where('room_id', $room->id)
                    ->latest()
                    ->first();
                
                $checkOutDateStr = null;
                $checkInDateStr = null;
                $ymd = fn ($d) => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : substr((string) $d, 0, 10);
                if ($checkIn) {
                    $checkOutDateStr = $ymd($checkIn->check_out_date);
                } else {
                    $parentRes = \App\Models\Reservation::find($resId);
                    if ($parentRes) {
                        $checkOutDateStr = $ymd($parentRes->check_out_date);
                        $checkInDateStr = $ymd($parentRes->check_in_date);
                    }
                }

                // a stay leaving today frees the room; a reservation still waiting that also arrives today
                // (DAY USE / hourly: check-in and check-out on the same day) still holds it
                $waitingSameDay = !$checkIn && $checkInDateStr === $date;
                if ($checkOutDateStr === $date && !$waitingSameDay) {
                    $statusRes = $this->resolveStatus($room->id, $date, [$resId]);
                    $statusRaw = strtoupper($statusRes['status']);
                }
            }

            if (strpos($statusRaw, 'CHECK IN') !== false || $statusRaw === 'IN PROGRESS') {
                $report['Occupied']++;
            } elseif ($statusRaw === 'AVAILABLE') {
                $report['Available']++;
                $availableRoomsList[] = $room->room_number;
            } elseif (in_array($statusRaw, ['RESERVED', 'RESERVED ROOM', 'CONFIRMED', 'ROOM RESERVED'])) {
                // 'RESERVED ROOM' is what the room chart stores for a waiting reservation; it used to fall
                // through to the default branch and was counted as Available
                $report['Reserved']++;
            } elseif ($statusRaw === 'NOTREADY' || $statusRaw === 'NOT READY') {
                $report['NotReady']++;
            } elseif ($statusRaw === 'MAINTENANCE') {
                $report['Maintenance']++;
            } elseif ($statusRaw === 'BLOCK') {
                $report['Block']++;
            } else {
                // Default to available if unknown or map to other
                $report['Available']++;
                $availableRoomsList[] = $room->room_number;
            }
        }

        return response()->json([
            'date' => $date,
            'total_rooms' => $totalRooms,
            'report' => $report,
            'available_rooms' => $availableRoomsList
        ]);
    }

    public function calendar(Request $request)
    {
        $startDateStr = $request->get('date', date('Y-m-d'));
        $startDateObj = new \DateTime($startDateStr);

        $rooms = \App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $hotelCalendar = [];

        // Pre-fetch all status icons
        $icons = \App\Models\RoomStatusIcon::all()->mapWithKeys(function ($item) {
            return [strtoupper($item->name) => $item];
        });

        $reservationCache = [];
        $shiftCache = [];
        $mistakeCache = [];

        foreach ($rooms as $room) {
            $endDateObj = clone $startDateObj;
            $endDateObj->modify('+6 days');
            $endDateStr = $endDateObj->format('Y-m-d');

            // Fetch all records for this room in range
            $recordsInRange = RoomMaster::where('room_id', $room->id)
                ->whereBetween('date', [$startDateStr, $endDateStr])
                ->orderBy('date', 'asc')
                ->orderBy('start_time', 'asc')
                ->get()
                ->groupBy(function ($item) {
                    return $item->date instanceof \Carbon\Carbon ? $item->date->format('Y-m-d') : $item->date;
                });

            $days = [];
            for ($i = 0; $i < 7; $i++) {
                $currentIterationDate = clone $startDateObj;
                $currentIterationDate->modify("+$i days");
                $dateStr = $currentIterationDate->format('Y-m-d');

                // Get the slots for this specific date
                $slots = $recordsInRange->get($dateStr) ?: collect();

                // Determine the "main" status for the day (e.g., current time or first slot)
                $mainStatusObj = RoomMaster::resolveStatus($room->id, $dateStr);
                $mainStatus = $mainStatusObj->status;
                $mainIcon = $icons->get(strtoupper($mainStatus));

                // Process slots to include icons and reservation details
                $processedSlots = $slots->map(function ($slot) use ($icons, &$reservationCache, &$shiftCache, &$mistakeCache) {
                    $icon = $icons->get(strtoupper($slot->status));
                    $reservation = null;
                    $checkIn = null;
                    $checkInId = null;
                    $financials = [
                        'total_gross' => 0,
                        'total_paid' => 0,
                        'balance' => 0,
                        'service_bal' => 0,
                        'is_credit' => false,
                        'btc_amt' => 0,
                        'pay_mode' => 'N/A',
                        'company_name' => 'WALKIN'
                    ];

                    if ($slot->reservation_id) {
                        if (!isset($reservationCache[$slot->reservation_id])) {
                            $res = \App\Models\Reservation::find($slot->reservation_id);
                            if ($res) {
                                $res->history = $this->getHistory($res);
                                // Add summary for easy display
                                $res->summary = $this->getSummary($res);
                                
                                // Fetch and cache room shifts for this reservation
                                if (!isset($shiftCache[$res->id])) {
                                    $shiftCache[$res->id] = self::effectiveRoomShifts($res->id);
                                }
                                
                                $reservationCache[$slot->reservation_id] = $res;
                            } else {
                                $reservationCache[$slot->reservation_id] = null;
                            }
                        }

                        $reservation = $reservationCache[$slot->reservation_id] ? clone $reservationCache[$slot->reservation_id] : null;

                        // Fetch Check-In for THIS specific room if it exists
                        $checkIn = \App\Models\CheckIn::where('reservation_id', $slot->reservation_id)
                            ->where('room_id', $slot->room_id)
                            ->latest()
                            ->first();

                        // If room shifted or it's a past date slot, the room_id in CheckIn record 
                        // might not match current $slot->room_id (e.g. they were in 104, now in 105).
                        // Fallback to the latest check-in for this reservation if it's an active stay slot.
                        if (!$checkIn && strpos(strtoupper($slot->status), 'CHECK IN') !== false) {
                            $checkIn = \App\Models\CheckIn::where('reservation_id', $slot->reservation_id)->latest()->first();
                        }

                        if ($checkIn) {
                            $checkInId = $checkIn->id;
                            $ledger = \App\Models\RoomWiseLedger::where('check_in_id', $checkInId)->first();
                            if ($ledger) {
                                $financials = [
                                    'total_gross' => (float) $ledger->bill_amt + (float) $ledger->addl_serv,
                                    'total_paid' => (float) $ledger->cash + (float) $ledger->upi + (float) $ledger->bank + (float) $ledger->addl_paid,
                                    'balance' => (float) $ledger->balance + (float) $ledger->addl_bal,
                                    'service_bal' => (float) $ledger->addl_bal,
                                    'is_credit' => (bool) $ledger->is_credit,
                                    'btc_amt' => (float) $ledger->btc,
                                    'pay_mode' => $checkIn->pay_mode ?? 'N/A',
                                    'company_name' => $ledger->company_name ?? 'WALKIN'
                                ];
                            } else {
                                $financials['total_gross'] = (float) $reservation->total_gross_amt;
                                $financials['total_paid'] = (float) $reservation->advance_amt;
                                $financials['balance'] = (float) $reservation->balance_amt;
                                $financials['is_credit'] = (bool) ($reservation->pay_mode === 'CREDIT');
                                $financials['company_name'] = $reservation->company_name;
                            }

                            // Override status to show the specific room's state
                            $displayStatus = $checkIn->status;
                            if (strtoupper($displayStatus) === 'CHECKED-OUT') {
                                $displayStatus = 'Checked-Out';
                            } elseif (strtoupper($displayStatus) === 'CHECKED-IN') {
                                $displayStatus = 'Checked-In';
                            }

                            // Guard: reservation may be null if it was deleted but CheckIn still references it
                            if ($reservation) {
                                $reservation->status = $displayStatus;
                                $reservation->payment_status = $checkIn->payment_status;
                            }
                        } else {
                            // If NO check-in record exists for this specific room yet (it's still a RESERVED slot),
                            // we must ensure it doesn't wrongly show "Checked-In" just because another room in the group did.
                            if ($reservation && ($reservation->status === 'Checked-In' || $reservation->status === 'Partially Checked-Out')) {
                                if (strpos(strtoupper($slot->status), 'RESERVED') !== false || $slot->status === 'ROOM RESERVED') {
                                    $reservation->status = 'Reserved';
                                }
                            }
                        }
                    }

                    // Convert to array to ensure the overridden attributes are included in JSON
                    $resDetails = $reservation ? $reservation->toArray() : null;
                    if ($reservation && isset($reservation->status)) {
                        $resDetails['status'] = $reservation->status;
                    }
                    if ($reservation && isset($reservation->payment_status)) {
                        $resDetails['payment_status'] = $reservation->payment_status;
                    }
                    if ($reservation && isset($reservation->history)) {
                        $resDetails['history'] = $reservation->history;
                    }
                    if ($reservation && isset($reservation->summary)) {
                        $resDetails['summary'] = $reservation->summary;
                    }
                    // Company / food plan can be edited on the check-in; the room grid reads reservation_details,
                    // so show the check-in values for this room once it is checked in
                    if ($resDetails && $checkIn) {
                        if (!empty($checkIn->company_name)) {
                            $resDetails['company_name'] = $checkIn->company_name;
                        }
                        if (!empty($checkIn->ep_cp_plan)) {
                            $resDetails['food_plan'] = $checkIn->ep_cp_plan;
                        }
                        // Stay type (DAY USE / MULTIPLE DAY / 3 HOURS) can change at check-in or on update;
                        // the bar's length / half-cell day-use look follows it
                        if (!empty($checkIn->room_type)) {
                            $resDetails['room_type'] = $checkIn->room_type;
                        }
                    }

                    $checkInDetails = $checkIn ? $checkIn->toArray() : null;
                    if ($checkInDetails && $slot->reservation_id && isset($shiftCache[$slot->reservation_id])) {
                        $checkInDetails['shift_details'] = $shiftCache[$slot->reservation_id];
                    }
                    if ($checkInDetails && $slot->reservation_id) {
                        // Mistake Shifts: text on the bar of the corrected room only (no shift strip)
                        $mistakeCache[$slot->reservation_id] ??= self::mistakeShifts($slot->reservation_id);
                        $checkInDetails['mistake_shift_details'] = $mistakeCache[$slot->reservation_id];
                    }

                    return [
                        'id' => $slot->id,
                        'status' => $slot->status,
                        'status_icon' => $icon ? $icon->icon : null,
                        'start_time' => $slot->start_time,
                        'end_time' => $slot->end_time,
                        'guest_name' => $slot->guest_name,
                        'check_in_id' => $checkInId,
                        'financials' => $financials, // New accurate financial data
                        'reservation_details' => $resDetails,
                        'check_in_details' => $checkInDetails
                    ];
                });

                $days[] = [
                    'date' => $dateStr,
                    'status' => $mainStatus,
                    'status_icon' => $mainIcon ? $mainIcon->icon : null,
                    'guest_name' => $mainStatusObj->guest_name ?? '',
                    'slots' => $processedSlots
                ];
            }

            $hotelCalendar[] = [
                'room_id' => $room->id,
                'room_number' => $room->room_number,
                'calendar' => $days
            ];
        }

        return response()->json([
            'start_date' => $startDateStr,
            'end_date' => $startDateObj->modify('+6 days')->format('Y-m-d'),
            'data' => $hotelCalendar
        ]);
    }

    public function destroy(RoomMaster $roomMaster)
    {
        $roomMaster->delete();
        return response()->json(['message' => 'Status reset to AVAILABLE (record deleted)']);
    }

    public function currentGuest(Request $request)
    {
        $date = $request->get('date', date('Y-m-d'));
        $roomId = $request->get('room_id');
        $roomNumber = $request->get('room_number');

        if (!$roomId && $roomNumber) {
            $room = \App\Models\Room::where('room_number', $roomNumber)->first();
            $roomId = $room ? $room->id : null;
        }

        if (!$roomId) {
            return response()->json(['error' => 'Room ID or Room Number is required.'], 422);
        }

        $date = clone (new \DateTime($date));
        $dateStr = $date->format('Y-m-d');

        // Look for active Check-in directly
        $checkIn = \App\Models\CheckIn::where(function ($q) use ($roomId, $roomNumber) {
            if ($roomId)
                $q->where('room_id', $roomId);
            else
                $q->where('room_number', $roomNumber);
        })
            ->where('check_in_date', '<=', $dateStr)
            ->where('check_out_date', '>=', $dateStr)
            ->latest()
            ->first();

        if ($checkIn) {
            $reservation = $checkIn->reservation_id ? \App\Models\Reservation::find($checkIn->reservation_id) : null;
        } else {
            // Check RoomMaster for future/upcoming reserved guest
            $res = RoomMaster::resolveStatus($roomId, $dateStr);
            if (!$res->reservation_id) {
                return response()->json(['error' => 'No active reservation or check-in found for this room.'], 404);
            }
            $reservation = \App\Models\Reservation::find($res->reservation_id);
            $checkIn = null;
        }

        if (!$roomNumber && $roomId) {
            $room = \App\Models\Room::find($roomId);
            $roomNumber = $room ? $room->room_number : null;
        }

        $roomGross = 0;
        $roomAdvance = 0;
        $roomBalance = 0;

        if ($checkIn) {
            $roomGross = $checkIn->total_gross;
            $roomAdvance = $checkIn->advance_amt;
            $roomBalance = $checkIn->balance_amt;
        } elseif ($reservation) {
            $summaryList = $reservation->rooms_summary;
            $found = false;
            if (is_array($summaryList)) {
                foreach ($summaryList as $roomSum) {
                    if ($roomSum['room_number'] == $roomNumber) {
                        $roomGross = $roomSum['total_gross_amt'];
                        $roomAdvance = $roomSum['advance_amt'];
                        $roomBalance = $roomSum['balance_amt'];
                        $found = true;
                        break;
                    }
                }
            }
            if (!$found || (float)$roomGross <= 0) {
                $roomGross = (float)($reservation->total_gross_amt ?? 0);
                $roomAdvance = (float)($reservation->advance_amt ?? 0);
                if ($roomGross <= 0 && $roomNumber) {
                    $rm = \App\Models\Room::where('room_number', $roomNumber)->first();
                    if ($rm && (float)($rm->tariff ?? 0) > 0) {
                        $roomGross = (float)$rm->tariff;
                    }
                }
                $roomBalance = max(0, $roomGross - $roomAdvance);
            }
        }

        if (!$reservation && !$checkIn) {
            return response()->json(['error' => 'No active reservation found.'], 404);
        }

        return response()->json([
            'reservation_id' => $reservation ? $reservation->id : null,
            'check_in_id' => $checkIn ? $checkIn->id : null,
            'guest_name' => $checkIn ? $checkIn->check_in_guest_name : $reservation->guest_name,
            'phone_no' => $checkIn ? $checkIn->guest_phone_no : $reservation->phone_no,
            'company_name' => $checkIn ? $checkIn->company_name : $reservation->company_name,
            'booking_type' => $checkIn ? $checkIn->booking_type : $reservation->booking_type,
            'room_type' => $checkIn ? $checkIn->room_type : $reservation->room_type,
            'check_in_date' => $checkIn ? $checkIn->check_in_date : ($reservation->check_in_date instanceof \DateTimeInterface ? $reservation->check_in_date->format('Y-m-d') : $reservation->check_in_date),
            'check_out_date' => $checkIn ? $checkIn->check_out_date : ($reservation->check_out_date instanceof \DateTimeInterface ? $reservation->check_out_date->format('Y-m-d') : $reservation->check_out_date),
            'no_of_nights' => $checkIn ? $checkIn->no_of_nights : $reservation->no_of_nights,
            'total_gross_amt' => $roomGross,
            'advance_amt' => $roomAdvance,
            'balance_amt' => $roomBalance,
            'additional_services' => $checkIn ? (new \App\Http\Controllers\CheckInController)->getExtraDataOnly($checkIn) : null,
            'history' => $reservation ? $this->getHistory($reservation) : [],
            'summary' => $reservation ? $this->getSummary($reservation) : null
        ]);
    }

    private function getHistory($res)
    {
        $history = [];

        // Fetch all check-ins first to help reconstruct the timeline
        $checkIns = \App\Models\CheckIn::where('reservation_id', $res->id)->orderBy('check_in_date')->orderBy('check_in_time')->get();
        $totalCheckInGross = $checkIns->sum('total_gross');
        $totalCheckInAdvance = $checkIns->sum('advance_amt');

        // 1. Creation (Reconstructed initial state)
        $initialRoomsCount = count(RoomMaster::where('reservation_id', $res->id)->pluck('room_number')->unique());
        $initialGross = (float) $res->total_gross_amt + (float) $totalCheckInGross;

        $history[] = [
            'event' => 'Reservation Created',
            'date' => $res->created_at->format('Y-m-d'),
            'time' => $res->created_at->format('H:i:s'),
            'details' => "Booking created for total " . $initialRoomsCount . " rooms. Initial Grand Total: " . number_format($initialGross, 2)
        ];

        // 2. Advances / Payments
        $advances = \App\Models\Advance::where('reservation_id', $res->id)->orderBy('date')->orderBy('time')->get();
        foreach ($advances as $adv) {
            $history[] = [
                'event' => 'Payment Received',
                'date' => $adv->date instanceof \DateTimeInterface ? $adv->date->format('Y-m-d') : substr($adv->date, 0, 10),
                'time' => $adv->time,
                'details' => "Advance Paid: " . number_format($adv->advance_amount, 2) . " via " . $adv->pay_mode . " (" . $adv->advance_type . ")"
            ];
        }

        // 3. Room Shifts
        $shifts = \App\Models\RoomShift::where('reservation_id', $res->id)->orderBy('shift_date')->orderBy('shift_time')->get();
        foreach ($shifts as $shift) {
            $isMistake = str_contains(strtoupper(($shift->department_name ?? '') . ' ' . ($shift->category ?? '') . ' ' . ($shift->remarks ?? '')), 'MISTAKE');
            $history[] = [
                'event' => $isMistake ? 'Mistake Shift (corrected)' : 'Room Shifted',
                'date' => $shift->shift_date,
                'time' => $shift->shift_time,
                'details' => $isMistake
                    ? "Wrong room {$shift->old_room_number} corrected to {$shift->new_room_number}"
                    : "Moved from Room {$shift->old_room_number} to {$shift->new_room_number}"
            ];
        }

        // 4. Check-Ins
        foreach ($checkIns as $ci) {
            $history[] = [
                'event' => 'Guest Check-In',
                'date' => $ci->check_in_date,
                'time' => $ci->check_in_time,
                'details' => "Room {$ci->room_number} checked-in ({$ci->check_in_guest_name}). Room Gross: " . number_format($ci->total_gross, 2) . ", Advance Settled: " . number_format($ci->advance_amt, 2)
            ];
        }

        // Sort history by time
        usort($history, function ($a, $b) {
            return strcmp($a['date'] . ' ' . $a['time'], $b['date'] . ' ' . $b['time']);
        });

        return $history;
    }

    private function getSummary($res)
    {
        // Calculate REAL total rooms currently associated with this reservation
        $allRooms = RoomMaster::where('reservation_id', $res->id)->pluck('room_number')->unique()->values()->toArray();

        // Calculate Overall Financials (Pending + Checked-In)
        $checkIns = \App\Models\CheckIn::where('reservation_id', $res->id)->get();
        $totalCheckInGross = $checkIns->sum('total_gross');
        $totalCheckInAdvance = $checkIns->sum('advance_amt');

        $overallGrandTotal = (float) $res->total_gross_amt + (float) $totalCheckInGross;
        $overallTotalPaid = (float) $res->advance_amt + (float) $totalCheckInAdvance;
        $overallBalance = $overallGrandTotal - $overallTotalPaid;

        return [
            'rooms_list' => implode(', ', $allRooms),
            'rooms_count' => count($allRooms),
            'persons_count' => $res->no_of_persons,

            // Financial Overview
            'overall_grand_total' => $overallGrandTotal,
            'overall_total_paid' => $overallTotalPaid,
            'overall_total_balance' => $overallBalance,

            // Split Details (for clarity)
            'pending_reservation_gross' => (float) $res->total_gross_amt,
            'already_checked_in_gross' => (float) $totalCheckInGross,

            'payment_status' => $res->payment_status,
            'booking_status' => $res->status,

            'original_check_in_time' => $res->original_check_in_time ?? $res->check_in_time,
            'original_check_out_time' => $res->original_check_out_time ?? $res->check_out_time,
        ];
    }

    /**
     * Real room shifts of a reservation for the room chart. A Mistake Shift is a correction, not a move: it
     * rewrites the destination of the shift it corrects (405 -> 201 then mistake 201 -> 405 = the guest never
     * moved, so no shift is shown). A Mistake Shift of a wrong check-in room (no earlier shift) shows nothing.
     */
    public static function effectiveRoomShifts($reservationId): array
    {
        $list = [];
        foreach (\App\Models\RoomShift::where('reservation_id', $reservationId)->orderBy('created_at', 'asc')->orderBy('id')->get() as $shift) {
            $label = strtoupper(($shift->department_name ?? '') . ' ' . ($shift->category ?? '') . ' ' . ($shift->issue_type ?? '') . ' ' . ($shift->remarks ?? ''));
            if (str_contains($label, 'MISTAKE')) {
                for ($i = count($list) - 1; $i >= 0; $i--) {
                    if ((string) $list[$i]['new_room_number'] === (string) $shift->old_room_number) {
                        $list[$i]['new_room_number'] = $shift->new_room_number;
                        if ((string) $list[$i]['old_room_number'] === (string) $list[$i]['new_room_number']) {
                            array_splice($list, $i, 1); // corrected back to where the guest started
                        }
                        break;
                    }
                }
                continue;
            }
            $list[] = [
                'old_room_number' => $shift->old_room_number,
                'new_room_number' => $shift->new_room_number,
                'shift_date' => $shift->shift_date,
                'shift_time' => $shift->shift_time,
                'remarks' => $shift->remarks,
            ];
        }
        foreach ($list as &$entry) {
            $entry['message'] = "Shifted from {$entry['old_room_number']} to {$entry['new_room_number']}";
        }
        unset($entry);
        return array_values($list);
    }

    /**
     * Mistake Shifts of a reservation (wrong room corrected), for the text on the room chart bar.
     */
    public static function mistakeShifts($reservationId): array
    {
        return \App\Models\RoomShift::where('reservation_id', $reservationId)->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn ($s) => str_contains(strtoupper(($s->department_name ?? '') . ' ' . ($s->category ?? '') . ' ' . ($s->issue_type ?? '') . ' ' . ($s->remarks ?? '')), 'MISTAKE'))
            ->map(fn ($s) => [
                'old_room_number' => (string) $s->old_room_number,
                'new_room_number' => (string) $s->new_room_number,
                'message' => "Mistake Shift {$s->old_room_number} to {$s->new_room_number}",
            ])->values()->all();
    }

    /**
     * Rooms left to sell for a stay (reservation page alert): total rooms, less the rooms whose guest
     * stays on, less the reserved rooms, less maintenance / block. Guests due out on the arrival day free
     * their room. Not Ready rooms are counted apart for today, they are cleaned by a later date.
     * For several nights it is the fullest night that counts.
     * reservation_id: booking being updated, its own rooms count as free.
     */
    public function roomsLeft(Request $request)
    {
        $request->validate(['check_in_date' => 'required|date', 'check_out_date' => 'nullable|date']);

        $today = date('Y-m-d');
        $from = max($today, date('Y-m-d', strtotime($request->check_in_date)));
        $to = date('Y-m-d', strtotime($request->check_out_date ?: $request->check_in_date));

        $roomIds = \App\Models\Room::pluck('id');
        $inHouse = \App\Models\CheckIn::whereRaw("UPPER(status) = 'CHECKED-IN'")
            ->get(['room_id', 'check_in_date', 'check_out_date'])
            ->map(fn ($c) => [$c->room_id, date('Y-m-d', strtotime($c->check_in_date)), date('Y-m-d', strtotime($c->check_out_date))]);

        $ownIds = array_filter([(int) $request->reservation_id]);
        $left = $total = null;
        $night = $from;
        do {
            $staying = $inHouse->filter(function ($c) use ($night, $today) {
                [, $in, $out] = $c;
                return ($in <= $night && $out > $night)
                    || ($in === $night && $out === $night)       // day use / hours stay
                    || ($night === $today && $out < $today);     // should have left before today
            })->pluck(0);

            $reserved = RoomMaster::join('reservations as r', 'r.id', '=', 'room_masters.reservation_id')
                ->where('room_masters.date', $night)
                ->whereNotIn('r.id', $ownIds)
                ->whereIn(\DB::raw('UPPER(room_masters.status)'), ['RESERVED ROOM', 'ROOM RESERVED', 'RESERVED', 'CONFIRMED', 'RESERVATION'])
                ->whereNotIn(\DB::raw('UPPER(r.status)'), ['CHECKED-OUT', 'CANCELLED', 'DELETED', 'NO SHOW', 'NO-SHOW', 'REFUND'])
                ->where(fn ($q) => $q->whereDate('r.check_out_date', '>', $night)->orWhereColumn('r.check_in_date', 'r.check_out_date'))
                ->pluck('room_masters.room_id');

            $closed = ['BLOCK', 'BLOCKED', 'MAINTENANCE', 'ROOM SHIFT'];
            $dirty = [];
            if ($night === $today) {
                $closed[] = 'IN PROGRESS';
                $dirty = ['NOTREADY', 'NOT READY', 'IN PROGRESS NOT READY', 'CLEANING', 'WAITING'];
            }

            // Same rooms as the free ones on the dashboard
            $open = $roomIds->diff($staying)->diff($reserved)
                ->map(fn ($id) => strtoupper(RoomMaster::resolveStatus($id, $night, null, $ownIds)->status ?? ''))
                ->reject(fn ($status) => in_array($status, $closed));
            $free = $open->reject(fn ($status) => in_array($status, $dirty))->count();

            $left = $left === null ? $free : min($left, $free);
            $total = $total === null ? $open->count() : min($total, $open->count());
            $night = date('Y-m-d', strtotime($night . ' +1 day'));
        } while ($night < $to);

        return response()->json(['total_rooms' => $roomIds->count(), 'rooms_left' => $left, 'not_ready' => $total - $left]);
    }

    public function availableRooms(Request $request)
    {
        $date = $request->get('date', date('Y-m-d'));
        $rooms = \App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $availableRooms = [];

        foreach ($rooms as $room) {
            $statusRes = $this->resolveStatus($room->id, $date);
            $status = strtoupper($statusRes['status']);
            $resId = $statusRes['reservation_id'];

            if ($resId) {
                $checkIn = \App\Models\CheckIn::where('reservation_id', $resId)
                    ->where('room_id', $room->id)
                    ->latest()
                    ->first();
                
                $checkOutDateStr = null;
                $checkInDateStr = null;
                $ymd = fn ($d) => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : substr((string) $d, 0, 10);
                if ($checkIn) {
                    $checkOutDateStr = $ymd($checkIn->check_out_date);
                } else {
                    $parentRes = \App\Models\Reservation::find($resId);
                    if ($parentRes) {
                        $checkOutDateStr = $ymd($parentRes->check_out_date);
                        $checkInDateStr = $ymd($parentRes->check_in_date);
                    }
                }

                // a stay leaving today frees the room; a reservation still waiting that also arrives today
                // (DAY USE / hourly: check-in and check-out on the same day) still holds it
                $waitingSameDay = !$checkIn && $checkInDateStr === $date;
                if ($checkOutDateStr === $date && !$waitingSameDay) {
                    $statusRes = $this->resolveStatus($room->id, $date, [$resId]);
                    $status = strtoupper($statusRes['status']);
                }
            }

            if (
                $status === 'AVAILABLE' || 
                $status === 'READY' || 
                $status === 'IN PROGRESS AVAILABLE' ||
                $status === 'RESERVED' ||
                $status === 'RESERVED ROOM' ||
                $status === 'ROOM RESERVED'
            ) {
                $availableRooms[] = [
                    'id' => $room->id,
                    'room_number' => $room->room_number
                ];
            }
        }

        return response()->json($availableRooms);
    }

    public function shiftRoom(Request $request)
    {
        $validated = $request->validate([
            'reservation_id' => 'nullable|integer',
            'check_in_id' => 'nullable|integer',
            'guest_name' => 'nullable|string',
            'booking_type' => 'nullable|string',
            'room_type' => 'nullable|string',
            'check_in_date' => 'nullable|date',
            'check_out_date' => 'nullable|date',
            'old_room_id' => 'nullable|exists:rooms,id',
            'new_room_id' => 'nullable|exists:rooms,id',
            'old_room_number' => 'nullable|string',
            'new_room_number' => 'nullable|string',
            'shift_date' => 'required|date',
            'shift_time' => 'nullable|string',
            'department_name' => 'nullable|string',
            'category' => 'nullable|string',
            'issue_type' => 'nullable|string',
            'remarks' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $shiftDate = $validated['shift_date'];
            $shiftTime = $validated['shift_time'] ?? date('H:i:s');

            // 1. Resolve Old Room ID
            $oldRoomId = $validated['old_room_id'] ?? null;
            if (!$oldRoomId && !empty($validated['old_room_number'])) {
                $oldRoom = Room::where('room_number', $validated['old_room_number'])->firstOrFail();
                $oldRoomId = $oldRoom->id;
            }

            // 2. Resolve New Room ID
            $newRoomId = $validated['new_room_id'] ?? null;
            if (!$newRoomId && !empty($validated['new_room_number'])) {
                $newRoom = Room::where('room_number', $validated['new_room_number'])->firstOrFail();
                $newRoomId = $newRoom->id;
            }

            if (!$oldRoomId || !$newRoomId) {
                return response()->json(['error' => 'Valid Room ID or Room Number is required for both Source and Destination.'], 422);
            }

            // 3. Determine the reservation_id
            $reservationId = $validated['reservation_id'] ?? null;
            if (!$reservationId && !empty($validated['check_in_id'])) {
                $checkIn = \App\Models\CheckIn::find($validated['check_in_id']);
                $reservationId = $checkIn ? $checkIn->reservation_id : null;
            }

            if (!$reservationId) {
                $currentSlot = RoomMaster::where('room_id', $oldRoomId)
                    ->where('date', $shiftDate)
                    ->where('start_time', '<=', $shiftTime)
                    ->where('end_time', '>', $shiftTime)
                    ->whereNotNull('reservation_id')
                    ->first();

                if (!$currentSlot) {
                    return response()->json(['error' => 'No active guest found in the source room at the specified time.'], 404);
                }
                $reservationId = $currentSlot->reservation_id;
            }

            $reservation = Reservation::findOrFail($reservationId);

            // ALLOW SHIFT if the reservation is in any active or recently active stay status
            $currentStatus = strtoupper($reservation->status);
            $allowedStatuses = ['CHECKED-IN', 'PARTIALLY CHECKED-OUT', 'CHECKED-OUT'];
            
            if (!in_array($currentStatus, $allowedStatuses)) {
                return response()->json([
                    'error' => 'Room shift is only allowed for Checked-In guests. Current status: ' . $reservation->status
                ], 422);
            }

            $oldRoom = Room::findOrFail($oldRoomId);
            $newRoom = Room::findOrFail($newRoomId);

            // --- SWAP: reservations (not yet checked in) holding the destination room during this stay ---
            // They move into the room being vacated (or, if it does not fit them, any other free room),
            // so the shift is not blocked by guests who have not arrived yet.
            $movedInIds = []; // reservations moved INTO the old room
            $stayEnd = (\Carbon\Carbon::parse($reservation->check_out_date)->toDateString()) . ' ' . ($reservation->check_out_time ?: '11:00:00');
            $shiftStart = \Carbon\Carbon::parse($shiftDate)->toDateString() . ' ' . $shiftTime;
            $blockerIds = RoomMaster::where('room_id', $newRoomId)
                ->where('date', '>=', \Carbon\Carbon::parse($shiftDate)->toDateString())
                ->where('date', '<=', \Carbon\Carbon::parse($reservation->check_out_date)->toDateString())
                ->whereNotNull('reservation_id')
                ->where('reservation_id', '!=', $reservationId)
                ->distinct()->pluck('reservation_id');
            foreach ($blockerIds as $cId) {
                $cRes = Reservation::find($cId);
                if (!$cRes || $cRes->is_room_reserved) continue; // VIP-held rooms are never moved (checked below)
                if (in_array(strtoupper($cRes->status ?? ''), ['CHECKED-IN', 'PARTIALLY CHECKED-OUT', 'CHECKED-OUT', 'CANCELLED', 'NO SHOW'])) continue;
                if (\App\Models\CheckIn::where('reservation_id', $cId)->where('room_id', $newRoomId)->exists()) continue;

                $cIn = \Carbon\Carbon::parse($cRes->check_in_date)->toDateString();
                $cOut = \Carbon\Carbon::parse($cRes->check_out_date)->toDateString();
                $cInTime = $cRes->check_in_time ?: '12:00:00';
                $cOutTime = $cRes->check_out_time ?: '11:00:00';
                // only bookings that really overlap the rest of this stay (one arriving after check-out stays)
                if (!(($cIn . ' ' . $cInTime) < $stayEnd && ($cOut . ' ' . $cOutTime) > $shiftStart)) continue;

                $target = null;
                $candidates = collect([$oldRoom])->concat(Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values())->unique('id');
                foreach ($candidates as $cand) {
                    if ($cand->id == $newRoomId) continue;
                    if (RoomMaster::where('reservation_id', $cId)->where('room_id', $cand->id)->exists()) continue; // its own other room
                    if ($this->checkRoomAvailability($cand->id, new \DateTime($cIn), new \DateTime($cOut), $cInTime, $cOutTime, false, [$cId, $reservationId])) {
                        $target = $cand;
                        break;
                    }
                }
                if (!$target) {
                    DB::rollBack();
                    return response()->json(['error' => 'Destination room (' . $newRoom->room_number . ') has a reservation for ' . $cRes->guest_name . ' and no free room was found to move it to.'], 422);
                }

                RoomMaster::where('reservation_id', $cId)->where('room_id', $newRoomId)
                    ->update(['room_id' => $target->id, 'room_number' => $target->room_number]);
                $nums = array_map('trim', explode(',', (string) $cRes->room_number));
                $nums = array_map(fn ($n) => $n === (string) $newRoom->room_number ? $target->room_number : $n, $nums);
                $upd = ['room_number' => implode(', ', $nums)];
                if ($cRes->room_id == $newRoomId) $upd['room_id'] = $target->id;
                $cRes->update($upd);
                if ($target->id == $oldRoomId) $movedInIds[] = $cId;
            }
            // has a moved-in reservation got the old room on this day?
            $movedInOn = fn ($day) => !empty($movedInIds) && RoomMaster::where('room_id', $oldRoomId)->where('date', $day)->whereIn('reservation_id', $movedInIds)->exists();

            // --- DESTINATION ROOM AVAILABILITY CHECK ---
            // We check from the shift_date until the guest's checkout_date
            $isAvailable = $this->checkRoomAvailability(
                $newRoomId,
                new \DateTime($shiftDate),
                new \DateTime($reservation->check_out_date),
                $shiftTime,
                '11:00:00',
                true, // isCheckIn = true (Strict check for AVAILABLE/IN PROGRESS)
                $reservationId
            );

            if (!$isAvailable) {
                DB::rollBack(); // undo any reservation moved above
                return response()->json([
                    'error' => 'Destination room (' . $newRoom->room_number . ') is not READY or is already OCCUPIED.'
                ], 422);
            }

            // --- VIP RESERVED ROOM CHECK ---
            $vipOverlap = \App\Models\RoomMaster::where('room_id', $newRoomId)
                ->where('date', $shiftDate)
                ->where('status', 'ROOM RESERVED')
                ->whereNotNull('reservation_id')
                ->first();

            if ($vipOverlap && ($reservationId == null || $vipOverlap->reservation_id != $reservationId)) {
                $vipRes = \App\Models\Reservation::find($vipOverlap->reservation_id);
                DB::rollBack();
                return response()->json([
                    'error' => "STOP! Destination Room " . $newRoom->room_number . " is STRICTLY RESERVED for VIP Guest: " . ($vipRes ? $vipRes->guest_name : 'Unknown') . ". You cannot shift to it."
                ], 422);
            }
            // -------------------------------------------

            $performingUser = $request->get('user_name') ?? $request->get('tariff_by') ?? $request->user()?->name ?? $request->header('X-User-Name') ?? $reservation?->tariff_by;

            RoomShift::create(array_merge($validated, [
                'reservation_id' => $reservationId,
                'guest_name' => $validated['guest_name'] ?? $reservation->guest_name,
                'booking_type' => $validated['booking_type'] ?? $reservation->booking_type,
                'room_type' => $validated['room_type'] ?? $reservation->room_type,
                'check_in_date' => $validated['check_in_date'] ?? $reservation->check_in_date,
                'check_out_date' => $validated['check_out_date'] ?? $reservation->check_out_date,
                'old_room_id' => $oldRoomId,
                'new_room_id' => $newRoomId,
                'shift_time' => $shiftTime,
                'old_room_number' => $oldRoom->room_number,
                'new_room_number' => $newRoom->room_number,
                'company_name' => $validated['company_name'] ?? $reservation->company_name,
                'user_name' => $performingUser,
                'tariff_by' => $performingUser,
            ]));

            // 4.5. Resolve current status for record keeping
            $currentStatus = \App\Models\RoomMaster::resolveStatus($oldRoomId, $shiftDate, $shiftTime)->status;

            // 5. Create AUTOMATIC Maintenance Record
            \App\Models\Maintenance::create([
                'room_id' => $oldRoomId,
                'room_number' => $oldRoom->room_number,
                'shift_to' => $newRoom->room_number,
                'current_condition' => $currentStatus,
                'status' => 'ROOM SHIFT',
                'issue_time' => date('Y-m-d H:i:s'),
                'date' => $shiftDate,
                'user_name' => \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->user_name ?? 'ADMIN'),
                'department_name' => $validated['department_name'] ?? 'ROOM SHIFT',
                'category' => $validated['category'] ?? 'ROOM SHIFT',
                'issue_type' => $validated['issue_type'] ?? 'ROOM SHIFT',
                'remark' => $validated['remarks'] ?? 'Room shifted to ' . $newRoom->room_number,
            ]);

            // 2. Handle the "Old Room" in RoomMaster
            // Find existing slot(s) for this reservation in the old room
            $oldSlots = RoomMaster::where('room_id', $oldRoom->id)
                ->where('reservation_id', $reservation->id)
                ->where('date', '>=', $shiftDate)
                ->get();

            // `date` is cast to a Carbon date: comparing it to the "Y-m-d" string with == never matched, so the
            // shift-day slot was handled as a later day (old room blocked from 00:00, new room given 00:00-23:59).
            $shiftDay = \Carbon\Carbon::parse($shiftDate)->toDateString();
            $slotDay = fn ($s) => \Carbon\Carbon::parse($s->getRawOriginal('date') ?: $s->date)->toDateString();
            // the slots' own times before the old room is changed (the new room copies them)
            $origTimes = [];
            foreach ($oldSlots as $s) {
                $origTimes[$s->id] = ['start' => $s->start_time, 'end' => $s->end_time, 'status' => $s->status];
            }

            foreach ($oldSlots as $oldSlot) {
                if ($movedInOn($slotDay($oldSlot))) {
                    // a reservation moved in from the new room has the old room this day: no ROOM SHIFT block
                    if ($slotDay($oldSlot) === $shiftDay && $oldSlot->start_time < $shiftTime) {
                        $oldSlot->update(['end_time' => $shiftTime]);
                    } else {
                        $oldSlot->delete();
                    }
                } elseif ($slotDay($oldSlot) === $shiftDay) {
                    $originalEndTime = $oldSlot->end_time;
                    if ($oldSlot->start_time >= $shiftTime) {
                        $oldSlot->update([
                            'status' => 'ROOM SHIFT',
                            'guest_name' => $reservation->guest_name . ' Shifted to ' . $newRoom->room_number,
                            'reservation_id' => null,
                            'end_time' => '23:59:59' // Ensure it blocks til end of day
                        ]);
                    } else {
                        $oldSlot->update(['end_time' => $shiftTime]);
                        RoomMaster::create([
                            'room_id' => $oldRoom->id,
                            'room_number' => $oldRoom->room_number,
                            'status' => 'ROOM SHIFT',
                            'date' => $shiftDate,
                            'start_time' => $shiftTime,
                            'end_time' => '23:59:59', // Block til end of day
                            'guest_name' => $reservation->guest_name . ' Shifted to ' . $newRoom->room_number,
                            'reservation_id' => null
                        ]);
                    }
                } else {
                    // Future days of this reservation: Convert to ROOM SHIFT
                    $oldSlot->update([
                        'status' => 'ROOM SHIFT',
                        'guest_name' => $reservation->guest_name . ' Shifted to ' . $newRoom->room_number,
                        'reservation_id' => null,
                        'start_time' => '00:00:00',
                        'end_time' => '23:59:59'
                    ]);
                }
            }

            // CRITICAL: Block future dates for the Old Room that were NOT part of this reservation
            // This ensures it doesn't show as AVAILABLE if another reservation was cancelled
            RoomMaster::where('room_id', $oldRoom->id)
                ->where('date', '>', $shiftDate)
                ->whereNull('reservation_id')
                ->where(function ($q) {
                    $q->where('status', 'AVAILABLE')->orWhere('status', 'Available');
                })
                ->delete();


            // 3. Handle the "New Room" in RoomMaster
            // Mirror slots to new room with correct status
            foreach ($oldSlots as $slot) {
                $orig = $origTimes[$slot->id] ?? ['start' => $slot->start_time, 'end' => $slot->end_time, 'status' => $slot->status];
                $isShiftDay = $slotDay($slot) === $shiftDay;
                // the stay had already ended in the old room before the shift time: nothing to copy for that day
                if ($isShiftDay && $orig['end'] <= $shiftTime) {
                    continue;
                }
                // Determine what status to apply to the NEW room (RESERVED or CHECK-IN)
                $statusToApply = $orig['status'];
                if ($reservation->status === 'Checked-In') {
                    $statusToApply = (strpos(strtoupper($reservation->room_type), 'NON AC') !== false) ? 'CHECK IN NON AC' : 'CHECK IN AC';
                }

                RoomMaster::create([
                    'room_id' => $newRoomId,
                    'room_number' => $newRoom->room_number,
                    'status' => $statusToApply,
                    'date' => $slotDay($slot),
                    // shift day: from the shift time to the stay's own end (e.g. 11:00 check-out), not 23:59
                    'start_time' => $isShiftDay ? max($shiftTime, $orig['start']) : $orig['start'],
                    'end_time' => $orig['end'],
                    'guest_name' => $reservation->guest_name . ' Shifted from ' . $oldRoom->room_number . ' to ' . $newRoom->room_number,
                    'reservation_id' => $reservationId,
                ]);
            }

            // 4. Update the Reservation record
            // If it was a multi-room booking, we only replace the old room number with the new one
            $roomsArr = array_filter(array_map('trim', explode(',', $reservation->room_number)));
            foreach ($roomsArr as &$r) {
                if ($r == $oldRoom->room_number) {
                    $r = $newRoom->room_number;
                }
            }
            $reservation->update([
                'room_id' => $newRoomId,
                'room_number' => implode(', ', $roomsArr)
            ]);

            // 5. Update related records (Advance, DayAmountTransaction, GuestAdditionalService)
            $oldRoomNumber = $oldRoom->room_number;
            $newRoomNumber = $newRoom->room_number;

            \App\Models\Advance::where('reservation_id', $reservationId)
                ->where(function ($q) use ($oldRoomNumber) {
                    $q->where('room_number', $oldRoomNumber)
                        ->orWhereNull('room_number')
                        ->orWhere('room_number', '');
                })
                ->update(['room_number' => $newRoomNumber]);

            \App\Models\DayAmountTransaction::where('reservation_id', $reservationId)
                ->where(function ($q) use ($oldRoomNumber) {
                    $q->where('room_number', $oldRoomNumber)
                        ->orWhereNull('room_number')
                        ->orWhere('room_number', '');
                })
                ->update(['room_number' => $newRoomNumber]);

            \App\Models\GuestAdditionalService::where('reservation_id', $reservationId)
                ->where('room_number', $oldRoomNumber)
                ->update(['room_number' => $newRoomNumber]);

            // Update CheckIn record if it exists
            $checkIn = \App\Models\CheckIn::where('reservation_id', $reservationId)
                ->where('room_number', $oldRoomNumber)
                ->first();
            if ($checkIn) {
                $checkIn->update([
                    'room_id' => $newRoomId,
                    'room_number' => $newRoomNumber
                ]);
                \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);
            }

            // Sync GuestImage record if exists FOR OLD ROOM ONLY
            if (!empty($oldRoomNumber)) {
                \App\Models\GuestImage::where('room_number', $oldRoomNumber)
                    ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT'])
                    ->update([
                        'room_number' => $newRoomNumber,
                        'status' => ($checkIn || ($reservation && $reservation->status === 'Checked-In')) ? 'Checked-In' : 'waiting',
                        'guest_name' => $checkIn ? ($checkIn->check_in_guest_name ?? $checkIn->booking_guest_name) : ($reservation ? $reservation->guest_name : null),
                        'company_name' => $checkIn ? $checkIn->company_name : ($reservation ? $reservation->company_name : null),
                        'booking_id' => $checkIn ? $checkIn->booking_id : ($reservation ? $reservation->booking_id : null),
                    ]);
            }

            DB::commit();
            return response()->json(['message' => 'Room shifted successfully from ' . $oldRoom->room_number . ' to ' . $newRoom->room_number]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function completeMaintenance(Request $request)
    {
        $validated = $request->validate([
            'room_id' => 'required|exists:rooms,id',
            'room_number' => 'required|string',
            'date' => 'required|date',
            'status' => 'required|string', // e.g. COMPLETED, IN PROGRESS
            'amount' => 'nullable|numeric',
            'payment_mode' => 'nullable|string',
            'payment_remarks' => 'nullable|string',
            'issue_remarks' => 'nullable|string',
            'department' => 'nullable|string',
            'category' => 'nullable|string',
        ]);

        \DB::beginTransaction();
        try {
            $status = strtoupper($validated['status']);

            // 1. Update/Delete from RoomMaster (Calendar Table)
            if ($status === 'COMPLETED' || $status === 'CLEARED') {
                // If COMPLETED or CLEARED, update the manual status entry to make it NOT READY (DO NOT DELETE)
                \App\Models\RoomMaster::where('room_id', $validated['room_id'])
                    ->where('date', $validated['date'])
                    ->whereIn('status', ['MAINTENANCE', 'ROOM SHIFT', 'IN PROGRESS', 'NOTREADY', 'NOT READY', 'BLOCK', 'BLOCKED', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'CLEARED', 'COMPLETED'])
                    ->update([
                        'status' => 'NOT READY',
                        'guest_name' => 'Cleared: ' . ($validated['issue_remarks'] ?? 'Maintenance Completed')
                    ]);
            } else if ($status === 'IN PROGRESS AVAILABLE') {
                // If IN PROGRESS AVAILABLE, update the manual status entry to make it IN PROGRESS NOT READY for current AND upcoming dates
                \App\Models\RoomMaster::where('room_id', $validated['room_id'])
                    ->where('date', '>=', $validated['date'])
                    ->whereNull('reservation_id')
                    ->whereIn('status', ['MAINTENANCE', 'ROOM SHIFT', 'IN PROGRESS', 'NOTREADY', 'NOT READY', 'BLOCK', 'BLOCKED', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'CLEARED', 'COMPLETED'])
                    ->update([
                        'status' => 'IN PROGRESS NOT READY',
                        'guest_name' => 'In Progress Available: ' . ($validated['issue_remarks'] ?? 'Maintenance Update')
                    ]);
            } else {
                // If IN PROGRESS or similar, update the entry in RoomMaster for current AND upcoming dates
                \App\Models\RoomMaster::where('room_id', $validated['room_id'])
                    ->where('date', '>=', $validated['date'])
                    ->where(function ($q) {
                        $q->whereNull('reservation_id')
                            ->whereIn('status', ['MAINTENANCE', 'ROOM SHIFT', 'IN PROGRESS', 'NOTREADY', 'NOT READY', 'WAITING', 'AVAILABLE', 'Available', 'BLOCK', 'BLOCKED', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'CLEARED', 'COMPLETED']);
                    })
                    ->update([
                        'status' => $status,
                        'guest_name' => 'Sync: ' . ($validated['issue_remarks'] ?? 'Maintenance Update')
                    ]);
            }

            // 2. Update Maintenance Record Details (Logs Table)
            $maintenance = \App\Models\Maintenance::where('room_id', $validated['room_id'])
                ->where('date', $validated['date'])
                ->whereIn('status', ['ROOM SHIFT', 'MAINTENANCE', 'IN PROGRESS', 'BLOCK', 'BLOCKED', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'CLEARED', 'COMPLETED'])
                ->latest()
                ->first();

            if ($maintenance) {
                $maintenance->update([
                    'status' => $status,
                    'amount' => $validated['amount'] ?? $maintenance->amount,
                    'payment_mode' => $validated['payment_mode'] ?? $maintenance->payment_mode,
                    'payment_remarks' => $validated['payment_remarks'] ?? $maintenance->payment_remarks,
                    'remark' => $validated['issue_remarks'] ?? $maintenance->remark
                ]);
            }

            // 3. Optional: Financial Transaction (If amount is provided)
            if (isset($validated['amount']) && $validated['amount'] > 0) {
                $paymentMode = strtoupper($validated['payment_mode'] ?? 'CASH');
                $transactionData = [
                    'room_number' => $validated['room_number'],
                    'guest_name' => 'Maintenance: ' . ($validated['department'] ?? 'General'),
                    'payment_type' => $paymentMode,
                    'date' => $validated['date'],
                    'time' => date('H:i:s'),
                    'receipt_no' => 'MAINT-' . time(),
                    'user_name' => \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->user_name ?? 'ADMIN'),
                ];
                $column = strtolower($paymentMode);
                $transactionData[$column] = $validated['amount'];
                \App\Models\DayAmountTransaction::create($transactionData);
            }

            \DB::commit();
            return response()->json(['message' => 'Room and Maintenance status updated successfully to ' . $status]);

        } catch (\Exception $e) {
            \DB::rollBack();
            return response()->json(['error' => 'Failed to update: ' . $e->getMessage()], 500);
        }
    }
}
