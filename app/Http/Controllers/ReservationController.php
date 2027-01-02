<?php

namespace App\Http\Controllers;

use App\Models\Reservation;
use App\Models\RoomMaster;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReservationController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = Reservation::query();

        // By default, only show ACTIVE or UPCOMING reservations.
        // Exclude Checked-Out and Cancelled ones from the main list unless a specific search is performed.
        if (!$request->filled('status') && !$request->filled('phone_no') && !$request->filled('guest_name') && !$request->filled('date') && !$request->has('history') && !$request->has('low_price')) {
            $query->whereNotIn('status', ['Checked-Out', 'Cancelled', 'Deleted', 'DELETED', 'Checked-In', 'Checked-in']);

            // For Partially Checked-Out, only show them if they still have rooms left to check in
            $query->where(function ($q) {
                $q->where('status', '!=', 'Partially Checked-Out')
                    ->orWhereExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('room_masters')
                            ->whereColumn('room_masters.reservation_id', 'reservations.id')
                            ->whereIn('status', ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED']);
                    });
            });
        }

        // 1. Filter by Phone Number (Partial Match)
        if ($request->filled('phone_no')) {
            $query->where('phone_no', 'LIKE', '%' . $request->phone_no . '%');
        }

        // 2. Filter by Guest Name (Partial Match)
        if ($request->filled('guest_name')) {
            $query->where('guest_name', 'LIKE', '%' . $request->guest_name . '%');
        }

        // Helper function to apply the "only pending rooms" filter
        $applyPendingFilter = function ($q) {
            $q->whereNotIn('status', ['Checked-Out', 'Cancelled', 'Deleted', 'DELETED', 'Checked-In', 'Checked-in'])
                ->where(function ($subQ) {
                    $subQ->where('status', '!=', 'Partially Checked-Out')
                        ->orWhereExists(function ($sub) {
                            $sub->select(DB::raw(1))
                                ->from('room_masters')
                                ->whereColumn('room_masters.reservation_id', 'reservations.id')
                                ->whereIn('status', ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED']);
                        });
                });
        };

        // 2. Filter by "Today" (Active guests today)
        if ($request->has('today')) {
            $today = date('Y-m-d');
            $query->where('check_in_date', '<=', $today)
                ->where(function ($q) use ($today) {
                    $q->where('check_out_date', '>', $today)
                        ->orWhere('check_in_date', $today);
                });
            $applyPendingFilter($query);
        }

        // Filter by "Yesterday"
        if ($request->has('yesterday')) {
            $yesterday = date('Y-m-d', strtotime('-1 day'));
            $query->where('check_in_date', '<=', $yesterday)
                ->where(function ($q) use ($yesterday) {
                    $q->where('check_out_date', '>', $yesterday)
                        ->orWhere('check_in_date', $yesterday);
                });
            $applyPendingFilter($query);
        }

        // Filter by "Tomorrow"
        if ($request->has('tomorrow')) {
            $tomorrow = date('Y-m-d', strtotime('+1 day'));
            $query->where('check_in_date', '<=', $tomorrow)
                ->where(function ($q) use ($tomorrow) {
                    $q->where('check_out_date', '>', $tomorrow)
                        ->orWhere('check_in_date', $tomorrow);
                });
            $applyPendingFilter($query);
        }

        // 3. Filter by specific single Date (Active guests on that day)
        $isNoShowStatus = $request->filled('status')
            && in_array(strtoupper(str_replace(' ', '', (string) $request->status)), ['NOSHOW']);
        $isCheckedOutStatus = strtoupper((string) $request->status) === 'CHECKED-OUT';
        if ($request->filled('date') && $isNoShowStatus) {
            // No Show: listed on the day it was marked No Show (as in Total Summary / Day Amount), not the stay dates
            $query->whereDate('updated_at', $request->date);
        } elseif ($request->filled('date') && $isCheckedOutStatus) {
            // Checked-Out: listed on the day a room actually checked out, not the stay dates
            $query->whereExists(function ($sub) use ($request) {
                $sub->select(DB::raw(1))
                    ->from('check_ins')
                    ->whereColumn('check_ins.reservation_id', 'reservations.id')
                    ->where('check_ins.status', 'Checked-Out')
                    ->whereDate('check_ins.check_out_date', $request->date);
            });
        } elseif ($request->filled('date')) {
            $date = $request->date;
            $query->where('check_in_date', '<=', $date)
                ->where(function ($q) use ($date) {
                    $q->where('check_out_date', '>', $date)
                        ->orWhere('check_in_date', $date);
                });
            
            // Only apply the "Pending" filter if a specific status is NOT requested
            if (!$request->filled('status')) {
                $applyPendingFilter($query);
            }
        }

        // Reservations History: stays touching any day between from and to (same rule as the single date)
        if ($request->filled('from') && $request->filled('to')) {
            $from = $request->from;
            $query->where('check_in_date', '<=', $request->to)
                ->where(function ($q) use ($from) {
                    $q->where('check_out_date', '>', $from)
                        ->orWhere('check_in_date', '>=', $from);
                });
        }

        // 4. Filter by Status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // 5. Exclude specific statuses if requested
        if ($request->has('exclude_checked_in')) {
            $query->whereNotIn('status', ['Checked-In', 'Partially Checked-In']);
        }

        if ($request->has('exclude_checkout')) {
            $query->where('status', '!=', 'Checked-Out');
        }

        // 6. Filter by Exact Check-in Date
        if ($request->filled('date_filter')) {
            $query->where('check_in_date', $request->date_filter);
        }

        // 7. Filter by low_price (boolean)
        if ($request->has('low_price')) {
            $lowPriceVal = filter_var($request->input('low_price'), FILTER_VALIDATE_BOOLEAN);
            $query->where('low_price', $lowPriceVal);
        }

        // 8. Filter by low_price_approved (boolean)
        if ($request->has('low_price_approved')) {
            $approvedVal = filter_var($request->input('low_price_approved'), FILTER_VALIDATE_BOOLEAN);
            $query->where('low_price_approved', $approvedVal);
        }

        $results = $query->orderBy('id', 'desc')->get();

        Reservation::attachBookingAmounts($results);

        return response()->json($results);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $bookingIdRule = 'nullable|string';
        $master = null;

        if ($request->filled('company_name')) {
            $master = \App\Models\CompanyMaster::where('company_name', $request->company_name)
                ->where('booking_type', $request->booking_type)
                ->where('room_type', $request->room_type)
                ->where('payment_mode', $request->pay_mode)
                ->where('food_plan', $request->food_plan)
                ->where('reference', $request->reference)
                ->where('remark', $request->remark)
                ->first();
        }

        $validated = $request->validate([
            'room_id' => 'nullable|exists:rooms,id',
            'room_number' => 'nullable|string',
            'company_name' => 'nullable|string',
            'guest_name' => 'nullable|string',
            // a Deleted reservation's booking ID may be used again
            'booking_id' => ['nullable', 'string', \Illuminate\Validation\Rule::unique('reservations', 'booking_id')->where(fn ($q) => self::notDeleted($q))],
            'phone_no' => 'nullable|string',
            'booking_type' => 'nullable|string',
            'room_type' => 'nullable|string',
            'food_plan' => 'nullable|string',
            'reference' => 'nullable|string',
            'remark' => 'nullable|string',
            'check_in_date' => 'nullable|date',
            'check_out_date' => 'nullable|date',
            'no_of_nights' => 'nullable|integer',
            'check_in_time' => 'nullable|string',
            'check_out_time' => 'nullable|string',
            'no_of_rooms' => 'nullable|integer',
            'no_of_persons' => 'nullable|integer',
            'total_gross_amt' => 'nullable|numeric',
            'advance_amt' => 'nullable|numeric',
            'balance_amt' => 'nullable|numeric',
            'pay_mode' => 'nullable|string',
            'bank' => 'nullable|string',
            'bank_name' => 'nullable|string',
            'account_name' => 'nullable|string',
            'status' => 'nullable|string',
            'payment_status' => 'nullable|string',
            'is_room_reserved' => 'nullable|boolean',
            'original_check_in_date' => 'nullable|date',
            'original_check_out_date' => 'nullable|date',
            'original_check_in_time' => 'nullable|string',
            'original_check_out_time' => 'nullable|string',
            'tariff_by' => 'nullable|string',
            'user_name' => 'nullable|string',
            'reserved_username' => 'nullable|string',
            'low_price' => 'nullable|boolean',
            'low_price_approved' => 'nullable|boolean',
        ]);

        $validated['bank'] = $this->resolveBank($validated, $request, null);

        $bookingType = strtoupper($validated['booking_type'] ?? '');
        $startTime = $request->input('check_in_time') ?? $validated['check_in_time'] ?? '12:00:00';
        $endTime = $request->input('check_out_time') ?? $validated['check_out_time'];

        if (empty($endTime)) {
            if ($bookingType === '3 HOURS') {
                $endTime = date('H:i:s', strtotime($startTime . ' +3 hours'));
            } elseif ($bookingType === '6 HOURS') {
                $endTime = date('H:i:s', strtotime($startTime . ' +6 hours'));
            } elseif ($bookingType === 'DAYUSE') {
                $endTime = '21:00:00';
            } else {
                $endTime = '11:00:00';
            }
        }

        $validated['check_in_time'] = $startTime;
        $validated['check_out_time'] = $endTime;

        // hourly booking past midnight: check-out is the next day (slot 23:00 -> 23:59 + next day 00:00 -> 02:00)
        if (!empty($validated['check_in_date'])
            // (the form keeps 3 HOURS / 6 HOURS in room_type and the room type in booking_type: look at both)
            && ($nextDay = self::hourlyOutDate($bookingType . ' ' . ($validated['room_type'] ?? ''), $validated['check_in_date'], $validated['check_out_date'] ?? null, $startTime, $endTime))) {
            $sameDay = date('Y-m-d', strtotime($validated['check_in_date']));
            $validated['check_out_date'] = $nextDay;
            if (!empty($validated['original_check_out_date']) && date('Y-m-d', strtotime($validated['original_check_out_date'])) === $sameDay) {
                $validated['original_check_out_date'] = $nextDay;
            }
        }

        // --- Automatic FIFO Room Assignment ---
        $assignedRooms = [];
        if (empty($validated['room_id']) && !empty($validated['room_number'])) {
            // Handle manually provided room numbers (single or multiple)
            $roomNumbers = array_map('trim', explode(',', $validated['room_number']));
            $assignedRooms = \App\Models\Room::whereIn('room_number', $roomNumbers)->get();

            if ($assignedRooms->count() < count($roomNumbers)) {
                $foundNumbers = $assignedRooms->pluck('room_number')->toArray();
                $missing = array_diff($roomNumbers, $foundNumbers);
                return response()->json(['error' => "The following rooms were not found: " . implode(', ', $missing)], 422);
            }

            // Check availability for ALL provided rooms
            $startDate = new \DateTime($validated['check_in_date']);
            $endDate = new \DateTime($validated['check_out_date']);
            foreach ($assignedRooms as $room) {
                // If it's DAYUSE, we skip the availability check block as requested by user
                if ($bookingType !== 'DAYUSE' && !$this->checkRoomAvailability($room->id, $startDate, $endDate, $startTime, $endTime)) {
                    return response()->json(['error' => "Room $room->room_number is not available for selected dates."], 422);
                }
            }
            $validated['room_id'] = $assignedRooms[0]->id;
        } elseif (empty($validated['room_id']) && !empty($validated['check_in_date']) && !empty($validated['check_out_date'])) {
            $checkIn = $validated['check_in_date'];
            $checkOut = $validated['check_out_date'];

            try {
                $startDate = new \DateTime($checkIn);
                $endDate = new \DateTime($checkOut);
                $requestedCount = (int) ($validated['no_of_rooms'] ?? 1);
                $roomType = $validated['room_type'] ?? null;

                $roomsQuery = \App\Models\Room::query();

                // --- ROOM TYPE FILTERING ---
                if ($roomType) {
                    // Assuming room_type is a column in check_ins or similar, 
                    // but since rooms table doesn't have it, we check the most recent check-in/reservation for that room
                    // OR if you have a room_type column in rooms table (I'll check again)
                    // Given the current schema, we'll try to match by the requested type if possible.
                }

                $allRooms = $roomsQuery->get()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();

                foreach ($allRooms as $room) {
                    if ($this->checkRoomAvailability($room->id, $startDate, $endDate, $startTime, $endTime)) {
                        $assignedRooms[] = $room;
                        if (count($assignedRooms) >= $requestedCount) {
                            break;
                        }
                    }
                }

                if (count($assignedRooms) < $requestedCount) {
                    return response()->json([
                        'error' => "Not enough rooms available for the selected dates. Requested $requestedCount, found " . count($assignedRooms)
                    ], 422);
                }

                $validated['room_id'] = $assignedRooms[0]->id;
                $validated['room_number'] = implode(', ', array_map(fn($r) => $r['room_number'], $assignedRooms));
            } catch (\Exception $e) {
                // Skip FIFO if dates are invalid
            }
        } elseif (!empty($validated['room_id'])) {
            // Manual selection - treat as single room for syncing purposes
            // --- MANUAL AVAILABILITY CHECK ---
            try {
                $startDate = new \DateTime($validated['check_in_date']);
                $endDate = new \DateTime($validated['check_out_date']);

                if ($bookingType !== 'DAYUSE' && !$this->checkRoomAvailability($validated['room_id'], $startDate, $endDate, $startTime, $endTime)) {
                    return response()->json([
                        'error' => "Selected room " . ($validated['room_number'] ?? 'ID:' . $validated['room_id']) . " is not available (MAINTENANCE or OCCUPIED)"
                    ], 422);
                }
            } catch (\Exception $e) {
            }
            // ----------------------------------

            $assignedRooms[] = [
                'id' => $validated['room_id'],
                'room_number' => $validated['room_number'] ?? \App\Models\Room::find($validated['room_id'])->room_number
            ];
        }

        // Mapping logic: Map reservation status correctly based on booking type
        $mappedStatus = $validated['status'] ?? 'RESERVED ROOM';
        if (!empty($validated['status'])) {
            $statusInput = strtoupper($validated['status']);
            $bookingType = strtoupper($validated['booking_type'] ?? '');
            $isNonAC = (strpos(strtoupper($validated['room_type'] ?? ''), 'NON AC') !== false);

            if ($statusInput === 'CHECK-IN' || $statusInput === 'CHECK IN') {
                if ($bookingType === 'DAYUSE') {
                    $mappedStatus = $isNonAC ? 'DAYUSE NON AC' : 'DAYUSE AC';
                } elseif ($bookingType === '3 HOURS') {
                    $mappedStatus = $isNonAC ? '3 HOURS NON AC' : '3 HOURS AC';
                } elseif ($bookingType === '6 HOURS') {
                    $mappedStatus = $isNonAC ? '6 HOURS NON AC' : '6 HOURS AC';
                } else {
                    $mappedStatus = $isNonAC ? 'CHECK IN NON AC' : 'CHECK IN AC';
                }
            } elseif ($statusInput === 'RESERVED' || $statusInput === 'CONFIRMED' || $statusInput === 'RESERVATION') {
                $mappedStatus = 'RESERVED ROOM';
            }
        }

        // --- VIP Reserved Override ---
        if (!empty($validated['is_room_reserved']) && $validated['is_room_reserved'] == true) {
            $mappedStatus = 'ROOM RESERVED';
        }

        // --- Auto Generate Booking ID Logic ---
        if (
            $master &&
            ($master->booking_id_method === 'ID Auto Generate' || $master->booking_id_method === 'ALPHANUMERIC') &&
            empty($validated['booking_id'])
        ) {
            $prefix = $master->booking_id_code ?? 'BK-';
            // Format: WLK-240407-A1B2
            $validated['booking_id'] = $prefix . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 4));
        }

        // Force proper date formatting to prevent timezone shifts
        if (!empty($validated['check_in_date'])) {
            $validated['check_in_date'] = (new \DateTime($validated['check_in_date']))->format('Y-m-d');
        }
        if (!empty($validated['check_out_date'])) {
            $validated['check_out_date'] = (new \DateTime($validated['check_out_date']))->format('Y-m-d');
        }

        $validated['tariff_by'] = $request->input('reserved_username') ?? $request->input('user_name') ?? $request->input('tariff_by') ?? $request->user()?->name ?? $request->header('X-User-Name');

        $reservation = Reservation::create($validated);

        // --- Sync Room Availability for ALL Assigned Rooms ---
        if (!empty($assignedRooms)) {
            $checkInStr = $validated['check_in_date'];
            $checkOutStr = $validated['check_out_date'];
            $startTime = $validated['check_in_time'] ?? '12:00:00';
            $endTime = $validated['check_out_time'] ?? '11:00:00';

            foreach ($assignedRooms as $room) {
                // Recreate DatePeriod fresh for EACH room (DatePeriod is a one-shot iterator)
                $startDate = new \DateTime($checkInStr);
                $endDate = new \DateTime($checkOutStr);
                $interval = new \DateInterval('P1D');
                $endForLoop = (clone $endDate)->modify('+1 day');
                $dateRange = new \DatePeriod($startDate, $interval, $endForLoop);

                foreach ($dateRange as $date) {
                    $dateStr = $date->format('Y-m-d');
                    $todayStr = date('Y-m-d');

                    // Default: full day blocked
                    $slotStart = '00:00:00';
                    $slotEnd = '23:59:59';

                    if ($checkInStr === $checkOutStr) {
                        // Same-day booking (3 hours, dayuse, etc.)
                        $slotStart = $startTime;
                        $slotEnd = $endTime;
                    } else {
                        // Multi-day: checkin day starts at check_in_time
                        //            checkout day ends at check_out_time
                        if ($dateStr === $checkInStr)
                            $slotStart = $startTime;
                        if ($dateStr === $checkOutStr)
                            $slotEnd = $endTime;
                    }

                    // Clean up: delete any existing "Available" records for this specific room and date
                    // to prevent duplicate slots in calendar view when a reservation is added.
                    RoomMaster::where('room_id', $room['id'] ?? $room->id)
                        ->where('date', $dateStr)
                        ->where(function ($q) {
                            $q->where('status', 'Available')->orWhere('status', 'AVAILABLE');
                        })
                        ->delete();

                    RoomMaster::create([
                        'room_id' => $room['id'] ?? $room->id,
                        'room_number' => $room['room_number'] ?? $room->room_number,
                        'status' => $mappedStatus,
                        'date' => $dateStr,
                        'start_time' => $slotStart,
                        'end_time' => $slotEnd,
                        'guest_name' => $validated['guest_name'],
                        'reservation_id' => $reservation->id
                    ]);
                }
            }
        }

        // --- Auto Create Advance History and Transaction Record ---
        if (!empty($validated['advance_amt']) && $validated['advance_amt'] > 0) {
            $amt = $validated['advance_amt'];
            $payMode = $validated['pay_mode'] ?? 'Cash';
            $userName = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : 'Admin';

            \App\Models\Advance::create([
                'reservation_id' => $reservation->id,
                'advance_amount' => $amt,
                'advance_type' => 'Reservation Advance',
                'user_name' => $userName,
                'date' => date('Y-m-d'),
                'time' => date('H:i:s'),
                'pay_mode' => $payMode,
                'bank' => $validated['bank'] ?? null,
                'room_number' => $reservation->room_number,
                'guest_name' => $reservation->guest_name,
                'phone_no' => $reservation->phone_no,
                'check_in_guest_name' => $reservation->guest_name,
                'guest_phone_no' => $reservation->phone_no,
                'company_name' => $reservation->company_name,
                'booking_type' => $reservation->booking_type,
            ]);

            // Sync with DayAmountTransaction Report
            $transaction = \App\Models\DayAmountTransaction::create([
                'reservation_id' => $reservation->id,
                'booking_id' => $reservation->booking_id ?? $validated['booking_id'] ?? null,
                'phone_number' => $reservation->phone_no ?? $validated['phone_no'] ?? null,
                'room_number' => $reservation->room_number ?? $validated['room_number'] ?? 'NA',
                'company_name' => $reservation->company_name ?? $validated['company_name'] ?? 'NA',
                'guest_name' => $reservation->guest_name ?? $validated['guest_name'] ?? 'NA',
                'check_in_guest_name' => $reservation->guest_name ?? $validated['guest_name'] ?? 'NA',
                'guest_phone_no' => $reservation->phone_no ?? $validated['phone_no'] ?? 'NA',
                'booking_type' => $reservation->booking_type ?? $validated['booking_type'] ?? 'NA',
                'room_type' => $reservation->room_type ?? $validated['room_type'] ?? 'NA',
                'payment_type' => 'RESERVATION ADVANCE',
                'adv_type' => 'ADV',
                'tariff_by' => $userName,
                'receipt_date' => date('Y-m-d'),
                'user_name' => $userName,
                'bank' => $validated['bank'] ?? null,
                'date' => date('Y-m-d'),
                'time' => date('H:i:s'),
                'old_amount' => $amt,
                'old_pay_mode' => strtoupper($payMode),
                'cash' => (strtoupper($payMode) === 'CASH') ? $amt : null,
                'upi' => (strtoupper($payMode) === 'UPI') ? $amt : null,
                'card' => (strtoupper($payMode) === 'CARD') ? $amt : null,
                'credit' => (strtoupper($payMode) === 'CREDIT') ? $amt : null,
                'cheque' => (strtoupper($payMode) === 'CHEQUE') ? $amt : null,
            ]);

            // Set formatted receipt number: e.g., Rcp-0056-UPI 500/-
            $transaction->receipt_no = 'Rcp-' . str_pad($transaction->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($payMode) . ' ' . $amt . '/-';
            $transaction->save();
        }

        return response()->json($reservation, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Reservation $reservation)
    {
        $reservation->history = $this->getHistory($reservation);
        $reservation->summary = $this->getSummary($reservation);
        Reservation::attachBookingAmounts(collect([$reservation]));
        return response()->json($reservation);
    }

    private function getHistory($res)
    {
        $history = [];

        // Fetch all check-ins first to help reconstruct the timeline
        $checkIns = \App\Models\CheckIn::where('reservation_id', $res->id)->orderBy('check_in_date')->orderBy('check_in_time')->get();
        $totalCheckInGross = $checkIns->sum('total_gross');
        $totalCheckInAdvance = $checkIns->sum('advance_amt');

        // 1. Creation (Reconstructed initial state)
        // Note: For ReservationController, we might not have RoomMaster access easily if it's a different namespace, 
        // but here it is in the same app.
        $initialRoomsCount = count(\App\Models\RoomMaster::where('reservation_id', $res->id)->pluck('room_number')->unique());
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
            $history[] = [
                'event' => 'Room Shifted',
                'date' => $shift->shift_date,
                'time' => $shift->shift_time,
                'details' => "Moved from Room {$shift->old_room_number} to {$shift->new_room_number}"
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
        $allRooms = \App\Models\RoomMaster::where('reservation_id', $res->id)->pluck('room_number')->unique()->values()->toArray();

        // Calculate Overall Financials (Pending + Checked-In)
        $checkIns = \App\Models\CheckIn::where('reservation_id', $res->id)->get();
        $totalCheckInGross = $checkIns->sum('total_gross');
        $totalCheckInAdvance = $checkIns->sum('advance_amt');

        $overallGrandTotal = (float) $res->total_gross_amt + (float) $totalCheckInGross;
        $overallTotalPaid = (float) $res->advance_amt + (float) $totalCheckInAdvance;
        $overallBalance = $overallGrandTotal - $overallTotalPaid;

        $checkedInRooms = $checkIns->filter(function($ci) {
            return in_array(strtoupper($ci->status), ['CHECKED-IN', 'PARTIALLY CHECKED-OUT']);
        })->pluck('room_number')->unique()->values()->toArray();

        $checkedOutRooms = $checkIns->filter(function($ci) {
            return strtoupper($ci->status) === 'CHECKED-OUT';
        })->pluck('room_number')->unique()->values()->toArray();

        $reservedRooms = array_values(array_diff($allRooms, $checkedInRooms, $checkedOutRooms));

        return [
            'rooms_list' => implode(', ', $allRooms),
            'rooms_count' => count($allRooms),
            'reserved_rooms_list' => implode(', ', $reservedRooms),
            'reserved_rooms_count' => count($reservedRooms),
            'checked_in_rooms_list' => implode(', ', $checkedInRooms),
            'checked_in_rooms_count' => count($checkedInRooms),
            'checked_out_rooms_list' => implode(', ', $checkedOutRooms),
            'checked_out_rooms_count' => count($checkedOutRooms),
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
     * Update the specified resource in storage.
     */
    public function update(Request $request, Reservation $reservation)
    {
        // Define all allowed fields with their validation rules
        $rules = [
            'room_id' => 'nullable|exists:rooms,id',
            'room_number' => 'nullable|string',
            'company_name' => 'nullable|string',
            'guest_name' => 'nullable|string',
            // a Deleted reservation's booking ID may be used again
            'booking_id' => ['nullable', 'string', \Illuminate\Validation\Rule::unique('reservations', 'booking_id')->ignore($reservation->id)->where(fn ($q) => self::notDeleted($q))],
            'phone_no' => 'nullable|string',
            'booking_type' => 'nullable|string',
            'room_type' => 'nullable|string',
            'food_plan' => 'nullable|string',
            'reference' => 'nullable|string',
            'remark' => 'nullable|string',
            'check_in_date' => 'nullable|date',
            'check_out_date' => 'nullable|date',
            'no_of_nights' => 'nullable|integer',
            'check_in_time' => 'nullable|string',
            'check_out_time' => 'nullable|string',
            'no_of_rooms' => 'nullable|integer',
            'no_of_persons' => 'nullable|integer',
            'total_gross_amt' => 'nullable|numeric',
            'advance_amt' => 'nullable|numeric',
            'balance_amt' => 'nullable|numeric',
            'pay_mode' => 'nullable|string',
            'bank' => 'nullable|string',
            'bank_name' => 'nullable|string',
            'account_name' => 'nullable|string',
            'payment_status' => 'nullable|string',
            'status' => 'nullable|string',
            'is_room_reserved' => 'nullable|boolean',
            'original_check_in_date' => 'nullable|date',
            'original_check_out_date' => 'nullable|date',
            'original_check_in_time' => 'nullable|string',
            'original_check_out_time' => 'nullable|string',
            'tariff_by' => 'nullable|string',
            'user_name' => 'nullable|string',
            'reserved_username' => 'nullable|string',
            'low_price' => 'nullable|boolean',
            'low_price_approved' => 'nullable|boolean',
        ];

        // Validate only the fields that are present in the request (partial update)
        $validated = $request->validate($rules);
        
        if ($request->has('reserved_username') || $request->has('user_name') || $request->has('tariff_by')) {
            $validated['tariff_by'] = $request->input('reserved_username') ?? $request->input('user_name') ?? $request->input('tariff_by');
        }

        $validated['bank'] = $this->resolveBank($validated, $request, $reservation->bank);

        // Filter: only keep fields that were actually sent in the request
        $onlyProvided = array_filter(
            $validated,
            fn($key) => $request->has($key) || $key === 'tariff_by',
            ARRAY_FILTER_USE_KEY
        );

        if (empty($onlyProvided)) {
            return response()->json(['message' => 'No fields provided to update.'], 422);
        }

        try {
            \Illuminate\Support\Facades\DB::beginTransaction();

            // --- USE NEW DATES IF PROVIDED ---
            $checkInStr = isset($onlyProvided['check_in_date']) ? $onlyProvided['check_in_date'] : $reservation->check_in_date->format('Y-m-d');
            $checkOutStr = isset($onlyProvided['check_out_date']) ? $onlyProvided['check_out_date'] : $reservation->check_out_date->format('Y-m-d');
            $startTime = $onlyProvided['check_in_time'] ?? $reservation->check_in_time ?? '12:00:00';
            $endTime = $onlyProvided['check_out_time'] ?? $reservation->check_out_time ?? '11:00:00';

            $roomNumberStr = $onlyProvided['room_number'] ?? $reservation->room_number ?? '';
            $requestedCount = (int) ($onlyProvided['no_of_rooms'] ?? $reservation->no_of_rooms ?? 1);
            $manuallySelectedNumbers = array_filter(array_map('trim', explode(',', $roomNumberStr)));
            $assignedRooms = \App\Models\Room::whereIn('room_number', $manuallySelectedNumbers)->get()->toArray();

            $bookingType = strtoupper($onlyProvided['booking_type'] ?? $reservation->booking_type ?? '');

            // hourly booking past midnight: check-out is the next day (same rule as store)
            $hourlyType = $bookingType . ' ' . strtoupper($onlyProvided['room_type'] ?? $reservation->room_type ?? ''); // 3 / 6 HOURS is in room_type
            if ($nextDay = self::hourlyOutDate($hourlyType, $checkInStr, $checkOutStr, $startTime, $endTime)) {
                $sameDay = date('Y-m-d', strtotime($checkInStr));
                $checkOutStr = $nextDay;
                $onlyProvided['check_out_date'] = $nextDay;
                if (!empty($onlyProvided['original_check_out_date']) && date('Y-m-d', strtotime($onlyProvided['original_check_out_date'])) === $sameDay) {
                    $onlyProvided['original_check_out_date'] = $nextDay;
                }
            }

            // Multi-room booking with rooms already checked in (or out): those rooms belong to their check-ins,
            // not to this reservation any more. Their grid slots still carry this reservation_id, so they must
            // be left alone; the update only touches the rooms still waiting for check-in.
            $checkedInRoomIds = \App\Models\CheckIn::where('reservation_id', $reservation->id)
                ->pluck('room_id')->filter()->unique()->values()->toArray();
            if (!empty($checkedInRoomIds)) {
                // Rooms the reservation already lists (e.g. Invoice Modification re-saving a single-room booking
                // with its own checked-in room) are simply left to their check-in: not re-slotted, no error.
                // Only ADDING a room that is checked in under this booking is refused.
                $currentRoomNumbers = array_filter(array_map('trim', explode(',', (string) $reservation->room_number)));
                $takenByCheckIn = array_filter($assignedRooms, fn($r) => in_array($r['id'], $checkedInRoomIds));
                $newlyAdded = array_filter($takenByCheckIn, fn($r) => !in_array((string) $r['room_number'], $currentRoomNumbers, true));
                if (!empty($newlyAdded)) {
                    throw new \Exception('Room ' . implode(', ', array_column($newlyAdded, 'room_number'))
                        . ' is already checked in under this booking. Choose another room.');
                }
                if (!empty($takenByCheckIn)) {
                    $assignedRooms = array_values(array_filter($assignedRooms, fn($r) => !in_array($r['id'], $checkedInRoomIds)));
                    // those rooms are not to be re-assigned (or auto-filled) by this update
                    $requestedCount = max(count($assignedRooms), $requestedCount - count($takenByCheckIn));
                }
            }

            // Grab the rooms being vacated by this reservation BEFORE deleting
            $vacatedRoomIds = RoomMaster::where('reservation_id', $reservation->id)
                ->whereNotIn('room_id', $checkedInRoomIds)
                ->pluck('room_id')
                ->unique()
                ->toArray();

            // IMPORTANT: Delete old RoomMaster records FIRST!
            // This frees up the rooms that the current reservation was holding, making them available for auto-move.
            // (Checked-in rooms' slots are kept.)
            RoomMaster::where('reservation_id', $reservation->id)->whereNotIn('room_id', $checkedInRoomIds)->delete();

            // --- AUTO-MOVE CONFLICTING RESERVATIONS ---
            $calcStartDate = new \DateTime($checkInStr);
            $calcEndDate = new \DateTime($checkOutStr);
            $interval = new \DateInterval('P1D');
            $endForLoop = (clone $calcEndDate)->modify('+1 day');
            $dateRange = new \DatePeriod($calcStartDate, $interval, $endForLoop);
            
            $conflictingReservationIds = [];
            
            foreach ($dateRange as $date) {
                $dateStr = $date->format('Y-m-d');
                $searchStart = '00:00:00';
                $searchEnd = '23:59:59';
                
                if ($checkInStr === $checkOutStr) {
                    $searchStart = $startTime;
                    $searchEnd = $endTime;
                } else {
                    if ($dateStr === $checkInStr) $searchStart = $startTime;
                    if ($dateStr === $checkOutStr) $searchEnd = $endTime;
                }
                
                foreach ($assignedRooms as $reqRoom) {
                    $overlaps = \App\Models\RoomMaster::where('room_id', $reqRoom['id'])
                        ->where('date', $dateStr)
                        ->whereNotNull('reservation_id')
                        ->whereRaw('(? < end_time) AND (start_time < ?)', [$searchStart, $searchEnd])
                        ->pluck('reservation_id')->unique()->toArray();
                    foreach ($overlaps as $overlapResId) {
                        // A slot that belongs to a check-in of THIS room: a checked-out stay is only history
                        // (same rule as checkRoomAvailability); a guest still in the room cannot be moved.
                        $roomCheckIn = \App\Models\CheckIn::where('reservation_id', $overlapResId)
                            ->where('room_id', $reqRoom['id'])
                            ->latest('id')
                            ->first();
                        if ($roomCheckIn) {
                            if (in_array(strtoupper((string) $roomCheckIn->status), ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED'])) {
                                continue;
                            }
                            throw new \Exception("Room {$reqRoom['room_number']} is occupied by checked-in guest '"
                                . ($roomCheckIn->check_in_guest_name ?: $roomCheckIn->booking_guest_name)
                                . "' on {$dateStr}. Choose another room or dates.");
                        }
                        $conflictingReservationIds[] = $overlapResId;
                    }
                }
            }
            
            $conflictingReservationIds = array_unique($conflictingReservationIds);
            $bumpedMessages = [];
            
            foreach ($conflictingReservationIds as $cId) {
                $conflictRes = \App\Models\Reservation::find($cId);
                if (!$conflictRes) continue;

                if ($conflictRes->is_room_reserved) continue;
                if (in_array(strtoupper($conflictRes->status), ['CHECKED-OUT', 'CANCELLED', 'NO SHOW'])) continue;

                // Only slots without a check-in on the requested room reach here (checked-in rooms threw above,
                // checked-out history was skipped), so just the pending reserved room is moved below. Other rooms
                // of a multi-room booking being checked in does not block moving this pending room.

                $conflictCheckIn = $conflictRes->check_in_date instanceof \DateTimeInterface
                    ? $conflictRes->check_in_date->format('Y-m-d') : $conflictRes->check_in_date;
                $conflictCheckOut = $conflictRes->check_out_date instanceof \DateTimeInterface
                    ? $conflictRes->check_out_date->format('Y-m-d') : $conflictRes->check_out_date;
                $conflictStartTime = $conflictRes->check_in_time ?? '12:00:00';
                $conflictEndTime = $conflictRes->check_out_time ?? '11:00:00';

                // Find ALL rooms this conflicting reservation currently holds that are overlapping with the requested rooms
                // Since this reservation might have multiple rooms, we need to know WHICH of its rooms was taken.
                $conflictResRoomIds = \App\Models\RoomMaster::where('reservation_id', $conflictRes->id)->pluck('room_id')->toArray();
                
                // Which of the requested rooms does this reservation currently occupy?
                $takenRoomIds = array_intersect($conflictResRoomIds, array_column($assignedRooms, 'id'));
                // Never move a room that has its own check-in under that booking (stay / history slots)
                $conflictCheckInRoomIds = \App\Models\CheckIn::where('reservation_id', $conflictRes->id)->pluck('room_id')->toArray();
                $takenRoomIds = array_diff(array_unique($takenRoomIds), $conflictCheckInRoomIds);
                
                foreach ($takenRoomIds as $takenRoomId) {
                    // PREPEND VACATED ROOMS TO PRIORITIZE EXACT SWAPS!
                    $allRoomsForMove = \App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
                    if (!empty($vacatedRoomIds)) {
                        $vacatedRoomsCollection = \App\Models\Room::whereIn('id', $vacatedRoomIds)->get();
                        $allRoomsForMove = $vacatedRoomsCollection->concat($allRoomsForMove)->unique('id')->values();
                    }
                    
                    $newRoom = null;

                    foreach ($allRoomsForMove as $candidateRoom) {
                        // Skip rooms we are trying to assign
                        if (in_array($candidateRoom->id, array_column($assignedRooms, 'id'))) continue;
                        
                        // Skip rooms already assigned to this conflicting reservation (for multi-room reservations)
                        if (in_array($candidateRoom->id, $conflictResRoomIds)) continue;

                        $isRoomFree = (new RoomMasterController)->checkRoomAvailability(
                            $candidateRoom->id,
                            new \DateTime($conflictCheckIn),
                            new \DateTime($conflictCheckOut),
                            $conflictStartTime,
                            $conflictEndTime,
                            false,
                            array_filter([$conflictRes->id, $reservation->id])
                        );

                        if ($isRoomFree) {
                            $newRoom = $candidateRoom;
                            break;
                        }
                    }

                    if (!$newRoom) {
                        throw new \Exception("Cannot auto-move existing reservation (ID: {$conflictRes->id}) out of room. No free rooms available.");
                    }

                    // We found a new room. Move the records.
                    \App\Models\RoomMaster::where('reservation_id', $conflictRes->id)
                        ->where('room_id', $takenRoomId)
                        ->update([
                            'room_id' => $newRoom->id,
                            'room_number' => $newRoom->room_number,
                        ]);

                    // Update the Reservation record
                    $oldRoomObj = \App\Models\Room::find($takenRoomId);
                    $oldRoomNumber = $oldRoomObj ? $oldRoomObj->room_number : '';
                    $resRoomNumbers = array_map('trim', explode(',', $conflictRes->room_number));
                    $resRoomNumbers = array_map(function ($rn) use ($oldRoomNumber, $newRoom) {
                        return ($rn === $oldRoomNumber) ? $newRoom->room_number : $rn;
                    }, $resRoomNumbers);

                    $updateData = ['room_number' => implode(', ', $resRoomNumbers)];
                    if ($conflictRes->room_id == $takenRoomId) {
                        $updateData['room_id'] = $newRoom->id;
                    }
                    $conflictRes->update($updateData);
                    
                    // Add the new room to $conflictResRoomIds so we don't accidentally double-book it
                    $conflictResRoomIds[] = $newRoom->id;
                    
                    // Track message
                    $bumpedMessages[] = "Guest '{$conflictRes->guest_name}' bumped from Room {$oldRoomNumber} to {$newRoom->room_number}";
                }
            }

            // --- CHECK AVAILABILITY ---
            $validAssignedRooms = [];
            foreach ($assignedRooms as $assignedRoom) {
                if ($bookingType === 'DAYUSE' || $this->checkRoomAvailability($assignedRoom['id'], new \DateTime($checkInStr), new \DateTime($checkOutStr), $startTime, $endTime, $reservation->id)) {
                    $validAssignedRooms[] = $assignedRoom;
                }
            }
            $assignedRooms = $validAssignedRooms;

            // No of rooms reduced (e.g. 2 -> 1) while the old room list was sent unchanged: keep only the first
            // rooms in the order listed, so the dropped rooms are released from the dashboard.
            if ($requestedCount > 0 && count($assignedRooms) > $requestedCount) {
                $orderOf = array_flip(array_values($manuallySelectedNumbers));
                usort($assignedRooms, fn($a, $b) => ($orderOf[(string) $a['room_number']] ?? PHP_INT_MAX) <=> ($orderOf[(string) $b['room_number']] ?? PHP_INT_MAX));
                $assignedRooms = array_slice($assignedRooms, 0, $requestedCount);
            }

            // Auto-fill if not enough
            if (count($assignedRooms) < $requestedCount) {
                $allRooms = \App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
                foreach ($allRooms as $room) {
                    if (in_array($room->room_number, array_column($assignedRooms, 'room_number'))) {
                        continue;
                    }
                    // Rooms already checked in under this booking look "free" (own reservation is excluded)
                    if (in_array($room->id, $checkedInRoomIds)) {
                        continue;
                    }
                    if ($this->checkRoomAvailability($room->id, new \DateTime($checkInStr), new \DateTime($checkOutStr), $startTime, $endTime, $reservation->id)) {
                        $assignedRooms[] = $room->toArray();
                        if (count($assignedRooms) >= $requestedCount) {
                            break;
                        }
                    }
                }
            }

            // ❌ Not enough rooms
            if (count($assignedRooms) < $requestedCount) {
                throw new \Exception("Not enough rooms available for the selected dates. Requested $requestedCount, found " . count($assignedRooms));
            }

            // The dashboard sends the room slot's status (ROOM RESERVED / RESERVED ROOM / RESERVED) back as the booking
            // status. Without an assigned room that is not a booking status: an assigned booking goes back to
            // CONFIRMED, any other keeps its own (e.g. Checked-In of a part checked-in booking).
            $roomStatuses = ['ROOM RESERVED', 'RESERVED ROOM', 'RESERVED'];
            $isAssigned = (bool) ($onlyProvided['is_room_reserved'] ?? $reservation->is_room_reserved);
            if (!$isAssigned && in_array(strtoupper($onlyProvided['status'] ?? $reservation->status ?? ''), $roomStatuses)) {
                $onlyProvided['status'] = in_array(strtoupper($reservation->status ?? ''), array_merge($roomStatuses, ['']))
                    ? 'CONFIRMED'
                    : $reservation->status;
            }
            // ✅ Update reservation
            $wasLowPriceApproved = (bool) $reservation->low_price_approved;
            $reservation->update($onlyProvided);
            $reservation = $reservation->fresh();
            // Low price approved in this update → log it as "Reservation (Price Approval)" instead of a plain edit
            $editLabel = (!$wasLowPriceApproved && (bool) $reservation->low_price_approved)
                ? 'RESERVATION (LOW PRICE APPROVAL)'
                : 'RESERVATION (EDIT)';

            // Only update room_id/room_number if rooms were actually assigned
            if (!empty($assignedRooms)) {
                $finalRoomNumbers = implode(', ', array_column($assignedRooms, 'room_number'));
                $reservation->update([
                    'room_id' => $assignedRooms[0]['id'],
                    'room_number' => $finalRoomNumbers
                ]);
            }

            // Log RESERVATION (EDIT) transaction for reporting when reservation is manually edited
            $user = \Illuminate\Support\Facades\Auth::user();
            $performingUser = $user ? $user->name : ($request->input('reserved_username') ?? $request->input('user_name') ?? $request->input('tariff_by') ?? ($reservation->tariff_by ?? 'FO'));

            $editTx = \App\Models\DayAmountTransaction::create([
                'reservation_id'      => $reservation->id,
                'booking_id'          => $reservation->booking_id,
                'phone_number'        => $reservation->phone_no,
                'room_number'         => $reservation->room_number,
                'company_name'        => $reservation->company_name,
                'guest_name'          => $reservation->guest_name,
                'check_in_guest_name' => $reservation->guest_name,
                'guest_phone_no'      => $reservation->phone_no,
                'booking_type'        => $reservation->booking_type,
                'room_type'           => $reservation->room_type,
                'payment_type'        => $editLabel,
                'user_name'           => $performingUser,
                'tariff_by'           => $performingUser,
                'date'                => date('Y-m-d'),
                'time'                => date('H:i:s'),
                'receipt_date'        => date('Y-m-d'),
                'adv_type'            => $editLabel,
                'total_gross'         => $reservation->total_gross_amt ?? 0,
                'old_amount'          => 0,
                'cash'                => 0,
                'upi'                 => 0,
                'card'                => 0,
                'bank'                => 0,
                'credit'              => 0,
                'refund'              => 0,
                'old_pay_mode'        => $reservation->pay_mode ?? 'CASH',
            ]);
            $editTx->receipt_no = 'Rcp-' . str_pad($editTx->id, 4, '0', STR_PAD_LEFT) . '-RES-EDIT';
            $editTx->save();

            $checkInStr = $reservation->check_in_date->format('Y-m-d');
            $checkOutStr = $reservation->check_out_date->format('Y-m-d');
            $startTime = $reservation->check_in_time ?? '12:00:00';
            $endTime = $reservation->check_out_time ?? '11:00:00';

            $mappedStatus = 'RESERVED ROOM';
            $statusInput = strtoupper($reservation->status ?? 'Confirmed');
            $isNonAC = (strpos(strtoupper($reservation->room_type ?? ''), 'NON AC') !== false);
            $bookingType = strtoupper($reservation->booking_type ?? '');

            if ($statusInput === 'CHECK-IN' || $statusInput === 'CHECK IN') {
                if ($bookingType === 'DAYUSE') {
                    $mappedStatus = $isNonAC ? 'DAYUSE NON AC' : 'DAYUSE AC';
                } elseif ($bookingType === '3 HOURS') {
                    $mappedStatus = $isNonAC ? '3 HOURS NON AC' : '3 HOURS AC';
                } elseif ($bookingType === '6 HOURS') {
                    $mappedStatus = $isNonAC ? '6 HOURS NON AC' : '6 HOURS AC';
                } else {
                    $mappedStatus = $isNonAC ? 'CHECK IN NON AC' : 'CHECK IN AC';
                }
            } elseif ($statusInput === 'RESERVED' || $statusInput === 'CONFIRMED' || $statusInput === 'RESERVATION') {
                $mappedStatus = 'RESERVED ROOM';
            }

            if (!empty($reservation->is_room_reserved) && $reservation->is_room_reserved == true) {
                $mappedStatus = 'ROOM RESERVED';
            }

            $startDate = new \DateTime($checkInStr);
            $endDate = new \DateTime($checkOutStr);
            $interval = new \DateInterval('P1D');
            $endForLoop = (clone $endDate)->modify('+1 day');
            $dateRange = new \DatePeriod($startDate, $interval, $endForLoop);

            foreach ($assignedRooms as $roomData) {
                foreach ($dateRange as $date) {
                    $dateStr = $date->format('Y-m-d');
                    
                    $slotStart = '00:00:00';
                    $slotEnd = '23:59:59';

                    if ($checkInStr === $checkOutStr) {
                        $slotStart = $startTime;
                        $slotEnd = $endTime;
                    } else {
                        if ($dateStr === $checkInStr) $slotStart = $startTime;
                        if ($dateStr === $checkOutStr) $slotEnd = $endTime;
                    }

                    RoomMaster::where('room_id', $roomData['id'])
                        ->where('date', $dateStr)
                        ->whereIn('status', ['Available', 'AVAILABLE'])
                        ->delete();

                    RoomMaster::create([
                        'room_id' => $roomData['id'],
                        'room_number' => $roomData['room_number'],
                        'status' => $mappedStatus,
                        'date' => $dateStr,
                        'start_time' => $slotStart,
                        'end_time' => $slotEnd,
                        'guest_name' => $reservation->guest_name,
                        'reservation_id' => $reservation->id
                    ]);
                }
            }

            \Illuminate\Support\Facades\DB::commit();
            
            $respData = $reservation->fresh()->toArray();
            if (!empty($bumpedMessages)) {
                $respData['swap_messages'] = $bumpedMessages;
            }
            
            return response()->json($respData);
            
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
    public function destroy(Reservation $reservation)
    {
        $activeStatuses = ['CHECKED-IN', 'Checked-In', 'Checked-in', 'PARTIALLY CHECKED-OUT'];

        // Find room_ids that are ACTIVELY checked-in — these are NEVER touched
        $activeCheckInRoomIds = \App\Models\CheckIn::where('reservation_id', $reservation->id)
            ->whereIn('status', $activeStatuses)
            ->pluck('room_id')
            ->toArray();

        // Free RoomMaster slots for NON-checked-in rooms only (mark as AVAILABLE)
        \App\Models\RoomMaster::where('reservation_id', $reservation->id)
            ->when(!empty($activeCheckInRoomIds), fn($q) => $q->whereNotIn('room_id', $activeCheckInRoomIds))
            ->update(['status' => 'AVAILABLE', 'guest_name' => '', 'reservation_id' => null]);

        // Delete only pending (non-active) check-ins
        \App\Models\CheckIn::where('reservation_id', $reservation->id)
            ->whereNotIn('status', $activeStatuses)
            ->delete();

        // Clean up advances and room shifts
        \App\Models\Advance::where('reservation_id', $reservation->id)->delete();
        \App\Models\RoomShift::where('reservation_id', $reservation->id)->delete();

        // Update status to 'Deleted' so the record stays in database for user activity reports
        $reservation->update(['status' => 'Deleted']);

        return response()->json(['message' => 'Reservation deleted successfully.']);
    }

    /**
     * Cancel Reservation
     */
    public function cancel(Reservation $reservation)
    {
        $activeStatuses = ['CHECKED-IN', 'Checked-In', 'Checked-in', 'PARTIALLY CHECKED-OUT'];
        $checkedInRoomIds = \App\Models\CheckIn::where('reservation_id', $reservation->id)
            ->whereIn('status', $activeStatuses)
            ->pluck('room_id')->toArray();

        // Release only rooms that are NOT currently checked-in
        \App\Models\RoomMaster::where('reservation_id', $reservation->id)
            ->when(!empty($checkedInRoomIds), function ($q) use ($checkedInRoomIds) {
                $q->whereNotIn('room_id', $checkedInRoomIds);
            })
            ->update([
                'status' => 'AVAILABLE',
                'guest_name' => '',
                'reservation_id' => null
            ]);

        $reservation->update(['status' => 'Cancelled']);
        return response()->json(['message' => 'Reservation cancelled. Pending rooms released. Active check-ins are unaffected.', 'reservation' => $reservation]);
    }

    /**
     * Handle No Show
     */
    public function noShow(Request $request, Reservation $reservation)
    {
        // every booking can be No Show (any company, with or without advance)
        // Who marked it and when: the Shift History No Show row shows this user / time
        $noShowBy = $request->user()?->username ?: $request->user()?->name ?: $request->header('X-User-Name') ?: $request->input('user_name');
        $activeStatuses = ['CHECKED-IN', 'Checked-In', 'Checked-in', 'PARTIALLY CHECKED-OUT'];
        $checkedInRoomIds = \App\Models\CheckIn::where('reservation_id', $reservation->id)
            ->whereIn('status', $activeStatuses)
            ->pluck('room_id')->toArray();

        // Release only rooms that are NOT currently checked-in
        \App\Models\RoomMaster::where('reservation_id', $reservation->id)
            ->when(!empty($checkedInRoomIds), function ($q) use ($checkedInRoomIds) {
                $q->whereNotIn('room_id', $checkedInRoomIds);
            })
            ->update([
                'status' => 'AVAILABLE',
                'guest_name' => '',
                'reservation_id' => null
            ]);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($reservation, $noShowBy) {
            $updateData = ['status' => 'NO SHOW', 'no_show_at' => now()];
            if ($noShowBy) {
                $updateData['no_show_by'] = $noShowBy;
            }

            if (empty($reservation->invoice_no)) {
                $updateData['invoice_no'] = (new ReportController)->generateInvoiceNo('HOV');
            }

            $reservation->update($updateData);

            // Multi-room No Show: every room gets its own invoice number, in serial order
            $this->assignRoomInvoiceNos($reservation);

            return response()->json(['message' => 'Reservation marked as NO SHOW. Pending rooms released. Active check-ins are unaffected.', 'reservation' => $reservation]);
        });
    }

    /**
     * One invoice number per room of a multi-room No Show ({"204": "HOV-..24", "306": "HOV-..25", ...}).
     * The first room keeps the reservation's invoice_no; each next number is generated after the previous
     * one is saved, so the generator (which reads room_invoice_nos) never hands out a duplicate.
     */
    public function assignRoomInvoiceNos(Reservation $reservation): void
    {
        $rooms = array_values(array_filter(array_map('trim', explode(',', (string) $reservation->room_number))));
        if (count($rooms) <= 1) {
            return;
        }
        $map = (array) ($reservation->room_invoice_nos ?? []);
        foreach ($rooms as $i => $roomNo) {
            if (!empty($map[$roomNo])) {
                continue;
            }
            $map[$roomNo] = ($i === 0 && !empty($reservation->invoice_no))
                ? $reservation->invoice_no
                : (new ReportController)->generateInvoiceNo('HOV');
            $reservation->room_invoice_nos = $map;
            $reservation->save();
        }
    }

    /**
     * Refund Reservation
     */
    public function refund(Reservation $reservation)
    {
        $reservation->update(['status' => 'REFUND']);

        // Reset room status to AVAILABLE for the booked dates
        \App\Models\RoomMaster::where('reservation_id', $reservation->id)->update([
            'status' => 'AVAILABLE',
            'guest_name' => '',
            'reservation_id' => null
        ]);

        return response()->json(['message' => 'Reservation marked as REFUND and rooms marked as AVAILABLE successfully', 'reservation' => $reservation]);
    }

    /** Reservation Refund popup: how much advance was paid and how much is already refunded. */
    public function refundInfo(Reservation $reservation)
    {
        $paid = round((float) \App\Models\Advance::where('reservation_id', $reservation->id)->sum('advance_amount'), 2);
        $refunded = round((float) \App\Models\RefundReport::where('reservation_id', $reservation->id)->sum('refund_amount'), 2);

        return response()->json(['paid' => $paid, 'refunded' => $refunded, 'left' => round(max(0, $paid - $refunded), 2)]);
    }

    /**
     * Reservation Refund with a voucher: the money given back to the guest goes to the Refund Report
     * (and its Expenses entry) and a REFUND row in Day Amount Transactions, then the reservation is
     * marked REFUND and its rooms are freed (same as refund()).
     */
    public function refundVoucher(Request $request, Reservation $reservation)
    {
        $in = $request->validate([
            'refund_amount' => 'required|numeric|min:0.01',
            'pay_mode' => 'required|string|max:50', // one of the chosen account's modes
            'expense_account_id' => 'nullable|integer',
            'phone_pay_number' => 'nullable|string|max:255',
            'phone_pay_name' => 'nullable|string|max:255',
            'remarks' => 'nullable|string|max:500',
        ], ['refund_amount.required' => 'Enter the refund amount.', 'pay_mode.required' => 'Select the pay mode.']);
        $in['pay_mode'] = strtoupper(trim($in['pay_mode']));
        if ($error = ExpenseController::refundAccountError((int) ($in['expense_account_id'] ?? 0), $in['pay_mode'])) {
            return response()->json(['message' => $error], 422);
        }

        DB::beginTransaction();
        try {
            $res = Reservation::whereKey($reservation->id)->lockForUpdate()->first();
            if (strtoupper((string) $res->status) === 'REFUND') {
                DB::rollBack();
                return response()->json(['message' => 'This reservation is already refunded.'], 422);
            }

            $paid = round((float) \App\Models\Advance::where('reservation_id', $res->id)->sum('advance_amount'), 2);
            $refunded = round((float) \App\Models\RefundReport::where('reservation_id', $res->id)->sum('refund_amount'), 2);
            $left = round($paid - $refunded, 2);
            $amount = round((float) $in['refund_amount'], 2);
            if ($amount > $left) {
                DB::rollBack();
                return response()->json(['message' => 'Only ' . max(0, $left) . ' can be refunded (advance paid ' . $paid . ').'], 422);
            }

            $user = $request->user();
            $by = $user ? strtoupper(trim($user->username ?: $user->name)) : 'SYSTEM';
            $now = \Carbon\Carbon::now('Asia/Kolkata');
            $mode = $in['pay_mode'];

            $refund = new \App\Models\RefundReport([
                'room_number' => $res->room_number,
                'company_name' => $res->company_name,
                'booking_id' => $res->booking_id,
                'reservation_id' => $res->id,
                'check_in_id' => null,
                'refund_amount' => $amount,
                'pay_mode' => $mode,
                'phone_pay_number' => ($in['phone_pay_number'] ?? null) ?: $res->phone_no,
                'phone_pay_name' => ($in['phone_pay_name'] ?? null) ?: $res->guest_name,
                'pay_by' => $by,
                'date' => $now->format('Y-m-d'),
                'time' => $now->format('H:i:s'),
                'remarks' => trim('RESERVATION REFUND ' . trim((string) ($in['remarks'] ?? ''))),
            ]);
            $refund->expenseAccountId = (int) ($in['expense_account_id'] ?? 0) ?: null;
            $refund->save(); // its Expenses entry is made here too (RefundReport model)
            $voc = 'VOC-' . str_pad($refund->id, 4, '0', STR_PAD_LEFT);

            \App\Models\DayAmountTransaction::create([
                'reservation_id' => $res->id,
                'booking_id' => $res->booking_id,
                'phone_number' => $res->phone_no,
                'room_number' => $res->room_number,
                'company_name' => $res->company_name,
                'guest_name' => $res->guest_name,
                'check_in_guest_name' => $res->guest_name,
                'guest_phone_no' => $res->phone_no,
                'booking_type' => $res->booking_type,
                'room_type' => $res->room_type,
                'payment_type' => 'REFUND',
                'cash' => 0, 'upi' => 0, 'card' => 0, 'credit' => 0, 'cheque' => 0,
                'refund' => $amount,
                'bank' => $mode,
                'user_name' => $by,
                'date' => $refund->date,
                'time' => $refund->time,
                'receipt_no' => $voc . '-' . $mode . ' ' . $amount . '/-',
            ]);

            $res->update(['status' => 'REFUND']);
            RoomMaster::where('reservation_id', $res->id)->update(['status' => 'AVAILABLE', 'guest_name' => '', 'reservation_id' => null]);

            DB::commit();
            return response()->json(['message' => 'Refund saved.', 'voucher_id' => $voc]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Reservation refund voucher failed: ' . $e->getMessage());
            return response()->json(['message' => 'Refund could not be saved.'], 500);
        }
    }

    /**
     * Calculate Gross Amount based on Company Master rates.
     */
    public function calculateGross(Request $request)
    {
        $validated = $request->validate([
            'company_name' => 'nullable|string',
            'booking_type' => 'nullable|string',
            'room_type' => 'nullable|string',
            'pay_mode' => 'nullable|string',
            'food_plan' => 'nullable|string',
            'reference' => 'nullable|string',
            'remark' => 'nullable|string',
            'no_of_rooms' => 'nullable|integer',
            'no_of_nights' => 'nullable|integer',
            'no_of_persons' => 'nullable|integer|min:1',
        ]);

        if (empty($validated['company_name']) || empty($validated['booking_type']) || empty($validated['room_type'])) {
            return response()->json(['error' => 'Incomplete data for gross calculation. Need Company, Booking Type, and Room Type.'], 422);
        }

        $query = \App\Models\CompanyMaster::whereRaw("LOWER(REPLACE(company_name, ' ', '')) = ?", [strtolower(str_replace(' ', '', $validated['company_name']))])
            ->whereRaw("LOWER(REPLACE(booking_type, ' ', '')) = ?", [strtolower(str_replace(' ', '', $validated['booking_type']))])
            ->whereRaw("LOWER(REPLACE(room_type, ' ', '')) = ?", [strtolower(str_replace(' ', '', $validated['room_type']))]);

        // Clone query to try narrow match first
        $narrowQuery = clone $query;
        if (!empty($validated['pay_mode'])) {
            $narrowQuery->whereRaw('LOWER(payment_mode) = ?', [strtolower($validated['pay_mode'])]);
        }
        if (!empty($validated['food_plan'])) {
            $narrowQuery->whereRaw('LOWER(food_plan) = ?', [strtolower($validated['food_plan'])]);
        }

        $master = $narrowQuery->first() ?? $query->first();

        if (!$master) {
            return response()->json([
                'error' => 'Company Master not found',
                'query_params_sent' => $validated,
                'suggestion' => 'Check if a Company Master exists with these exact Company, Booking Type, and Room Type.'
            ], 404);
        }

        // Determine rate based on number of persons
        $rate = 0;
        $persons = $validated['no_of_persons'];

        if ($persons == 1) {
            $rate = $master->single_person_rate;
        } elseif ($persons == 2) {
            $rate = $master->double_person_rate;
        } elseif ($persons == 3) {
            $rate = $master->triple_person_rate;
        } else {
            $rate = $master->quad_person_rate;
        }

        // Calculation: Rate * Rooms * Nights
        $totalGross = (float) $rate * (int) $validated['no_of_rooms'] * (int) $validated['no_of_nights'];

        return response()->json([
            'company' => $master->company_name,
            'rate_per_room' => (float) $rate,
            'total_gross_amt' => $totalGross
        ]);
    }

    /**
     * Auto Generate Booking ID based on Company Name payload.
     */
    public function generateBookingId(Request $request)
    {
        $validated = $request->validate([
            'company_name' => 'nullable|string',
            'booking_id_code' => 'nullable|string',
        ]);

        $prefix = '';

        if (!empty($validated['booking_id_code'])) {
            $prefix = $validated['booking_id_code'];
        } elseif (!empty($validated['company_name'])) {
            // First 3 letters of company name
            $prefix = substr($validated['company_name'], 0, 3);
        } else {
            $prefix = 'BK';
        }

        $prefix = strtoupper($prefix);

        // Generate 2 random letters and 8 random numbers, ensuring uniqueness
        do {
            $letters = substr(str_shuffle('ABCDEFGHIJKLMNOPQRSTUVWXYZ'), 0, 2);
            $numbers = str_pad(mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT);

            $bookingId = $prefix . '-' . $letters . $numbers;
            $exists = \App\Models\Reservation::where('booking_id', $bookingId)->exists();
        } while ($exists);

        return response()->json([
            'booking_id' => $bookingId,
            'prefix' => $prefix,
            'letters' => $letters,
            'numbers' => $numbers
        ]);
    }

    /**
     * 3 HOURS / 6 HOURS booking that runs past midnight (e.g. 11 PM -> 2 AM): the forms send the same
     * check-out date as the check-in date, so the slot was saved backwards (23:00 -> 02:00 on one day).
     * Returns the next day as the check-out date for such a booking, else null (nothing to change).
     */
    private static function hourlyOutDate(?string $bookingType, $inDate, $outDate, $inTime, $outTime): ?string
    {
        if (strpos(strtoupper((string) $bookingType), 'HOUR') === false || !$inDate || !$inTime || !$outTime) {
            return null;
        }
        $in = date('Y-m-d', strtotime((string) $inDate));
        $out = $outDate ? date('Y-m-d', strtotime((string) $outDate)) : $in;
        $tIn = strtotime((string) $inTime);
        $tOut = strtotime((string) $outTime);
        if ($out !== $in || $tIn === false || $tOut === false) {
            return null;
        }
        return date('H:i:s', $tOut) <= date('H:i:s', $tIn) ? date('Y-m-d', strtotime($in . ' +1 day')) : null;
    }

    /**
     * Reservation form, while the user picks dates / times (nothing is saved):
     * how many rooms are free for that time (same check as Save, with the 1 hour cleaning gap), and for
     * 3 / 6 HOURS bookings the nearest start times on that day that do have enough rooms.
     * GET check_in_date, check_out_date, check_in_time, check_out_time, booking_type, room_type, no_of_rooms,
     *     room_number (optional, "101, 102": only those rooms), exclude_id (reservation being updated)
     */
    public function slotCheck(Request $request)
    {
        $inDate = $request->query('check_in_date');
        if (!$inDate || strtotime($inDate) === false) {
            return response()->json(['message' => 'check_in_date is required'], 422);
        }
        $inDate = date('Y-m-d', strtotime($inDate));
        $outDate = $request->query('check_out_date') ? date('Y-m-d', strtotime($request->query('check_out_date'))) : $inDate;
        // 3 HOURS / 6 HOURS may come in booking_type or room_type (the form keeps it in room_type)
        $type = strtoupper(trim($request->query('booking_type') . ' ' . $request->query('room_type')));
        $hm = fn ($t, $def) => date('H:i:s', strtotime((string) ($t ?: $def)));
        $inTime = $hm($request->query('check_in_time'), '12:00:00');
        $outTime = $hm($request->query('check_out_time'), '11:00:00');
        $excludeId = $request->query('exclude_id') ?: null;

        $numbers = array_values(array_filter(array_map('trim', explode(',', (string) $request->query('room_number')))));
        $rooms = $numbers
            ? \App\Models\Room::whereIn('room_number', $numbers)->get()
            : \App\Models\Room::all();
        $rooms = $rooms->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $needed = $numbers ? count($numbers) : max(1, (int) $request->query('no_of_rooms', 1));
        $this->availMemo = []; // read-only: reuse the room lookups across the times tried

        // the asked time
        $outDate = self::hourlyOutDate($type, $inDate, $outDate, $inTime, $outTime) ?? $outDate;
        $free = $rooms->filter(fn ($r) => $this->checkRoomAvailability($r->id, new \DateTime($inDate), new \DateTime($outDate), $inTime, $outTime, $excludeId))
            ->pluck('room_number')->values()->all();
        $ok = count($free) >= $needed;

        // 3 / 6 HOURS: nearest start times on the same day with enough free rooms
        // (always sent, also when the asked time has rooms: the form shows them as possible times)
        $suggestions = [];
        $hours = str_contains($type, '6 HOUR') ? 6 : (str_contains($type, '3 HOUR') ? 3 : 0);
        if ($hours) {
            $asked = (int) substr($inTime, 0, 2);
            $starts = range(0, 23);
            usort($starts, fn ($a, $b) => [abs($a - $asked), $a] <=> [abs($b - $asked), $b]);
            foreach ($starts as $h) {
                $s = sprintf('%02d:%02d:00', $h, (int) substr($inTime, 3, 2));
                // same time, or (today) a start time already gone (now 5:40 PM -> no 5:00 PM)
                if ($s === $inTime || ($inDate === now()->format('Y-m-d') && $s <= now()->format('H:i:s'))) {
                    continue;
                }
                $e = date('H:i:s', strtotime("$s +$hours hours"));
                $o = self::hourlyOutDate($type, $inDate, $inDate, $s, $e) ?? $inDate;
                $n = $rooms->filter(fn ($r) => $this->checkRoomAvailability($r->id, new \DateTime($inDate), new \DateTime($o), $s, $e, $excludeId))->count();
                if ($n >= $needed) {
                    $suggestions[] = ['check_in_time' => $s, 'check_out_time' => $e, 'check_out_date' => $o, 'free' => $n];
                    if (count($suggestions) >= 4) {
                        break;
                    }
                }
            }
            usort($suggestions, fn ($a, $b) => strcmp($a['check_in_time'], $b['check_in_time']));
        }

        return response()->json([
            'ok' => $ok,
            'needed' => $needed,
            'free' => count($free),
            'free_rooms' => $free,
            'busy_rooms' => $numbers ? array_values(array_diff($numbers, $free)) : [],
            'check_in_date' => $inDate,
            'check_out_date' => $outDate,
            'check_in_time' => $inTime,
            'check_out_time' => $outTime,
            'cleaning_gap_minutes' => self::CLEANING_GAP / 60,
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * Dashboard day header: for one date, every 3 HOURS (or 6 HOURS) start time and how many rooms are free;
     * hours=dayuse: one line for DAY USE with the company master's in / out time (nothing saved).
     */
    public function daySlots(Request $request)
    {
        $date = $request->query('date');
        if (!$date || strtotime($date) === false) {
            return response()->json(['message' => 'date is required'], 422);
        }
        $date = date('Y-m-d', strtotime($date));
        $dayUse = strtoupper((string) $request->query('hours')) === 'DAYUSE';
        $hours = $dayUse ? 0 : ((int) $request->query('hours', 3) === 6 ? 6 : 3);
        $type = $dayUse ? 'DAY USE' : "$hours HOURS";
        $this->availMemo = []; // read-only: reuse the room lookups across the 24 start times
        $rooms = \App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();

        // DAY USE: the in / out time of the company master's DAY USE row (00:00 - 23:00 here), one line
        $starts = range(0, 23);
        $dayUseTimes = null;
        if ($dayUse) {
            $m = \Illuminate\Support\Facades\DB::table('company_masters')
                ->whereRaw("REPLACE(UPPER(room_type), ' ', '') LIKE '%DAYUSE%'")
                ->whereNotNull('check_in_time')->whereNotNull('check_out_time')
                ->orderBy('id')->first(['check_in_time', 'check_out_time']);
            // DAY USE = 12 hours from the master in hour (same as the reservation form)
            $duIn = date('H', strtotime($m->check_in_time ?? '00:00')) . ':00:00';
            $dayUseTimes = [$duIn, date('H:i:s', strtotime("$duIn +12 hours"))];
            $starts = [0];
        }

        $slots = [];
        foreach ($starts as $h) {
            $s = $dayUse ? $dayUseTimes[0] : sprintf('%02d:00:00', $h);
            $e = $dayUse ? $dayUseTimes[1] : date('H:i:s', strtotime("$s +$hours hours"));
            // today: only start times still to come (now 5:40 PM -> from 6:00 PM); DAY USE stays (whole day)
            if (!$dayUse && $date === now()->format('Y-m-d') && $s <= now()->format('H:i:s')) {
                continue;
            }
            $o = self::hourlyOutDate($type, $date, $date, $s, $e) ?? $date;
            $free = $rooms->filter(fn ($r) => $this->checkRoomAvailability($r->id, new \DateTime($date), new \DateTime($o), $s, $e))
                ->pluck('room_number')->values()->all();
            $slots[] = ['check_in_time' => $s, 'check_out_time' => $e, 'check_out_date' => $o, 'free' => count($free), 'rooms' => $free];
        }
        $this->availMemo = null;

        return response()->json([
            'date' => $date,
            'hours' => $dayUse ? 'dayuse' : $hours,
            'room_type' => $type,
            'total_rooms' => $rooms->count(),
            'cleaning_gap_minutes' => self::CLEANING_GAP / 60,
            'slots' => $slots,
        ]);
    }

    /** Remembered room lookups while one read-only screen checks many times (null = off, always fresh). */
    private ?array $availMemo = null;

    /** Seconds kept free for room cleaning between two guests' reservations of the same room (1 hour). */
    private const CLEANING_GAP = 3600;

    private function checkRoomAvailability($roomId, $startDate, $endDate, $startTime = '12:00:00', $endTime = '11:00:00', $excludeReservationId = null)
    {
        // Clone dates to avoid modifying original objects during FIFO loops
        $calcStartDate = clone $startDate;
        $calcEndDate = clone $endDate;

        $interval = new \DateInterval('P1D');
        $dateRange = new \DatePeriod($calcStartDate, $interval, (clone $calcEndDate)->modify('+1 day'));

        $checkInStr = $calcStartDate->format('Y-m-d');
        $checkOutStr = $calcEndDate->format('Y-m-d');
        $todayStr = date('Y-m-d');

        $sec = function ($time) {
            [$h, $m, $s] = array_map('intval', array_pad(explode(':', date('H:i:s', strtotime((string) $time))), 3, 0));
            return $h * 3600 + $m * 60 + $s;
        };
        $fmt = fn ($s) => sprintf('%02d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);

        // Does a booking / block on $dateStr clash? Other guests' bookings: within $gapFrom..$gapTo (time + cleaning gap).
        // Manual blocks (no reservation): within $from..$to only (null = gap-only check, blocks ignored).
        // read-only screens (slot check, day slots) check many times for the same rooms: remember the answers
        $memo = function ($key, callable $fn) {
            if ($this->availMemo === null) {
                return $fn();
            }
            if (!array_key_exists($key, $this->availMemo)) {
                $this->availMemo[$key] = $fn();
            }
            return $this->availMemo[$key];
        };

        $slotClash = function ($dateStr, $from, $to, $gapFrom, $gapTo) use ($roomId, $excludeReservationId, $memo) {
            // all the room's busy rows of the day; the time window is applied below (HH:MM:SS compare, as in SQL)
            $records = $memo("rm|$roomId|$dateStr|$excludeReservationId", fn () => RoomMaster::where('room_id', $roomId)
                ->where('date', $dateStr)
                ->whereNotIn('status', [
                    'AVAILABLE', 'Available', 'READY', 'Ready',
                    'IN PROGRESS', 'NOTREADY', 'NOT READY',
                    'IN PROGRESS NOT READY', 'IN PROGRESS AVAILABLE', 'in progress available',
                    'CLEANING', 'WAITING'
                ])
                ->when($excludeReservationId, function ($q) use ($excludeReservationId) {
                    $q->where(function ($sub) use ($excludeReservationId) {
                        $sub->whereNull('reservation_id')
                            ->orWhere('reservation_id', '!=', $excludeReservationId);
                    });
                })
                ->get())
                ->filter(fn ($r) => $gapFrom < substr((string) $r->end_time, 0, 8) && substr((string) $r->start_time, 0, 8) < $gapTo);

            foreach ($records as $record) {
                if (!$record->reservation_id) {
                    // Manual block like MAINTENANCE/BLOCK: only its own time counts
                    if ($from !== null && $from < substr((string) $record->end_time, 0, 8) && substr((string) $record->start_time, 0, 8) < $to) {
                        return true;
                    }
                    continue;
                }
                // a guest who has checked out (or a cancelled booking) does not hold the room
                $holds = $memo("held|$roomId|{$record->reservation_id}", function () use ($roomId, $record) {
                    $checkInRecord = \App\Models\CheckIn::where('room_id', $roomId)
                        ->where('reservation_id', $record->reservation_id)
                        ->latest()
                        ->first();
                    if ($checkInRecord) {
                        return strtoupper($checkInRecord->status) !== 'CHECKED-OUT';
                    }
                    $res = \App\Models\Reservation::find($record->reservation_id);
                    return !$res || !in_array(strtoupper($res->status), ['CHECKED-OUT', 'CANCELLED', 'NO SHOW']);
                });
                if ($holds) {
                    return true;
                }
            }
            return false;
        };
        foreach ($dateRange as $date) {
            $dateStr = $date->format('Y-m-d');

            // --- Slot-based overlap check ---
            $searchStart = '00:00:00';
            $searchEnd = '23:59:59';

            if ($dateStr === $checkInStr)
                $searchStart = $startTime;
            if ($dateStr === $checkOutStr)
                $searchEnd = $endTime;
            if ($checkInStr === $checkOutStr) {
                $searchStart = $startTime;
                $searchEnd = $endTime;
            }

            // 1. Check for manual blocks (MAINTENANCE, BLOCK) that are active for this time slot
            // resolveStatus handles carry-forward of maintenance/block
            $currentStatus = $memo("rs|$roomId|$dateStr|$searchStart",
                fn () => strtoupper(RoomMaster::resolveStatus($roomId, $dateStr, $searchStart)->status ?? 'AVAILABLE'));

            if (in_array($currentStatus, ['BLOCK', 'MAINTENANCE', 'ROOM SHIFT'])) {
                return false; // Room is manually blocked
            }

            // 2. Check for active Check-Ins (excluding current reservation)
            // Especially important for TODAY and PAST dates
            $activeCheckIn = $memo("ci|$roomId|$dateStr|$excludeReservationId", fn () => \App\Models\CheckIn::where('room_id', $roomId)
                ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in'])
                ->where('check_in_date', '<=', $dateStr)
                ->where('check_out_date', '>', $dateStr)
                ->when($excludeReservationId, function ($q) use ($excludeReservationId) {
                    $q->where('reservation_id', '!=', $excludeReservationId);
                })
                ->exists());

            if ($activeCheckIn) {
                return false; // Room is occupied by someone else
            }

            // 3. Slot overlaps in RoomMaster (excluding current reservation). Another guest's booking also needs
            //    the CLEANING GAP (1 hour) before and after this one; manual blocks only the exact time.
            $from = $searchStart;
            $to = $searchEnd;
            if ($dateStr === $checkInStr) {
                $from = $sec($searchStart) >= self::CLEANING_GAP ? $fmt($sec($searchStart) - self::CLEANING_GAP) : '00:00:00';
            }
            if ($dateStr === $checkOutStr) {
                $to = $sec($searchEnd) + self::CLEANING_GAP < 86400 ? $fmt($sec($searchEnd) + self::CLEANING_GAP) : '23:59:59';
            }
            if ($slotClash($dateStr, $searchStart, $searchEnd, $from, $to)) {
                return false;
            }
        }

        // the gap reaching into the day before / after (booking from 00:30, or up to 23:30)
        $startSec = $sec($startTime);
        if ($startSec < self::CLEANING_GAP) {
            $prev = (clone $calcStartDate)->modify('-1 day')->format('Y-m-d');
            if ($slotClash($prev, null, null, $fmt($startSec + 86400 - self::CLEANING_GAP), '23:59:59')) {
                return false;
            }
        }
        $endSec = $sec($endTime);
        if ($endSec + self::CLEANING_GAP > 86400) {
            $next = (clone $calcEndDate)->modify('+1 day')->format('Y-m-d');
            if ($slotClash($next, null, null, '00:00:00', $fmt($endSec + self::CLEANING_GAP - 86400))) {
                return false;
            }
        }
        return true;
    }

    private function resolveRoomStatus($roomId, $date)
    {
        $res = RoomMaster::resolveStatus($roomId, $date);
        return $res->status;
    }

    // Booking ID duplicate checks skip reservations with status "Deleted" (any case)
    private static function notDeleted($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('status')->orWhereRaw('UPPER(status) <> ?', ['DELETED']);
        });
    }

    public function checkBookingIdUnique(Request $request)
    {
        $request->validate([
            'booking_id' => 'required|string',
            'ignore_id' => 'nullable|integer' // Optional: if checking during an update
        ]);

        $query = Reservation::where('booking_id', $request->booking_id);
        // Deleted reservations do not count: their booking ID may be used again
        self::notDeleted($query);

        if ($request->filled('ignore_id')) {
            $query->where('id', '!=', $request->ignore_id);
        }

        $exists = $query->exists();

        return response()->json([
            'booking_id' => $request->booking_id,
            'is_unique' => !$exists
        ]);
    }
}
