<?php

namespace App\Http\Controllers;

use App\Models\CheckIn;
use App\Models\Reservation;
use App\Models\RoomMaster;
use Illuminate\Http\Request;

class CheckInController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = CheckIn::query();
        if ($request->has('date')) {
            $query->whereDate('check_in_date', $request->date);
        }
        if ($request->has('phone_no')) {
            $query->where('guest_phone_no', $request->phone_no);
        }
        if ($request->has('low_price')) {
            $lowPriceVal = filter_var($request->input('low_price'), FILTER_VALIDATE_BOOLEAN);
            $query->where('low_price', $lowPriceVal);
        }
        if ($request->has('low_price_approved')) {
            $approvedVal = filter_var($request->input('low_price_approved'), FILTER_VALIDATE_BOOLEAN);
            $query->where('low_price_approved', $approvedVal);
        }
        $checkIns = $query->orderBy('id', 'desc')->get();
        $results = $checkIns->map(function ($ci) {
            $services = \App\Models\GuestAdditionalService::where('check_in_id', $ci->id)->get();
            $ci->total_service_charges = round($services->sum('total_charges'), 2);
            $ci->total_service_paid = round($services->sum('present_paid'), 2);
            $ci->total_service_balance = round($services->sum('remaining_balance'), 2);
            $ci->services_list = $services;

            if ($ci->reservation_id) {
                $allRooms = \App\Models\RoomMaster::where('reservation_id', $ci->reservation_id)->pluck('room_number')->unique()->values()->toArray();
                $allCheckIns = \App\Models\CheckIn::where('reservation_id', $ci->reservation_id)->get();
                
                $checkedInRooms = $allCheckIns->filter(function($c) {
                    return in_array(strtoupper($c->status), ['CHECKED-IN', 'PARTIALLY CHECKED-OUT']);
                })->pluck('room_number')->unique()->values()->toArray();

                $checkedOutRooms = $allCheckIns->filter(function($c) {
                    return strtoupper($c->status) === 'CHECKED-OUT';
                })->pluck('room_number')->unique()->values()->toArray();

                $reservedRooms = array_values(array_diff($allRooms, $checkedInRooms, $checkedOutRooms));

                $ci->rooms_list = implode(', ', $allRooms);
                $ci->rooms_count = count($allRooms);
                $ci->reserved_rooms_list = implode(', ', $reservedRooms);
                $ci->reserved_rooms_count = count($reservedRooms);
                $ci->checked_in_rooms_list = implode(', ', $checkedInRooms);
                $ci->checked_in_rooms_count = count($checkedInRooms);
                $ci->checked_out_rooms_list = implode(', ', $checkedOutRooms);
                $ci->checked_out_rooms_count = count($checkedOutRooms);
            }

            return $ci;
        });
        return response()->json($results);
    }

    /** chain-move log lines, written to storage/logs/room-moves.log only after the check-in is committed */
    private array $pendingMoveLogs = [];

    /**
     * Store a newly created resource in storage.
     * Everything (moving other guests' reservations out of the room, chain moves, the check-in itself) is one
     * database transaction: when the check-in fails, every moved reservation goes back to its old room.
     */
    public function store(Request $request)
    {
        $this->pendingMoveLogs = [];
        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $response = $this->storeCheckIn($request);
            $status = method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 200;
            if ($status >= 400) {
                \Illuminate\Support\Facades\DB::rollBack();
                $this->pendingMoveLogs = [];
                return $response;
            }
            \Illuminate\Support\Facades\DB::commit();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            $this->pendingMoveLogs = [];
            throw $e;
        }
        if ($this->pendingMoveLogs) {
            try {
                $log = \Illuminate\Support\Facades\Log::build(['driver' => 'single', 'path' => storage_path('logs/room-moves.log')]);
                foreach ($this->pendingMoveLogs as $line) {
                    $log->info($line);
                }
            } catch (\Throwable $e) {
                // logging must never break a saved check-in
            }
            $this->pendingMoveLogs = [];
        }
        return $response;
    }

    private function storeCheckIn(Request $request)
    {
        $validated = $request->validate([
            'reservation_id' => 'nullable|exists:reservations,id',
            'room_id' => 'required|exists:rooms,id',
            'room_number' => 'required|string',
            'booking_guest_name' => 'nullable|string',
            'booking_phone_no' => 'nullable|string',
            'check_in_guest_name' => 'nullable|string',
            'guest_phone_no' => 'nullable|string',
            'check_in_date' => 'required|date',
            'check_in_time' => 'nullable|string',
            'check_out_date' => 'required|date',
            'check_out_time' => 'nullable|string',
            'no_of_nights' => 'required|integer',
            'no_of_guests' => 'required|integer',
            'child' => 'nullable|integer',
            'id_proof_no' => 'nullable|string',
            'id_proof_type' => 'nullable|string',
            'state' => 'nullable|string',
            'district_name' => 'nullable|string',
            'address' => 'nullable|string',
            'visiting_purpose' => 'nullable|string',
            'booking_type' => 'nullable|string',
            'room_type' => 'nullable|string',
            'ep_cp_plan' => 'nullable|string',
            'company_name' => 'nullable|string',
            'booking_id' => 'nullable|string',
            'citizenship' => 'nullable|string',
            'country_name' => 'nullable|string',
            'status' => 'nullable|string',
            'cust_gst_company' => 'nullable|string',
            'customer_gst_no' => 'nullable|string',
            'credit_company' => 'nullable|string',
            'total_gross' => 'nullable|numeric',
            'total_tax' => 'nullable|numeric',
            'total_charges' => 'nullable|numeric',
            'room_charges' => 'nullable|numeric',
            'advance_amt' => 'nullable|numeric',
            'balance_amt' => 'nullable|numeric',
            'pay_mode' => 'nullable|string',
            'remarks' => 'nullable|string',
            'reference' => 'nullable|string',
            'is_credit' => 'nullable|boolean',
            'credit' => 'nullable|numeric',
            'payment_status' => 'nullable|string',
            'print_bill' => 'nullable|boolean',
            'bank' => 'nullable|string',
            'bank_name' => 'nullable|string',
            'account_name' => 'nullable|string',
            'original_check_in_date' => 'nullable|date',
            'original_check_out_date' => 'nullable|date',
            'original_check_in_time' => 'nullable|string',
            'original_check_out_time' => 'nullable|string',
            'breakfast_shifted_to_today' => 'nullable|boolean',
            'low_price' => 'nullable|boolean',
            'low_price_approved' => 'nullable|boolean',
            'original_gross' => 'nullable|numeric',
            'hike_price' => 'nullable|numeric',
            'low_price_changed_by' => 'nullable|string',
        ]);

        // Guest name / phone may be left empty (admins aren't asked, reservation may have no phone): fall back to the booking guest's
        if (empty($validated['check_in_guest_name'])) $validated['check_in_guest_name'] = $validated['booking_guest_name'] ?? null;
        if (empty($validated['guest_phone_no'])) $validated['guest_phone_no'] = $validated['booking_phone_no'] ?? null;

        // --- FINANCIAL CALCULATIONS ---
        $reservationId = $validated['reservation_id'] ?? null;

        if ($reservationId) {
            $res = \App\Models\Reservation::find($reservationId);
            if ($res) {
                // Reference / remarks entered on the reservation carry over to the check-in when not given here
                if (empty($validated['reference']) && !empty($res->reference)) $validated['reference'] = $res->reference;
                if (empty($validated['remarks'])) {
                    $resRemark = $res->remarks ?? $res->remark ?? null;
                    if (!empty($resRemark)) $validated['remarks'] = $resRemark;
                }
                if (!isset($validated['low_price']) && isset($res->low_price)) {
                    $validated['low_price'] = (bool)$res->low_price;
                }
                if (!isset($validated['low_price_approved']) && isset($res->low_price_approved)) {
                    $validated['low_price_approved'] = (bool)$res->low_price_approved;
                }
                if (!isset($validated['original_gross']) || $validated['original_gross'] === null) {
                    // Original price of THIS room: a multi-room reservation's total is split per room
                    $validated['original_gross'] = round((float)$res->total_gross_amt / max(1, (int)$res->no_of_rooms), 2);
                }
            }
        }

        $inputGross = $request->input('total_gross') ?? $validated['total_gross'] ?? 0;
        $inputTax = $request->input('total_tax') ?? $validated['total_tax'] ?? null;
        $inputCharges = $request->input('total_charges') ?? $validated['total_charges'] ?? null;
        $includeTax = $request->has('include_tax') ? filter_var($request->input('include_tax'), FILTER_VALIDATE_BOOLEAN) : null;

        $taxRecord = \App\Models\Tax::first();
        $taxPercentage = $taxRecord ? (float) $taxRecord->tax_value : 0;

        if ($includeTax === false && $inputCharges > 0) {
            // Checkbox UNCHECKED: Tax is 0, Gross = Charges
            $totalCharges = $inputCharges;
            $totalTax = 0;
            $gross = $totalCharges;
        } elseif ($includeTax === true && $inputCharges > 0) {
            // Checkbox CHECKED: Add Tax on top of Charges (Exclusive)
            $totalCharges = round((float) $inputCharges, 2);
            $gross = round($totalCharges * ((100 + $taxPercentage) / 100));
            $totalTax = round($gross - $totalCharges, 2);
        } elseif ($inputGross > 0 && $inputTax !== null && $inputCharges !== null && round((float) $inputTax + (float) $inputCharges, 2) == round((float) $inputGross, 2)) {
            // Trust the frontend if all three are provided and consistent
            $gross = $inputGross;
            $totalTax = $inputTax;
            $totalCharges = $inputCharges;
        } elseif ($inputGross > 0) {
            // Calculate inclusive: Gross is fixed, Tax and Base are derived
            $gross = $inputGross;
            $totalTax = $gross * ($taxPercentage / (100 + $taxPercentage));
            $totalCharges = $gross - $totalTax;
        } elseif ($inputCharges > 0) {
            // Default to inclusive if only charges provided without flag? 
            // Actually, usually if they provide total_charges only, they might want inclusive calculation or it's the base.
            // Let's assume inclusive by default to preserve Check-In behavior unless flag is present.
            $totalCharges = $inputCharges;
            $gross = $totalCharges * ((100 + $taxPercentage) / 100); // Inverse to make it the target
            $totalTax = $gross - $totalCharges;
        } elseif ($reservationId) {
            $res = \App\Models\Reservation::find($reservationId);
            if ($res && $res->no_of_rooms > 0) {
                // Rounded: an unrounded share (e.g. 26730.90 / 18 = 1485.0500000000002) is "more than" the
                // rounded per-room gross below and got divided a second time (82.50 instead of 1485.05)
                $gross = round((float)$res->total_gross_amt / $res->no_of_rooms, 2);
                $totalTax = $gross * ($taxPercentage / (100 + $taxPercentage));
                $totalCharges = $gross - $totalTax;
            } else {
                $gross = 0;
                $totalTax = 0;
                $totalCharges = 0;
            }
        } else {
            $gross = 0;
            $totalTax = 0;
            $totalCharges = 0;
        }

        // --- MULTI-ROOM GROSS PROPORTIONAL SPLIT ---
        // ALWAYS divide gross by no_of_rooms when frontend sends the full reservation amount.
        // This runs AFTER all the above calculations to ensure correct per-room billing.
        if ($reservationId) {
            $res = $res ?? \App\Models\Reservation::find($reservationId);
            if ($res && $res->no_of_rooms > 1) {
                $noOfRooms = (int) $res->no_of_rooms;
                $perRoomGross = round((float) $res->total_gross_amt / $noOfRooms, 2);

                // If the frontend sent the full reservation amount, divide it
                // (1 rupee tolerance: float / rounding noise around the per-room share is not a full total)
                if ($gross > $perRoomGross + 1) {
                    $gross = round($gross / $noOfRooms, 2);
                    $totalTax = round($totalTax / $noOfRooms, 2);
                    $totalCharges = round($totalCharges / $noOfRooms, 2);
                }
                // If gross is already per-room or less, keep as-is
            }
        }

        if (!isset($validated['original_gross']) || $validated['original_gross'] === null) {
            $validated['original_gross'] = (float)$gross;
        }

        $origGrossVal = (float)$validated['original_gross'];
        if (!isset($validated['hike_price']) || $validated['hike_price'] === null) {
            $validated['hike_price'] = max(0, round($origGrossVal - (float)$gross, 2));
        }

        if (!isset($validated['low_price_changed_by']) || empty($validated['low_price_changed_by'])) {
            $validated['low_price_changed_by'] = $request->input('admin_user_by') ?? $request->input('tariff_by') ?? ($request->user()?->name ?? 'Admin');
        }

        $nights = max(1, (int) ($validated['no_of_nights'] ?? 1));

        $nightsForRoomCharges = $nights;
        if ($reservationId) {
            $resForNights = \App\Models\Reservation::find($reservationId);
            $origResCheckInDate = $request->input('original_reservation_check_in_date');
            if (!$origResCheckInDate && $resForNights) {
                $origResCheckInDate = $resForNights->original_check_in_date
                    ? (\Carbon\Carbon::parse($resForNights->original_check_in_date)->format('Y-m-d'))
                    : ($resForNights->check_in_date ? \Carbon\Carbon::parse($resForNights->check_in_date)->format('Y-m-d') : null);
            }

            $resCheckOutDate = $request->input('original_reservation_check_out_date');
            if (!$resCheckOutDate && $resForNights) {
                $resCheckOutDate = $resForNights->original_check_out_date
                    ? (\Carbon\Carbon::parse($resForNights->original_check_out_date)->format('Y-m-d'))
                    : ($resForNights->check_out_date ? \Carbon\Carbon::parse($resForNights->check_out_date)->format('Y-m-d') : null);
            }
            if (!$resCheckOutDate) {
                $resCheckOutDate = $validated['check_out_date'];
            }

            if ($origResCheckInDate && $resCheckOutDate) {
                try {
                    $d1 = new \DateTime($origResCheckInDate);
                    $d2 = new \DateTime($resCheckOutDate);
                    $diffDays = (int) $d1->diff($d2)->days;
                    if ($diffDays > 0) {
                        $nightsForRoomCharges = $diffDays;
                    }
                } catch (\Exception $e) {
                }
            } elseif ($resForNights && (int) $resForNights->no_of_nights > 0) {
                $nightsForRoomCharges = (int) $resForNights->no_of_nights;
            }
        }

        $roomCharges = $totalCharges / max(1, $nightsForRoomCharges);

        $validated['total_gross'] = round($gross, 2);
        $validated['total_tax'] = round($totalTax, 2);
        $validated['total_charges'] = round($totalCharges, 2);
        $validated['room_charges'] = round($roomCharges, 2);

        // Capture what was sent in the request as a new payment
        $newAdvancePaidAtCheckIn = (float) ($validated['advance_amt'] ?? $request->input('advance_amt') ?? 0);
        $advancePaid = $newAdvancePaidAtCheckIn;

        // --- MULTI-ROOM ADVANCE PROPORTIONAL SPLIT ---
        // If this check-in is linked to a multi-room reservation, always divide the advance per room.
        if ($reservationId) {
            $res = \App\Models\Reservation::find($reservationId);
            if ($res && $res->no_of_rooms > 1) {
                $noOfRooms = (int) $res->no_of_rooms;
                $perRoomAdvance = round((float)$res->advance_amt / $noOfRooms, 2);

                if ($newAdvancePaidAtCheckIn <= 0) {
                    // Frontend sent nothing - use proportional share from reservation
                    $advancePaid = $perRoomAdvance;
                } elseif (round($newAdvancePaidAtCheckIn, 2) == $perRoomAdvance) {
                    // Frontend already sent the per-room amount - keep as-is
                    $advancePaid = $newAdvancePaidAtCheckIn;
                } else {
                    // Frontend sent any other amount (full total or new amount) - divide it
                    $advancePaid = round($newAdvancePaidAtCheckIn / $noOfRooms, 2);
                }
            } elseif ($res && $res->no_of_rooms == 1) {
                // Single room reservation - use as-is, or pull from reservation if 0
                if ($newAdvancePaidAtCheckIn <= 0) {
                    $advancePaid = (float) $res->advance_amt;
                }
            }
        }

        $balanceAmt = $gross - $advancePaid;
        $validated['advance_amt'] = round($advancePaid, 2);

        // --- CREDIT LOGIC ---
        $isCredit = $validated['is_credit'] ?? $request->input('is_credit') ?? false;
        if ($isCredit) {
            $validated['credit'] = round($balanceAmt, 2);
            $validated['balance_amt'] = 0;
            $validated['pay_mode'] = $validated['pay_mode'] ?? 'CREDIT';
        } else {
            $validated['balance_amt'] = round($balanceAmt, 2);
            $validated['credit'] = $validated['credit'] ?? 0;
        }

        // --- DEFAULT TIMINGS FOR HOURLY / DAY USE ---
        // Move timing logic up so it can be used for availability check
        $bookingType = strtoupper($validated['booking_type'] ?? '');
        $res = $reservationId ? \App\Models\Reservation::find($reservationId) : null;

        // --- STRICT ROOM RESERVED CHECK ---
        if ($res && $res->is_room_reserved) {
            // For 'ROOM RESERVED' reservations, check-in MUST be to the assigned room(s)
            $reservedRoomIds = \App\Models\RoomMaster::where('reservation_id', $res->id)
                ->where('status', 'ROOM RESERVED')
                ->pluck('room_id')->toArray();

            if (empty($reservedRoomIds)) {
                $reservedRoomIds = [$res->room_id];
            }

            if (!in_array($validated['room_id'], $reservedRoomIds)) {
                return response()->json([
                    'error' => "STOP! This is a strictly RESERVED Room (" . ($res->room_number ?? $res->room_id) . "). You cannot check-in to Room: " . ($validated['room_number'] ?? $validated['room_id'])
                ], 422);
            }
        }

        if ($request->missing('check_in_time') || empty($request->input('check_in_time'))) {
            if ($bookingType === 'DAYUSE') {
                $validated['check_in_time'] = '09:00:00';
            } else {
                $validated['check_in_time'] = ($res && $res->check_in_time) ? $res->check_in_time : date('H:i:s');
            }
        }

        // --- PREVENT OTHER CHECK-INS TO VIP RESERVED ROOM ---
        $vipOverlap = \App\Models\RoomMaster::where('room_id', $validated['room_id'])
            ->where('date', $validated['check_in_date'])
            ->where('status', 'ROOM RESERVED')
            ->whereNotNull('reservation_id')
            ->first();

        if ($vipOverlap && ($reservationId == null || $vipOverlap->reservation_id != $reservationId)) {
            $vipRes = \App\Models\Reservation::find($vipOverlap->reservation_id);
            return response()->json([
                'error' => "STOP! Room " . ($validated['room_number'] ?? $validated['room_id']) . " is STRICTLY RESERVED for VIP Guest: " . ($vipRes ? $vipRes->guest_name : 'Unknown') . ". You cannot check-in another guest."
            ], 422);
        }

        if ($request->missing('check_out_time') || empty($request->input('check_out_time'))) {
            if ($bookingType === 'DAYUSE') {
                $validated['check_out_time'] = '21:00:00';
            } elseif ($bookingType === '3 HOURS') {
                $validated['check_out_time'] = date('H:i:s', strtotime($validated['check_in_time'] . ' +3 hours'));
            } elseif ($bookingType === '6 HOURS') {
                $validated['check_out_time'] = date('H:i:s', strtotime($validated['check_in_time'] . ' +6 hours'));
            } else {
                $validated['check_out_time'] = ($res && $res->check_out_time) ? $res->check_out_time : '11:00:00';
            }
        }

        // --- AUTO-MOVE CONFLICTING RESERVATION ---
        // If the target room has a non-VIP reservation from a DIFFERENT reservation,
        // automatically move that reservation to the next available room.
        $calcStartDate = new \DateTime($validated['check_in_date']);
        $calcEndDate = new \DateTime($validated['check_out_date']);
        $interval = new \DateInterval('P1D');
        $endForLoop = (clone $calcEndDate)->modify('+1 day');
        $dateRange = new \DatePeriod($calcStartDate, $interval, $endForLoop);
        
        $conflictingReservationIds = [];
        
        foreach ($dateRange as $date) {
            $dateStr = $date->format('Y-m-d');
            $searchStart = '00:00:00';
            $searchEnd = '23:59:59';
            
            if ($validated['check_in_date'] === $validated['check_out_date']) {
                $searchStart = $validated['check_in_time'];
                $searchEnd = $validated['check_out_time'];
            } else {
                if ($dateStr === $validated['check_in_date']) $searchStart = $validated['check_in_time'];
                if ($dateStr === $validated['check_out_date']) $searchEnd = $validated['check_out_time'];
            }
            
            $overlaps = \App\Models\RoomMaster::where('room_id', $validated['room_id'])
                ->where('date', $dateStr)
                ->whereNotNull('reservation_id')
                ->when($reservationId, function ($q) use ($reservationId) {
                    $q->where('reservation_id', '!=', $reservationId);
                })
                ->whereRaw('(? < end_time) AND (start_time < ?)', [$searchStart, $searchEnd])
                ->pluck('reservation_id')->toArray();
                
            $conflictingReservationIds = array_merge($conflictingReservationIds, $overlaps);
        }
        
        $conflictingReservationIds = array_unique($conflictingReservationIds);

        // The room this booking gives up when the guest is checked in to a different room (the swap further
        // below frees its first still-reserved room). Only that room may take a moved reservation; the booking's
        // other rooms stay occupied.
        $swapOutRoomId = null;
        if ($reservationId) {
            $ownRoomIds = \App\Models\RoomMaster::where('reservation_id', $reservationId)->pluck('room_id')->unique()->values()->all();
            if (!in_array($validated['room_id'], $ownRoomIds)) {
                $ownStillReserved = \App\Models\RoomMaster::where('reservation_id', $reservationId)
                    ->whereIn('status', ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED'])
                    ->pluck('room_id')->unique()->values()->all();
                $swapOutRoomId = $ownStillReserved[0] ?? $ownRoomIds[0] ?? null;
            }
        }

        $unmovedConflicts = [];
        $conflictingReservations = [];
        foreach ($conflictingReservationIds as $cId) {
            $conflictingReservations[] = (object)['reservation_id' => $cId];
        }

        foreach ($conflictingReservations as $conflictRecord) {
            $conflictRes = \App\Models\Reservation::find($conflictRecord->reservation_id);
            if (!$conflictRes) continue;

            // Skip VIP ROOM RESERVED — already handled by the VIP block above
            if ($conflictRes->is_room_reserved) continue;

            // Skip if reservation is already done (checked-out, cancelled, no show)
            if (in_array(strtoupper($conflictRes->status), ['CHECKED-OUT', 'CANCELLED', 'NO SHOW'])) continue;

            // Skip a guest already shifted out of this room: they live in the new room, nothing to move
            if (\App\Models\RoomMaster::guestShiftedOut($validated['room_id'], $conflictRes->id)) continue;

            // Find the next available room for the conflicting reservation's dates
            $conflictCheckIn = $conflictRes->check_in_date instanceof \DateTimeInterface
                ? $conflictRes->check_in_date->format('Y-m-d') : $conflictRes->check_in_date;
            $conflictCheckOut = $conflictRes->check_out_date instanceof \DateTimeInterface
                ? $conflictRes->check_out_date->format('Y-m-d') : $conflictRes->check_out_date;
            $conflictStartTime = $conflictRes->check_in_time ?? '12:00:00';
            $conflictEndTime = $conflictRes->check_out_time ?? '11:00:00';

            $allRoomsForMove = \App\Models\Room::all()
                ->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
            $newRoom = null;

            $conflictResRoomIds = \App\Models\RoomMaster::where('reservation_id', $conflictRes->id)->pluck('room_id')->toArray();

            foreach ($allRoomsForMove as $candidateRoom) {
                // Skip the room being checked into
                if ($candidateRoom->id == $validated['room_id']) continue;
                
                // Skip rooms already assigned to this conflicting reservation (for multi-room reservations)
                if (in_array($candidateRoom->id, $conflictResRoomIds)) continue;

                $isRoomFree = (new RoomMasterController)->checkRoomAvailability(
                    $candidateRoom->id,
                    new \DateTime($conflictCheckIn),
                    new \DateTime($conflictCheckOut),
                    $conflictStartTime,
                    $conflictEndTime,
                    false,
                    $candidateRoom->id == $swapOutRoomId
                        ? array_filter([$conflictRes->id, $reservationId])
                        : [$conflictRes->id]
                );

                if ($isRoomFree) {
                    $newRoom = $candidateRoom;
                    break;
                }
            }

            if (!$newRoom) {
                // No room is free for its whole stay: free one by moving the short bookings that block it
                // to other free rooms (chain move); the room needing the fewest moves wins
                $plan = $this->planChainMove(
                    $conflictRes, $conflictCheckIn, $conflictCheckOut, $conflictStartTime, $conflictEndTime,
                    [$validated['room_id']], $swapOutRoomId, $reservationId
                );
                if (!$plan) {
                    $unmovedConflicts[] = $conflictRes; // the availability check below explains it
                    continue;
                }
                $mover = $request->user() ? $request->user()->name : 'unknown';
                foreach ($plan['moves'] as $mv) {
                    $this->moveReservationToRoom($mv['res'], $plan['room']->id, $plan['room']->room_number, $mv['to']);
                    $this->pendingMoveLogs[] = "CHAIN MOVE by {$mover}: {$mv['res']->guest_name} (reservation #{$mv['res']->id}, "
                        . \Carbon\Carbon::parse($mv['res']->check_in_date)->format('d-m-Y') . ' to ' . \Carbon\Carbon::parse($mv['res']->check_out_date)->format('d-m-Y')
                        . ") room {$plan['room']->room_number} -> {$mv['to']->room_number}, to free room {$plan['room']->room_number} for {$conflictRes->guest_name}";
                }
                $newRoom = $plan['room'];
                $this->pendingMoveLogs[] = "CHAIN MOVE by {$mover}: {$conflictRes->guest_name} (reservation #{$conflictRes->id}, "
                    . \Carbon\Carbon::parse($conflictCheckIn)->format('d-m-Y') . ' to ' . \Carbon\Carbon::parse($conflictCheckOut)->format('d-m-Y')
                    . ") room {$validated['room_number']} -> {$newRoom->room_number}, for the check-in of {$validated['check_in_guest_name']} to room {$validated['room_number']}";
            }

            // Move ALL RoomMaster records for this conflicting reservation from old room to new room
            \App\Models\RoomMaster::where('reservation_id', $conflictRes->id)
                ->where('room_id', $validated['room_id'])
                ->update([
                    'room_id' => $newRoom->id,
                    'room_number' => $newRoom->room_number,
                ]);

            // Update the Reservation record — handle multi-room reservations
            $oldRoomNumber = $validated['room_number'];
            $resRoomNumbers = array_map('trim', explode(',', $conflictRes->room_number));
            $resRoomNumbers = array_map(function ($rn) use ($oldRoomNumber, $newRoom) {
                return ($rn === $oldRoomNumber) ? $newRoom->room_number : $rn;
            }, $resRoomNumbers);

            $updateData = ['room_number' => implode(', ', $resRoomNumbers)];
            if ($conflictRes->room_id == $validated['room_id']) {
                $updateData['room_id'] = $newRoom->id;
            }
            $conflictRes->update($updateData);
        }

        // --- AVAILABILITY CHECK ---
        $checkInTimeForAvailability = $validated['check_in_time'];
        if ($validated['check_in_date'] === date('Y-m-d')) {
            // For today's check-in, we only care if the room is available from the actual check-in moment onwards
            // even if the scheduled reservation time was earlier.
            $currentTime = date('H:i:s');
            if ($currentTime > $checkInTimeForAvailability) {
                $checkInTimeForAvailability = $currentTime;
            }
        }

        $available = (new RoomMasterController)->checkRoomAvailability(
            $validated['room_id'],
            new \DateTime($validated['check_in_date']),
            new \DateTime($validated['check_out_date']),
            $checkInTimeForAvailability, // Use adjusted time for availability check
            $validated['check_out_time'],
            true,       // IS CHECK-IN
            $validated['reservation_id'] ?? null // IGNORE OWN RESERVATION
        );

        if (!$available) {
            if (!empty($unmovedConflicts)) {
                // say which reservation could not be moved and which rooms this guest can take instead
                $free = [];
                foreach (\App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE) as $r) {
                    if ($r->id == $validated['room_id']) continue;
                    if ((new RoomMasterController)->checkRoomAvailability(
                        $r->id, new \DateTime($validated['check_in_date']), new \DateTime($validated['check_out_date']),
                        $checkInTimeForAvailability, $validated['check_out_time'], true, $validated['reservation_id'] ?? null
                    )) {
                        $free[] = $r->room_number;
                    }
                }
                $parts = array_map(fn ($r) => $r->guest_name . ' ('
                    . \Carbon\Carbon::parse($r->check_in_date)->format('d-m-Y') . ' to '
                    . \Carbon\Carbon::parse($r->check_out_date)->format('d-m-Y') . ')', $unmovedConflicts);
                $msg = "Room {$validated['room_number']} is reserved for " . implode(', ', $parts)
                    . ' and no other room is free for all of those dates (even after moving other bookings), so that reservation cannot be moved. '
                    . ($free ? 'Rooms free for this guest\'s dates: ' . implode(', ', $free) . '.' : 'No other room is free for this guest\'s dates.');
                return response()->json(['error' => $msg, 'message' => $msg], 422);
            }
            return response()->json(['error' => 'Room is not available (MAINTENANCE or OCCUPIED)'], 422);
        }
        // -------------------------

        // Set default times and other fields automatically if not provided (preferring Reservation data if linked)
        $res = $reservationId ? \App\Models\Reservation::find($reservationId) : null;

        if ($res) {
            $validated['booking_guest_name'] = $validated['booking_guest_name'] ?? $res->guest_name;
            $validated['booking_phone_no'] = $validated['booking_phone_no'] ?? $res->phone_no;
            $validated['booking_id'] = $validated['booking_id'] ?? $res->booking_id;
            $validated['booking_type'] = $validated['booking_type'] ?? $res->booking_type;
            $validated['room_type'] = $validated['room_type'] ?? $res->room_type;
            $validated['ep_cp_plan'] = $validated['ep_cp_plan'] ?? $res->food_plan;
            $validated['company_name'] = $validated['company_name'] ?? $res->company_name;
            if (empty($validated['payment_status'])) {
                $validated['payment_status'] = $res->payment_status;
            }
        }



        // Only apply system defaults if still empty (not in request AND not in reservation)
        if (empty($validated['payment_status'])) {
            if ($isCredit) {
                $validated['payment_status'] = 'CREDIT-PENDING';
            } else {
                $validated['payment_status'] = ($validated['balance_amt'] <= 0) ? 'PAID' : 'PENDING';
            }
        }



        // --- PREVENT DUPLICATE CHECK-IN ---
        // Block if an active check-in already exists for this exact room/reservation 
        // to prevent duplicate records in CheckIn and RoomWiseLedger tables.
        if ($reservationId) {
            $existing = CheckIn::where('reservation_id', $reservationId)
                ->where('room_id', $validated['room_id'])
                ->where(function ($q) {
                    $q->where('status', 'LIKE', 'CHECK%IN%')
                        ->orWhere('status', 'IN PROGRESS');
                })
                ->first();
            if ($existing) {
                return response()->json(['error' => 'Room ' . $validated['room_number'] . ' is already checked-in for this reservation.'], 422);
            }
        }

        // Attach Guest Images
        $phoneNo = $validated['guest_phone_no'] ?? $validated['booking_phone_no'] ?? $request->phone_number ?? $request->guest_phone_no ?? null;
        $roomNo = $validated['room_number'] ?? null;
        $bookingId = $validated['booking_id'] ?? null;

        // Only THIS guest's upload is attached: same Check in Guest Ph No AND same room (the green tick on the
        // check-in page). Matching by room / booking alone picked up a previous guest's ID images.
        if (!empty($roomNo) && !empty($phoneNo)) {
            $guestImageRecord = \App\Models\GuestImage::where('phone_number', trim((string) $phoneNo))
                ->where('room_number', $roomNo)
                ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT'])
                ->latest('id')
                ->first();

            if (!$guestImageRecord && !empty($bookingId)) {
                $guestImageRecord = \App\Models\GuestImage::where('phone_number', trim((string) $phoneNo))
                    ->where('booking_id', $bookingId)
                    ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT'])
                    ->latest('id')
                    ->first();
            }

            if ($guestImageRecord) {
                $validated['guest_images'] = $guestImageRecord->images;
                $guestImageRecord->update([
                    'status' => 'Checked-In',
                    'room_number' => $validated['room_number'],
                    'guest_name' => $validated['check_in_guest_name'] ?? $validated['booking_guest_name'] ?? $guestImageRecord->guest_name,
                    'company_name' => $validated['company_name'] ?? $guestImageRecord->company_name,
                    'booking_id' => $validated['booking_id'] ?? $guestImageRecord->booking_id,
                ]);
                \App\Models\GuestImage::mergeDuplicates($guestImageRecord->booking_id, $guestImageRecord->room_number, $guestImageRecord->phone_number);
            }
        }

        // Save the actual user who performed this check-in
        $validated['tariff_by'] = \Illuminate\Support\Facades\Auth::user()
            ? \Illuminate\Support\Facades\Auth::user()->name
            : ($request->input('user_name') ?? 'FO');

        $checkIn = CheckIn::create($validated);


        // Link and sync all additional services and transactions created for this reservation to this Check-In ID and booking ID
        if ($checkIn->reservation_id) {
            // Only this room's services (or ones not linked to a stay yet). Re-pointing every service of a
            // multi-room booking to the room being saved moved room 306's early check-in charge onto 301's
            // check-in, and other rooms' ledgers showed it as their balance.
            \App\Models\GuestAdditionalService::where('reservation_id', $checkIn->reservation_id)
                ->where(function ($q) use ($checkIn) {
                    $q->whereNull('check_in_id')->orWhere('room_number', $checkIn->room_number);
                })
                ->update([
                    'check_in_id' => $checkIn->id
                ]);

            \App\Models\DayAmountTransaction::where('reservation_id', $checkIn->reservation_id)
                ->update([
                    'booking_id' => $checkIn->booking_id
                ]);
        }

        // Sync Additional Services if provided in request
        if ($request->has('additional_services')) {
            $services = $request->input('additional_services');
            if (is_array($services)) {
                foreach ($services as $service) {
                    \App\Models\GuestAdditionalService::create([
                        'check_in_id' => $checkIn->id,
                        'reservation_id' => $checkIn->reservation_id,
                        'room_number' => $checkIn->room_number,
                        'guest_name' => $checkIn->check_in_guest_name,
                        'phone_number' => $checkIn->guest_phone_no,
                        'check_in_guest_name' => $checkIn->check_in_guest_name,
                        'guest_phone_no' => $checkIn->guest_phone_no,
                        'company_name' => $checkIn->company_name,
                        'service_name' => $service['service_name'] ?? 'Other Service',
                        'no_of_days' => $service['no_of_days'] ?? 1,
                        'price_per_day' => $service['price_per_day'] ?? 0,
                        'total_charges' => $service['total_charges'] ?? 0,
                        'present_paid' => $service['present_paid'] ?? 0,
                        'remaining_balance' => $service['remaining_balance'] ?? ($service['total_charges'] ?? 0) - ($service['present_paid'] ?? 0),
                        'transaction_date' => $service['transaction_date'] ?? date('Y-m-d H:i:s'),
                        'payment_mode' => $service['payment_mode'] ?? 'CASH',
                        'payment_status' => $service['payment_status'] ?? (($service['remaining_balance'] ?? 0) > 0 ? 'PENDING' : 'PAID'),
                        'start_time' => $service['start_time'] ?? null,
                        'end_time' => $service['end_time'] ?? null,
                        'tariff_by' => $service['tariff_by'] ?? 'Admin',
                        'check_in_date' => $checkIn->check_in_date,
                        'check_out_date' => $checkIn->check_out_date,
                    ]);
                }
            }
        }

        $bankToUse = $this->resolveBank($validated, $request, null);

        // If they paid NEW advance at CheckIn, log it
        if ($newAdvancePaidAtCheckIn > 0) {
            $performingUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('tariff_by') ?: ($request->input('user_name') ?: ($checkIn->tariff_by ?: 'FO')));

            if ($reservationId) {
                \App\Models\Advance::create([
                    'reservation_id' => $reservationId,
                    'advance_amount' => $newAdvancePaidAtCheckIn,
                    'date' => date('Y-m-d'),
                    'time' => date('H:i:s'),
                    'pay_mode' => $validated['pay_mode'] ?? 'CASH',
                    'bank' => $bankToUse,
                    'user_name' => $performingUser,
                    'room_number' => $checkIn->room_number,
                    'guest_name' => $checkIn->check_in_guest_name,
                    'phone_no' => $checkIn->guest_phone_no,
                    'check_in_guest_name' => $checkIn->check_in_guest_name,
                    'guest_phone_no' => $checkIn->guest_phone_no,
                    'company_name' => $checkIn->company_name,
                    'booking_type' => $checkIn->booking_type,
                    'advance_type' => 'CHECKIN ADVANCE',
                ]);
            }

            // Sync with DayAmountTransaction Report
            $payMode = $validated['pay_mode'] ?? 'CASH';
            $userName = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : 'Admin';

            $transaction = \App\Models\DayAmountTransaction::create([
                'reservation_id'      => $reservationId,
                'booking_id'          => $checkIn->booking_id ?? null,
                'phone_number'        => $checkIn->guest_phone_no ?? null,
                'room_number'         => $checkIn->room_number ?? null,
                'company_name'        => $checkIn->company_name ?? null,
                'guest_name'          => $checkIn->check_in_guest_name ?? null,
                'check_in_guest_name' => $checkIn->check_in_guest_name ?? null,
                'guest_phone_no'      => $checkIn->guest_phone_no ?? null,
                'booking_type'        => $checkIn->booking_type ?? null,
                'room_type'           => $checkIn->room_type ?? null,
                'payment_type'        => 'CHECKIN ADVANCE',
                'user_name'           => $userName,
                'bank'                => $bankToUse,
                'date'                => date('Y-m-d'),
                'time'                => date('H:i:s'),
                'receipt_date'        => date('Y-m-d'),
                'adv_type'            => 'ADV',
                'old_amount'          => $newAdvancePaidAtCheckIn,
                'old_pay_mode'        => strtoupper($payMode),
                'cash'                => (strtoupper($payMode) === 'CASH')   ? $newAdvancePaidAtCheckIn : null,
                'upi'                 => (strtoupper($payMode) === 'UPI')    ? $newAdvancePaidAtCheckIn : null,
                'card'                => (strtoupper($payMode) === 'CARD')   ? $newAdvancePaidAtCheckIn : null,
                'credit'              => (strtoupper($payMode) === 'CREDIT') ? $newAdvancePaidAtCheckIn : null,
                'cheque'              => (strtoupper($payMode) === 'CHEQUE') ? $newAdvancePaidAtCheckIn : null,
            ]);

            $transaction->receipt_no = 'Rcp-' . str_pad($transaction->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($payMode) . ' ' . $newAdvancePaidAtCheckIn . '/-';
            $transaction->save();
        }

        // Update RoomMaster for the entire stay (not just one day)
        $roomTypeStr = strtoupper(($validated['room_type'] ?? '') . ' ' . ($validated['booking_type'] ?? '')); // AC / NON AC is saved in booking_type (labels swapped)
        $isNonAC = (strpos($roomTypeStr, 'NON AC') !== false);

        if ($bookingType === 'DAYUSE') {
            $newStatus = $isNonAC ? 'DAYUSE NON AC' : 'DAYUSE AC';
        } elseif ($bookingType === '3 HOURS') {
            $newStatus = $isNonAC ? '3 HOURS NON AC' : '3 HOURS AC';
        } elseif ($bookingType === '6 HOURS') {
            $newStatus = $isNonAC ? '6 HOURS NON AC' : '6 HOURS AC';
        } else {
            $newStatus = $isNonAC ? 'CHECK IN NON AC' : 'CHECK IN AC';
        }

        // 1. If linked to a reservation, handle room movement and status update
        if ($reservationId) {
            $reservation = Reservation::find($reservationId);
            if ($reservation) {
                $currentRoomId = $validated['room_id'];

                $reservedRoomIdsForThisRes = RoomMaster::where('reservation_id', $reservationId)
                    ->pluck('room_id')->unique()->toArray();

                if (in_array($currentRoomId, $reservedRoomIdsForThisRes)) {
                    // Normal check-in of a reserved room
                    RoomMaster::where('reservation_id', $reservation->id)
                        ->where('room_id', $currentRoomId)
                        ->update([
                            'status' => $newStatus,
                            'guest_name' => $validated['check_in_guest_name']
                        ]);
                } else {
                    // Swapping at check-in: Take the first available reserved room from this reservation and swap it to currentRoomId
                    // First, find all room IDs that are STILL reserved
                    $stillReserved = RoomMaster::where('reservation_id', $reservationId)
                        ->whereIn('status', ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED'])
                        ->pluck('room_id')->unique()->toArray();

                    $oldRoomToSwapOut = $stillReserved[0] ?? $reservedRoomIdsForThisRes[0] ?? null;
                    if ($oldRoomToSwapOut) {
                        $oldRoomRecord = RoomMaster::where('reservation_id', $reservation->id)
                            ->where('room_id', $oldRoomToSwapOut)
                            ->first();
                        $oldRoomNumber = $oldRoomRecord ? $oldRoomRecord->room_number : null;

                        RoomMaster::where('reservation_id', $reservation->id)
                            ->where('room_id', $oldRoomToSwapOut)
                            ->update([
                                'room_id' => $currentRoomId,
                                'room_number' => $validated['room_number'],
                                'status' => $newStatus,
                                'guest_name' => $validated['check_in_guest_name']
                            ]);

                        if ($oldRoomNumber && $oldRoomNumber !== $validated['room_number']) {
                            \App\Models\Advance::where('reservation_id', $reservation->id)
                                ->where('room_number', $oldRoomNumber)
                                ->update(['room_number' => $validated['room_number']]);

                            \App\Models\DayAmountTransaction::where('reservation_id', $reservation->id)
                                ->where('room_number', $oldRoomNumber)
                                ->update(['room_number' => $validated['room_number']]);
                        }
                    }
                }

                // Update Reservation status and data based on remaining reserved rooms
                $remainingReserved = RoomMaster::where('reservation_id', $reservation->id)
                    ->whereIn('status', ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED'])
                    ->orderBy('id', 'asc')
                    ->get();

                if ($remainingReserved->count() > 0) {
                    $pendingRoomNumbers = $remainingReserved->pluck('room_number')->unique()->toArray();
                    $pendingRoomIds = $remainingReserved->pluck('room_id')->unique()->toArray();
                    $newRoomsCount = count($pendingRoomIds);

                    // Re-calculate based on original per-room values
                    $amtPerRoom = $reservation->total_gross_amt / max(1, $reservation->no_of_rooms);
                    $newGross = $amtPerRoom * $newRoomsCount;

                    $advPerRoom = $reservation->advance_amt / max(1, $reservation->no_of_rooms);
                    $newAdvance = $advPerRoom * $newRoomsCount;

                    // Persons left on the reservation = persons still to come - the guests who just checked in
                    // (e.g. 6 booked, 2 + 1 checked in -> 3 left), at least one per remaining room
                    $remainingPersons = max($newRoomsCount, (int) $reservation->no_of_persons - (int) ($checkIn->no_of_guests ?? 0));

                    $reservation->update([
                        'status' => 'Confirmed',
                        'booking_id' => $checkIn->booking_id,
                        'room_number' => implode(', ', $pendingRoomNumbers),
                        'room_id' => $pendingRoomIds[0],
                        'no_of_rooms' => $newRoomsCount,
                        'no_of_persons' => $remainingPersons,
                        'total_gross_amt' => round($newGross, 2),
                        'advance_amt' => round($newAdvance, 2),
                        'balance_amt' => round($newGross - $newAdvance, 2)
                    ]);
                } else {
                    $reservation->update([
                        'status' => 'Checked-In',
                        'booking_id' => $checkIn->booking_id,
                        'room_id' => $checkIn->room_id,
                        'room_number' => $checkIn->room_number,
                        'total_gross_amt' => 0,
                        'advance_amt' => 0,
                        'balance_amt' => 0,
                        'no_of_rooms' => 0
                    ]);

                    // DO NOT blindly update all advances and transactions to the checked-in room!
                    // This ruins the history of advances paid for previously checked-in rooms on this reservation.
                    // The generic advances should stay generic (comma separated), and specific advances stay specific.
                }
            }
        }

        // 2. IMPORTANT: Ensure records exist in RoomMaster for the entire stay period
        // This handles both direct check-ins and room swaps for linked reservations
        $startDate = new \DateTime($validated['check_in_date']);
        $endDate = new \DateTime($validated['check_out_date']);
        $interval = new \DateInterval('P1D');
        // Increase end loop to include the check-out day specifically
        $endForLoop = (clone $endDate)->modify('+1 day');
        $dateRange = new \DatePeriod($startDate, $interval, $endForLoop);

        foreach ($dateRange as $date) {
            $dateStr = $date->format('Y-m-d');

            // Overwrite any existing entry for this room and date to ensure CHECK IN status appears
            // We search for EITHER this reservation OR an unlinked entry for this room/date
            RoomMaster::updateOrCreate(
                [
                    'room_id' => $validated['room_id'],
                    'date' => $dateStr,
                    'reservation_id' => $reservationId
                ],
                [
                    'room_number' => $validated['room_number'],
                    'status' => $newStatus,
                    'guest_name' => $validated['check_in_guest_name'],
                    'start_time' => ($dateStr === $validated['check_in_date']) ? $validated['check_in_time'] : '00:00:00',
                    'end_time' => ($dateStr === $validated['check_out_date']) ? $validated['check_out_time'] : '23:59:59',
                ]
            );

            // Also clean up any 'AVAILABLE' or 'RESERVED' entries for this room/date that might conflict
            RoomMaster::where('room_id', $validated['room_id'])
                ->where('date', $dateStr)
                ->where(function ($q) use ($reservationId) {
                    if ($reservationId) {
                        $q->where('reservation_id', '!=', $reservationId)
                            ->orWhereNull('reservation_id');
                    }
                })
                ->whereIn('status', ['AVAILABLE', 'Available', 'RESERVED ROOM', 'RESERVED', 'ROOM RESERVED', 'NOTREADY', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY'])
                // never another guest's reservation (it is moved to a free room before this check-in is saved)
                ->where(function ($q) {
                    $q->whereNull('reservation_id')->orWhereNotIn('status', ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED']);
                })
                ->delete();
        }

        // Sync to RoomWiseLedger
        \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);

        return $this->appendExtraData($checkIn);
    }

    /**
     * Another guest's reservation still waiting in this room during the stay (its RESERVED room-chart entries,
     * times overlapping) is moved to the first free room, the same way a check-in moves it. Saving / extending
     * a stay used to delete those entries instead: the reservation stayed in the Reservation List but vanished
     * from the dashboard (e.g. SWARAJ in room 206 when NAGANNA was extended). A checkout day ending 11:00 and an
     * arrival at 12:00 do not overlap, so a same-day turnover is left alone.
     * Returns the guests whose reservation could not be moved (strictly reserved room / no free room).
     */
    private function relocateReservationsInStay($roomId, $roomNumber, $inDate, $outDate, $inTime, $outTime, $ownReservationId, $releasedRoomId = null): array
    {
        $reservedStatuses = ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED'];
        $conflictIds = [];
        $period = new \DatePeriod(new \DateTime($inDate), new \DateInterval('P1D'), (new \DateTime($outDate))->modify('+1 day'));
        foreach ($period as $day) {
            $dateStr = $day->format('Y-m-d');
            $from = $dateStr === $inDate ? $inTime : '00:00:00';
            $to = $dateStr === $outDate ? $outTime : '23:59:59';
            $conflictIds = array_merge($conflictIds, RoomMaster::where('room_id', $roomId)
                ->where('date', $dateStr)
                ->whereNotNull('reservation_id')
                ->when($ownReservationId, fn ($q) => $q->where('reservation_id', '!=', $ownReservationId))
                ->whereIn('status', $reservedStatuses)
                ->whereRaw('(? < end_time) AND (start_time < ?)', [$from, $to])
                ->pluck('reservation_id')->all());
        }

        $notMoved = [];
        foreach (array_unique($conflictIds) as $resId) {
            $res = Reservation::find($resId);
            if (!$res || in_array(strtoupper((string) $res->status), ['CHECKED-OUT', 'CANCELLED', 'NO SHOW', 'DELETED'])) {
                continue;
            }
            if ($res->is_room_reserved) {
                $notMoved[] = $res->guest_name; // strictly reserved: must keep its room
                continue;
            }
            $resIn = \Carbon\Carbon::parse($res->check_in_date)->format('Y-m-d');
            $resOut = \Carbon\Carbon::parse($res->check_out_date)->format('Y-m-d');
            $resRoomIds = RoomMaster::where('reservation_id', $res->id)->pluck('room_id')->all();

            $newRoom = null;
            foreach (\App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE) as $candidate) {
                if ($candidate->id == $roomId || in_array($candidate->id, $resRoomIds)) {
                    continue;
                }
                if ((new RoomMasterController)->checkRoomAvailability(
                    $candidate->id, new \DateTime($resIn), new \DateTime($resOut),
                    $res->check_in_time ?? '12:00:00', $res->check_out_time ?? '11:00:00',
                    false,
                    // the own booking's rooms are occupied, except the room this stay is leaving
                    ($releasedRoomId && $candidate->id == $releasedRoomId) ? array_filter([$res->id, $ownReservationId]) : [$res->id]
                )) {
                    $newRoom = $candidate;
                    break;
                }
            }
            if (!$newRoom) {
                $notMoved[] = $res->guest_name;
                continue;
            }

            RoomMaster::where('reservation_id', $res->id)->where('room_id', $roomId)
                ->update(['room_id' => $newRoom->id, 'room_number' => $newRoom->room_number]);
            $roomNumbers = array_map(
                fn ($rn) => trim($rn) === (string) $roomNumber ? $newRoom->room_number : trim($rn),
                array_filter(explode(',', (string) $res->room_number))
            );
            $resUpdate = ['room_number' => implode(', ', $roomNumbers)];
            if ($res->room_id == $roomId) {
                $resUpdate['room_id'] = $newRoom->id;
            }
            $res->update($resUpdate);
        }
        return $notMoved;
    }

    /**
     * Chain move: no room is free for all the dates of $res (e.g. a 4-day booking), but a room may be free
     * except for short bookings on some of the days. For each room (room-number order) the other guests'
     * waiting reservations that block it during $res's stay are moved to other free rooms (further down the list
     * first) for their own dates; when all of them can go and nothing else blocks the room (checked-in guest,
     * maintenance, block), the room is freed for $res. The room needing the fewest moves wins, on a tie the
     * lowest room number. Returns ['room' => Room, 'moves' => [['res' => Reservation, 'to' => Room], ...]] or null.
     * Nothing is changed here; the caller applies the moves.
     */
    private function planChainMove(Reservation $res, $resIn, $resOut, $resInTime, $resOutTime, array $excludeRoomIds, $swapOutRoomId, $ownReservationId): ?array
    {
        $reservedStatuses = ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED'];
        $rooms = \App\Models\Room::all()->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $resRoomIds = RoomMaster::where('reservation_id', $res->id)->pluck('room_id')->unique()->all();
        $rmc = new RoomMasterController;
        $day = fn ($d) => \Carbon\Carbon::parse($d)->format('Y-m-d');
        $tm = fn ($t, $def) => $t ? \Carbon\Carbon::parse($t)->format('H:i:s') : $def;
        $resIn = $day($resIn);
        $resOut = $day($resOut);
        $resInTime = $tm($resInTime, '12:00:00');
        $resOutTime = $tm($resOutTime, '11:00:00');
        $best = null;

        foreach ($rooms as $idx => $room) {
            if (in_array($room->id, $excludeRoomIds) || in_array($room->id, $resRoomIds)) {
                continue;
            }
            // other guests' waiting reservations in this room during $res's stay
            $blockerIds = [];
            $period = new \DatePeriod(new \DateTime($resIn), new \DateInterval('P1D'), (new \DateTime($resOut))->modify('+1 day'));
            foreach ($period as $d) {
                $dateStr = $d->format('Y-m-d');
                $from = ($resIn === $resOut) ? $resInTime : ($dateStr === $resIn ? $resInTime : '00:00:00');
                $to = ($resIn === $resOut) ? $resOutTime : ($dateStr === $resOut ? $resOutTime : '23:59:59');
                $blockerIds = array_merge($blockerIds, RoomMaster::where('room_id', $room->id)
                    ->where('date', $dateStr)
                    ->whereNotNull('reservation_id')
                    ->whereNotIn('reservation_id', array_filter([$res->id, $ownReservationId]))
                    ->whereIn('status', $reservedStatuses)
                    ->whereRaw('(? < end_time) AND (start_time < ?)', [$from, $to])
                    ->pluck('reservation_id')->all());
            }
            $blockerIds = array_values(array_unique($blockerIds));
            if (!$blockerIds) {
                continue; // a room free for the whole stay was already looked for; this one is busy for another reason
            }
            if ($best && count($blockerIds) >= count($best['moves'])) {
                continue; // cannot beat the plan found already (same count: the lower room number stays)
            }
            // apart from those bookings the room must be free (no guest checked in, no maintenance / block)
            $ignore = array_merge([$res->id], $blockerIds);
            if ($ownReservationId && $room->id == $swapOutRoomId) {
                $ignore[] = $ownReservationId;
            }
            if (!$rmc->checkRoomAvailability($room->id, new \DateTime($resIn), new \DateTime($resOut), $resInTime, $resOutTime, false, $ignore)) {
                continue;
            }

            $moves = [];
            $claims = []; // rooms taken by the moves of this plan: [room_id, start, end]
            $ok = true;
            foreach ($blockerIds as $bId) {
                $b = Reservation::find($bId);
                if (!$b || !$this->canChainMove($b, $room->id, $ownReservationId)) {
                    $ok = false;
                    break;
                }
                $bIn = $day($b->check_in_date);
                $bOut = $day($b->check_out_date);
                $bInTime = $tm($b->check_in_time, '12:00:00');
                $bOutTime = $tm($b->check_out_time, '11:00:00');
                $bRoomIds = RoomMaster::where('reservation_id', $b->id)->pluck('room_id')->unique()->all();
                $target = null;
                // further down the list first, then the rooms above
                foreach ($rooms->slice($idx + 1)->concat($rooms->slice(0, $idx)) as $cand) {
                    if ($cand->id == $room->id || in_array($cand->id, $excludeRoomIds)
                        || in_array($cand->id, $bRoomIds) || in_array($cand->id, $resRoomIds)) {
                        continue;
                    }
                    $taken = false;
                    foreach ($claims as [$cRoom, $cStart, $cEnd]) {
                        if ($cRoom == $cand->id && "$bIn $bInTime" < $cEnd && $cStart < "$bOut $bOutTime") {
                            $taken = true;
                            break;
                        }
                    }
                    if ($taken) {
                        continue;
                    }
                    $ign = [$b->id];
                    if ($ownReservationId && $cand->id == $swapOutRoomId) {
                        $ign[] = $ownReservationId;
                    }
                    if ($rmc->checkRoomAvailability($cand->id, new \DateTime($bIn), new \DateTime($bOut), $bInTime, $bOutTime, false, $ign)) {
                        $target = $cand;
                        break;
                    }
                }
                if (!$target) {
                    $ok = false;
                    break;
                }
                $claims[] = [$target->id, "$bIn $bInTime", "$bOut $bOutTime"];
                $moves[] = ['res' => $b, 'to' => $target];
            }
            if ($ok) {
                $best = ['room' => $room, 'moves' => $moves];
            }
        }
        return $best;
    }

    /** a blocking reservation may be chain-moved only while it is still waiting and not strictly reserved / VIP */
    private function canChainMove(Reservation $b, $roomId, $ownReservationId): bool
    {
        if ($ownReservationId && $b->id == $ownReservationId) {
            return false; // the booking of the guest being checked in
        }
        if ($b->is_room_reserved) {
            return false; // VIP / strictly reserved
        }
        if (in_array(strtoupper((string) $b->status), ['CHECKED-IN', 'CHECKED-OUT', 'CANCELLED', 'NO SHOW', 'DELETED'])) {
            return false;
        }
        if (RoomMaster::where('reservation_id', $b->id)->where('room_id', $roomId)->where('status', 'ROOM RESERVED')->exists()) {
            return false;
        }
        // its guest already checked in to that room
        return !CheckIn::where('reservation_id', $b->id)->where('room_id', $roomId)->exists();
    }

    /** move a reservation's room-chart entries from one room to another and fix its room list */
    private function moveReservationToRoom(Reservation $res, $fromRoomId, $fromRoomNumber, $toRoom): void
    {
        RoomMaster::where('reservation_id', $res->id)->where('room_id', $fromRoomId)
            ->update(['room_id' => $toRoom->id, 'room_number' => $toRoom->room_number]);
        $roomNumbers = array_map(
            fn ($rn) => trim($rn) === (string) $fromRoomNumber ? $toRoom->room_number : trim($rn),
            array_filter(explode(',', (string) $res->room_number))
        );
        $update = ['room_number' => implode(', ', $roomNumbers)];
        if ($res->room_id == $fromRoomId) {
            $update['room_id'] = $toRoom->id;
        }
        $res->update($update);
    }

    private function appendExtraData(CheckIn $checkIn)
    {
        $services = \App\Models\GuestAdditionalService::where('check_in_id', $checkIn->id)
            ->when($checkIn->reservation_id, function ($q) use ($checkIn) {
                $q->orWhere(function ($sub) use ($checkIn) {
                    $sub->where('reservation_id', $checkIn->reservation_id)
                        ->where(function ($roomQ) use ($checkIn) {
                            $roomQ->whereNull('room_number')
                                ->orWhere('room_number', '')
                                ->orWhere('room_number', $checkIn->room_number);
                        });
                });
            })
            ->get();

        $extras = [
            'total_service_charges' => round($services->sum('total_charges'), 2),
            'total_service_paid' => round($services->sum('present_paid'), 2),
            'total_service_balance' => round($services->sum('remaining_balance'), 2),
            'services_list' => $services
        ];

        if ($checkIn->reservation_id) {
            $allRooms = \App\Models\RoomMaster::where('reservation_id', $checkIn->reservation_id)->pluck('room_number')->unique()->values()->toArray();
            $allCheckIns = \App\Models\CheckIn::where('reservation_id', $checkIn->reservation_id)->get();
            
            $checkedInRooms = $allCheckIns->filter(function($ci) {
                return in_array(strtoupper($ci->status), ['CHECKED-IN', 'PARTIALLY CHECKED-OUT']);
            })->pluck('room_number')->unique()->values()->toArray();

            $checkedOutRooms = $allCheckIns->filter(function($ci) {
                return strtoupper($ci->status) === 'CHECKED-OUT';
            })->pluck('room_number')->unique()->values()->toArray();

            $reservedRooms = array_values(array_diff($allRooms, $checkedInRooms, $checkedOutRooms));

            $extras['rooms_list'] = implode(', ', $allRooms);
            $extras['rooms_count'] = count($allRooms);
            $extras['reserved_rooms_list'] = implode(', ', $reservedRooms);
            $extras['reserved_rooms_count'] = count($reservedRooms);
            $extras['checked_in_rooms_list'] = implode(', ', $checkedInRooms);
            $extras['checked_in_rooms_count'] = count($checkedInRooms);
            $extras['checked_out_rooms_list'] = implode(', ', $checkedOutRooms);
            $extras['checked_out_rooms_count'] = count($checkedOutRooms);
        }

        // Sync latest Guest Images if available
        // Only uploads of THIS stay: same phone AND (same room or same booking), uploaded on/after its check-in day
        // (a phone-only match pulled in images of another booking / another guest)
        $phoneToSearch = $checkIn->guest_phone_no ?? $checkIn->booking_phone_no;
        if (!empty($phoneToSearch)) {
            $latestGuestImg = \App\Models\GuestImage::where('phone_number', trim((string) $phoneToSearch))
                ->where(function ($q) use ($checkIn) {
                    $q->where('room_number', $checkIn->room_number);
                    if (!empty($checkIn->booking_id)) $q->orWhere('booking_id', $checkIn->booking_id);
                })
                ->where('created_at', '>=', \Carbon\Carbon::parse($checkIn->created_at)->startOfDay())
                ->latest('id')->first();
            if ($latestGuestImg && !empty($latestGuestImg->images)) {
                $extras['guest_images'] = $latestGuestImg->images;
                if ($checkIn->guest_images !== $latestGuestImg->images) {
                    $checkIn->update(['guest_images' => $latestGuestImg->images]);
                }
            }
        }

        return response()->json(array_merge($checkIn->toArray(), $extras));
    }

    public function getExtraDataOnly(CheckIn $checkIn)
    {
        $services = \App\Models\GuestAdditionalService::where('check_in_id', $checkIn->id)
            ->when($checkIn->reservation_id, function ($q) use ($checkIn) {
                $q->orWhere(function ($sub) use ($checkIn) {
                    $sub->where('reservation_id', $checkIn->reservation_id)
                        ->where(function ($roomQ) use ($checkIn) {
                            $roomQ->whereNull('room_number')
                                ->orWhere('room_number', '')
                                ->orWhere('room_number', $checkIn->room_number);
                        });
                });
            })
            ->get();
        return [
            'total_service_charges' => round($services->sum('total_charges'), 2),
            'total_service_paid' => round($services->sum('present_paid'), 2),
            'total_service_balance' => round($services->sum('remaining_balance'), 2),
            'services_list' => $services
        ];
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        if (str_starts_with($id, 'RES-')) {
            $resId = str_replace('RES-', '', $id);
            $res = \App\Models\Reservation::find($resId);
            if (!$res) {
                return response()->json(['message' => 'Reservation not found'], 404);
            }
            
            $fakeCheckIn = [
                'id' => 'RES-' . $res->id,
                'reservation_id' => $res->id,
                'room_number' => $res->room_number,
                'check_in_guest_name' => $res->guest_name,
                'guest_phone_no' => $res->phone_no,
                'company_name' => $res->company_name,
                'booking_id' => $res->booking_id,
                'check_in_date' => $res->check_in_date,
                'check_out_date' => $res->check_out_date,
                'no_of_guests' => $res->no_of_persons,
                'room_type' => $res->room_type,
                'booking_type' => $res->booking_type,
                'ep_cp_plan' => $res->food_plan,
                'room_charges' => $res->no_of_nights > 0 ? round((float)$res->total_gross_amt / max(1, $res->no_of_nights), 2) : (float)$res->total_gross_amt,
                'no_of_nights' => $res->no_of_nights,
                'total_gross' => $res->total_gross_amt,
                'total_tax' => 0,
                'total_charges' => $res->total_gross_amt,
                'advance_amt' => $res->advance_amt,
                'balance_amt' => $res->balance_amt,
                'invoice_no' => $res->invoice_no,
                'print_bill' => !empty($res->invoice_no),
                'status' => 'NO SHOW',
                'created_at' => $res->created_at,
                'updated_at' => $res->updated_at,
                'total_service_charges' => 0,
                'total_service_paid' => 0,
                'total_service_balance' => 0,
                'services_list' => [],
            ];
            
            return response()->json($fakeCheckIn);
        }

        $checkIn = CheckIn::findOrFail($id);
        return $this->appendExtraData($checkIn);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        if (str_starts_with($id, 'RES-')) {
            $resId = str_replace('RES-', '', $id);
            $reservation = \App\Models\Reservation::findOrFail($resId);
            return response()->json(['message' => 'Cannot update NO SHOW reservation via Check-In form. Use Reservation form instead.', 'reservation' => $reservation], 422);
        }

        $checkIn = CheckIn::findOrFail($id);
        $validated = $request->validate([
            'booking_guest_name' => 'nullable|string',
            'booking_phone_no' => 'nullable|string',
            // Invoice Modification commission edits (sent only by that page; null = back to company master %)
            'inv_commission' => 'sometimes|nullable|numeric',
            'inv_comm_gst' => 'sometimes|nullable|numeric',
            'inv_tcs' => 'sometimes|nullable|numeric',
            'inv_tds' => 'sometimes|nullable|numeric',
            'check_in_guest_name' => 'sometimes|string',
            'guest_phone_no' => 'sometimes|string',
            'id_proof_no' => 'nullable|string',
            'id_proof_type' => 'nullable|string',
            'state' => 'nullable|string',
            'district_name' => 'nullable|string',
            'address' => 'nullable|string',
            'check_in_date' => 'nullable|date',
            'check_in_time' => 'nullable|string',
            'check_out_date' => 'nullable|date',
            'check_out_time' => 'nullable|string',
            'visiting_purpose' => 'nullable|string',
            'booking_type' => 'nullable|string',
            'room_type' => 'nullable|string',
            'room_charges' => 'nullable|numeric',
            'ep_cp_plan' => 'nullable|string',
            'company_name' => 'nullable|string',
            'booking_id' => 'nullable|string',
            'no_of_nights' => 'nullable|integer',
            'no_of_guests' => 'nullable|integer',
            'child' => 'nullable|integer',
            'citizenship' => 'nullable|string',
            'country_name' => 'nullable|string',
            'status' => 'nullable|string',
            'cust_gst_company' => 'nullable|string',
            'customer_gst_no' => 'nullable|string',
            'credit_company' => 'nullable|string',
            'total_gross' => 'nullable|numeric',
            'advance_amt' => 'nullable|numeric',
            'balance_amt' => 'nullable|numeric',
            'pay_mode' => 'nullable|string',
            'remarks' => 'nullable|string',
            'reference' => 'nullable|string',
            'is_credit' => 'nullable|boolean',
            'credit' => 'nullable|numeric',
            'payment_status' => 'nullable|string',
            'print_bill' => 'nullable|boolean',
            'bank' => 'nullable|string',
            'bank_name' => 'nullable|string',
            'account_name' => 'nullable|string',
            'original_check_in_date' => 'nullable|date',
            'original_check_out_date' => 'nullable|date',
            'original_check_in_time' => 'nullable|string',
            'original_check_out_time' => 'nullable|string',
            'breakfast_shifted_to_today' => 'nullable|boolean',
            'original_gross' => 'nullable|numeric',
            'hike_price' => 'nullable|numeric',
            'hike' => 'nullable|numeric',
            'low_price' => 'nullable|boolean',
            'low_price_approved' => 'nullable|boolean',
            'low_invest_admin' => 'nullable|boolean',
            'low_admin_true' => 'nullable|boolean',
            'low_price_changed_by' => 'nullable|string',
            'admin_user' => 'nullable|string',
            'admin_user_by' => 'nullable|string',
            'tariff_by' => 'nullable|string',
            'charges' => 'nullable|numeric',
            'total_charges' => 'nullable|numeric',
        ]);

        $oldCheckIn = clone $checkIn;

        // --- AUTO-SYNC ORIGINAL DATES ---
        // When check_in_date or check_out_date is changed, ALWAYS update original_ fields too
        if (isset($validated['check_in_date'])) {
            $validated['original_check_in_date'] = $validated['check_in_date'];
        }
        if (isset($validated['check_out_date'])) {
            $validated['original_check_out_date'] = $validated['check_out_date'];
        }

        // --- STRICT ROOM RESERVED CHECK ---
        if ($checkIn->reservation_id) {
            $res = \App\Models\Reservation::find($checkIn->reservation_id);
            if ($res && $res->is_room_reserved) {
                $requestedRoomId = $validated['room_id'] ?? $checkIn->room_id;

                $reservedRoomIds = \App\Models\RoomMaster::where('reservation_id', $res->id)
                    ->where('status', 'ROOM RESERVED')
                    ->pluck('room_id')->toArray();

                if (empty($reservedRoomIds)) {
                    $reservedRoomIds = [$res->room_id];
                }

                if (!in_array($requestedRoomId, $reservedRoomIds)) {
                    return response()->json([
                        'error' => "STOP! This is a strictly RESERVED Room (" . ($res->room_number ?? $res->room_id) . "). You cannot change to Room ID: " . $requestedRoomId
                    ], 422);
                }
            }
        }

        $requestedRoomId = $validated['room_id'] ?? $checkIn->room_id;
        if ($requestedRoomId != $checkIn->room_id) {
            $vipOverlap = \App\Models\RoomMaster::where('room_id', $requestedRoomId)
                ->where('date', $checkIn->check_in_date)
                ->where('status', 'ROOM RESERVED')
                ->whereNotNull('reservation_id')
                ->first();

            if ($vipOverlap && ($checkIn->reservation_id == null || $vipOverlap->reservation_id != $checkIn->reservation_id)) {
                $vipRes = \App\Models\Reservation::find($vipOverlap->reservation_id);
                return response()->json([
                    'error' => "STOP! Room " . ($validated['room_number'] ?? $requestedRoomId) . " is STRICTLY RESERVED for VIP Guest: " . ($vipRes ? $vipRes->guest_name : 'Unknown') . ". You cannot shift this check-in to it."
                ], 422);
            }
        }

        // Automatically calculate nights if dates are provided
        if (isset($validated['check_in_date']) || isset($validated['check_out_date'])) {
            $in = $validated['check_in_date'] ?? $checkIn->check_in_date;
            $out = $validated['check_out_date'] ?? $checkIn->check_out_date;
            $d1 = new \DateTime($in);
            $d2 = new \DateTime($out);
            $diff = $d1->diff($d2);
            $calculatedNights = max(1, $diff->days);
            if (!isset($validated['no_of_nights'])) {
                $validated['no_of_nights'] = $calculatedNights;
            }
        }

        $nights = $validated['no_of_nights'] ?? $checkIn->no_of_nights ?? 1;
        $nights = max(1, (int) $nights);

        $taxRecord = \App\Models\Tax::first();
        $taxPercentage = $taxRecord ? (float) $taxRecord->tax_value : 5;

        // --- 1. DETERMINE ORIGINAL GROSS ---
        $origGross = 0;
        if ($request->has('original_gross') && (float)$request->input('original_gross') > 0) {
            $origGross = (float)$request->input('original_gross');
        } elseif (!empty($checkIn->original_gross) && (float)$checkIn->original_gross > 0) {
            $origGross = (float)$checkIn->original_gross;
        } else {
            $origGross = (float)($checkIn->total_gross > 0 ? $checkIn->total_gross : 0);
        }

        // --- 2. DETERMINE ROOM CHARGES & GROSS AMOUNT ---
        $reqCharges = $request->input('room_charges') ?? $request->input('charges') ?? $request->input('total_charges') ?? $request->input('hike_tariff') ?? $request->input('hike_room_charge');
        $hasExplicitCharges = ($reqCharges !== null && $reqCharges !== '');
        $tariffFromRequest = true;

        if ($hasExplicitCharges) {
            // room_charges are per night WITHOUT tax (as stored at check-in), so gross = charges + tax.
            // Previously gross was set to charges * nights, dropping the tax and understating the balance.
            $roomCharges = (float)$reqCharges;
            $totalCharges = round($roomCharges * $nights, 2);
            $explicitTax = $request->input('total_tax') !== null
                ? (float)$request->input('total_tax')
                : round(($totalCharges * $taxPercentage) / 100, 2);
            $gross = ($request->has('total_gross') && (float)$request->input('total_gross') > 0)
                ? (float)$request->input('total_gross')
                : round($totalCharges + $explicitTax, 2);
        } elseif ($request->has('total_gross') && (float)$request->input('total_gross') > 0 && ((float)$request->input('total_gross') != $origGross || !$checkIn->low_price)) {
            $gross = (float)$request->input('total_gross');
            $totalCharges = $gross;
            $roomCharges = round($gross / $nights, 2);
        } else {
            $tariffFromRequest = false;
            $gross = (float)($checkIn->total_gross ?? 0);
            $totalCharges = (float)($checkIn->total_charges ?? $gross);
            $roomCharges = (float)($checkIn->room_charges ?? round($gross / $nights, 2));
        }

        if ($origGross <= 0) {
            $origGross = $gross;
        }

        // --- 3. DETERMINE HIKE PRICE ---
        $calculatedHike = max(0, round($origGross - $gross, 2));
        $hikePrice = $calculatedHike;
        if ($request->has('hike_price') && (float)$request->input('hike_price') > 0) {
            $hikePrice = (float)$request->input('hike_price');
        } elseif ($request->has('hike') && (float)$request->input('hike') > 0) {
            $hikePrice = (float)$request->input('hike');
        } elseif ($request->has('price_hike') && (float)$request->input('price_hike') > 0) {
            $hikePrice = (float)$request->input('price_hike');
        }

        // --- 4. LOW PRICE & APPROVED STATUS ---
        $isLowPrice = filter_var($request->input('low_price'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('low_price_approved'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('low_invest_admin'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('low_admin_true'), FILTER_VALIDATE_BOOLEAN)
            || ($hikePrice > 0)
            || ($gross < $origGross);

        // --- 5. ADMIN USER & TARIFF BY ---
        $currentUser = $request->user()?->name 
            ?? $request->header('X-User-Name') 
            ?? $request->input('low_price_changed_by') 
            ?? $request->input('admin_user_by') 
            ?? $request->input('admin_user') 
            ?? $request->input('tariff_by') 
            ?? $checkIn->tariff_by 
            ?? 'Admin';

        // --- 6. TAX CALCULATION ---
        // Keep the stored tax when no tariff was sent (e.g. settlement sync), otherwise a tax-inclusive
        // value like 71.43 gets recomputed as 75.00 and a false "Tariff(change)" entry is logged.
        if ($request->input('total_tax') !== null) {
            $totalTax = (float)$request->input('total_tax');
        } elseif (!$tariffFromRequest && $checkIn->total_tax !== null) {
            $totalTax = (float)$checkIn->total_tax;
        } elseif ($hasExplicitCharges) {
            $totalTax = $explicitTax;
        } else {
            $totalTax = round(($gross * $taxPercentage) / 100, 2);
        }

        $validated['original_gross'] = round($origGross, 2);
        $validated['total_gross'] = round($gross, 2);
        $validated['total_tax'] = round($totalTax, 2);
        $validated['total_charges'] = round($totalCharges, 2);
        $validated['room_charges'] = round($roomCharges, 2);
        $validated['hike_price'] = round($hikePrice, 2);
        $validated['low_price'] = $isLowPrice;
        $validated['low_price_approved'] = $isLowPrice;
        $validated['tariff_by'] = $currentUser;
        $validated['low_price_changed_by'] = $currentUser;

        // Field aliases fallback
        if ($request->has('guest_name') && !isset($validated['check_in_guest_name'])) {
            $validated['check_in_guest_name'] = $request->input('guest_name');
        }
        if ($request->has('phone_no') && !isset($validated['guest_phone_no'])) {
            $validated['guest_phone_no'] = $request->input('phone_no');
        }
        if ($request->has('room_no') && !isset($validated['room_number'])) {
            $validated['room_number'] = $request->input('room_no');
        }
        if ($request->has('food_plan') && !isset($validated['ep_cp_plan'])) {
            $validated['ep_cp_plan'] = $request->input('food_plan');
        }
        if ($request->has('guest_gst_no') && !isset($validated['customer_gst_no'])) {
            $validated['customer_gst_no'] = $request->input('guest_gst_no');
        }
        if ($request->has('guest_gst_company') && !isset($validated['cust_gst_company'])) {
            $validated['cust_gst_company'] = $request->input('guest_gst_company');
        }
        if ($request->has('remark') && !isset($validated['remarks'])) {
            $validated['remarks'] = $request->input('remark');
        }

        $advancePaid = $validated['advance_amt'] ?? $request->input('advance_amt') ?? $checkIn->advance_amt ?? 0;

        // RECALCULATE BALANCE
        $balanceAmt = ($gross - $advancePaid);
        $validated['advance_amt'] = round($advancePaid, 2);

        // --- CREDIT LOGIC ---
        $reqCreditCompany = $request->input('credit_company') ?? $validated['credit_company'] ?? null;
        if (!empty($reqCreditCompany)) {
            $validated['credit_company'] = $reqCreditCompany;
            $validated['is_credit'] = true;
            $validated['pay_mode'] = 'CREDIT';
        }

        $isCredit = $validated['is_credit'] ?? $request->input('is_credit') ?? $checkIn->is_credit ?? false;
        if ($isCredit) {
            $validated['credit'] = round($balanceAmt, 2);
            $validated['balance_amt'] = 0;
            $validated['pay_mode'] = $validated['pay_mode'] ?? $checkIn->pay_mode ?? 'CREDIT';
            // Mark credit bookings as PENDING payment from the company
            if (empty($validated['payment_status']) && empty($checkIn->payment_status)) {
                $validated['payment_status'] = 'CREDIT-PENDING';
            }
        } else {
            $validated['balance_amt'] = round($balanceAmt, 2);
            $validated['credit'] = $validated['credit'] ?? $checkIn->credit ?? 0;
            if (empty($validated['payment_status']) && empty($checkIn->payment_status)) {
                $validated['payment_status'] = ($validated['balance_amt'] <= 0) ? 'PAID' : 'PENDING';
            }
        }

        $currentUser = $request->user() ? $request->user()->name : null;
        if ($currentUser) {
            $validated['tariff_by'] = $currentUser;
        }

        // Another guest's waiting reservation in this room during the (new) stay dates is moved to a free room
        // first; when it cannot be moved, nothing is saved (its room-chart entries used to be deleted silently)
        if (!in_array(strtoupper((string) $checkIn->status), ['CHECKED-OUT', 'CHECKED_OUT'])) {
            $toTime = fn ($t, $default) => $t ? \Carbon\Carbon::parse($t)->format('H:i:s') : $default;
            $stayRoomNumber = $validated['room_number'] ?? $checkIn->room_number;
            $notMoved = $this->relocateReservationsInStay(
                $validated['room_id'] ?? $checkIn->room_id,
                $stayRoomNumber,
                \Carbon\Carbon::parse($validated['check_in_date'] ?? $checkIn->check_in_date)->format('Y-m-d'),
                \Carbon\Carbon::parse($validated['check_out_date'] ?? $checkIn->check_out_date)->format('Y-m-d'),
                $toTime($validated['check_in_time'] ?? $checkIn->check_in_time, '12:00:00'),
                $toTime($validated['check_out_time'] ?? $checkIn->check_out_time, '11:00:00'),
                $checkIn->reservation_id,
                // the room this stay is leaving, only when the room is changing
                (($validated['room_id'] ?? $checkIn->room_id) != $checkIn->room_id) ? $checkIn->room_id : null
            );
            if (!empty($notMoved)) {
                $names = implode(', ', array_unique($notMoved));
                return response()->json([
                    'error' => "Room {$stayRoomNumber} is reserved for {$names} on these dates and no free room was found to move that reservation. Move or cancel the reservation first.",
                    'message' => "Room {$stayRoomNumber} is reserved for {$names} on these dates and no free room was found to move that reservation. Move or cancel the reservation first.",
                ], 422);
            }
        }

        $checkIn->update($validated);
        $checkIn->refresh(); // Ensure we have the latest data for sync

        // Sync GuestImage metadata FOR THIS ROOM ONLY
        $guestPhone = $checkIn->guest_phone_no ?? $checkIn->booking_phone_no;
        $checkInRoom = $checkIn->room_number;
        $checkInBooking = $checkIn->booking_id;

        if (!empty($checkInRoom) || !empty($checkInBooking)) {
            \App\Models\GuestImage::whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT'])
                ->where(function($q) use ($checkInRoom, $checkInBooking) {
                    if (!empty($checkInRoom)) {
                        $q->where('room_number', $checkInRoom);
                    }
                    if (!empty($checkInBooking)) {
                        $q->orWhere('booking_id', $checkInBooking);
                    }
                })
                ->update([
                    'guest_name'   => $checkIn->check_in_guest_name ?? $checkIn->booking_guest_name,
                    'company_name' => $checkIn->company_name,
                    'booking_id'   => $checkIn->booking_id,
                    'room_number'  => $checkIn->room_number,
                    'status'       => 'Checked-In',
                ]);
            // the sync above can leave two uploads of this booking on the same room: keep one
            if (!empty($guestPhone)) {
                \App\Models\GuestImage::mergeDuplicates($checkIn->booking_id, $checkIn->room_number, $guestPhone);
            }
        }

        // Log Print Bill Yes / Print Bill No / Check In Update / Continue in DayAmountTransaction for User Activity Report
        $newPrintBill = array_key_exists('print_bill', $validated) ? filter_var($validated['print_bill'], FILTER_VALIDATE_BOOLEAN) : ($request->has('print_bill') ? filter_var($request->input('print_bill'), FILTER_VALIDATE_BOOLEAN) : null);
        $oldPrintBill = filter_var($oldCheckIn->print_bill, FILTER_VALIDATE_BOOLEAN);
        $isPrintBillChanged = ($newPrintBill !== null && $oldPrintBill !== $newPrintBill);

        $exemptedEditFields = [
            'check_in_guest_name',
            'guest_phone_no',
            'booking_phone_no',
            'cust_gst_company',
            'customer_gst_no',
            'credit_company',
            'is_credit',
            'pay_mode',
            'credit',
            'balance_amt',
            'payment_status',
            'guest_gst_company_name',
            'guest_gst_no',
            'print_bill',
            'check_out_time',
            'check_in_time',
            'original_check_in_date',
            'original_check_out_date',
            'original_check_in_time',
            'original_check_out_time',
            // Recomputed/stamped by this method on every call (e.g. settlement sync) - not user edits.
            // Tariff changes are detected separately via $isTariffChanged below.
            'tariff_by',
            'low_price_changed_by',
            'original_gross',
            'hike_price',
            'low_price',
            'low_price_approved',
            'total_gross',
            'total_tax',
            'total_charges',
            'room_charges',
            'advance_amt',
        ];

        $oldCheckOutTime = trim((string)($oldCheckIn->check_out_time ?? ''));
        $newCheckOutTime = trim((string)($validated['check_out_time'] ?? $request->input('check_out_time') ?? $oldCheckOutTime));
        $isCheckoutTimeChanged = ($newCheckOutTime !== '' && $oldCheckOutTime !== '' && $oldCheckOutTime !== $newCheckOutTime);

        $isNameChanged = isset($validated['check_in_guest_name']) && trim((string)$oldCheckIn->check_in_guest_name) !== trim((string)$validated['check_in_guest_name']);
        $oldPhone = trim((string)($oldCheckIn->guest_phone_no ?? $oldCheckIn->booking_phone_no ?? ''));
        $newPhone = trim((string)($validated['guest_phone_no'] ?? $validated['booking_phone_no'] ?? ''));
        $isPhoneChanged = ($newPhone !== '' && $oldPhone !== $newPhone);

        $hasNonExemptedEdit = false;
        foreach ($validated as $key => $newValue) {
            if (in_array($key, $exemptedEditFields)) {
                continue;
            }
            $oldValue = $oldCheckIn->{$key} ?? null;
            if (is_numeric($oldValue) && is_numeric($newValue)) {
                if (round((float)$oldValue, 2) !== round((float)$newValue, 2)) {
                    $hasNonExemptedEdit = true;
                    break;
                }
            } elseif (is_bool($oldValue) || is_bool($newValue)) {
                if ((bool)$oldValue !== (bool)$newValue) {
                    $hasNonExemptedEdit = true;
                    break;
                }
            } else {
                if (trim((string)$oldValue) !== trim((string)$newValue)) {
                    $hasNonExemptedEdit = true;
                    break;
                }
            }
        }

        $oldGstCompany = trim((string)($oldCheckIn->guest_gst_company_name ?? $oldCheckIn->cust_gst_company ?? ''));
        $newGstCompany = trim((string)($validated['guest_gst_company_name'] ?? $validated['cust_gst_company'] ?? $request->input('guest_gst_company_name') ?? $request->input('cust_gst_company') ?? $oldGstCompany));
        $isGstCompanyChanged = ($newGstCompany !== $oldGstCompany);

        $oldGstNo = trim((string)($oldCheckIn->guest_gst_no ?? $oldCheckIn->customer_gst_no ?? ''));
        $newGstNo = trim((string)($validated['guest_gst_no'] ?? $validated['customer_gst_no'] ?? $request->input('guest_gst_no') ?? $request->input('customer_gst_no') ?? $oldGstNo));
        $isGstNoChanged = ($newGstNo !== $oldGstNo);

        $foodPlanVal = strtoupper(trim((string)($validated['ep_cp_plan'] ?? $checkIn->ep_cp_plan ?? '')));
        $oldShifted = filter_var($oldCheckIn->breakfast_shifted_to_today, FILTER_VALIDATE_BOOLEAN) || $oldCheckIn->breakfast_shifted_to_today == 1 || strtoupper((string)$oldCheckIn->breakfast_shifted_to_today) === 'YES';
        $reqShifted = $request->has('breakfast_shifted_to_today') ? (filter_var($request->input('breakfast_shifted_to_today'), FILTER_VALIDATE_BOOLEAN) || $request->input('breakfast_shifted_to_today') == 1 || strtoupper((string)$request->input('breakfast_shifted_to_today')) === 'YES') : false;
        $isCpToday = ($foodPlanVal === 'CP') && $reqShifted && !$oldShifted;

        // Stay dates / nights changed (extend or shorten): this is a "Check In Update", not a tariff change,
        // even though the gross changes with the number of nights. Tariff(change) = per-night rate changed.
        $normDate = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('Y-m-d') : null;
        $isStayDatesChanged =
            (isset($validated['check_in_date']) && $normDate($validated['check_in_date']) !== $normDate($oldCheckIn->check_in_date))
            || (isset($validated['check_out_date']) && $normDate($validated['check_out_date']) !== $normDate($oldCheckIn->check_out_date))
            || (isset($validated['no_of_nights']) && (int) $validated['no_of_nights'] !== (int) $oldCheckIn->no_of_nights);
        $isRateChanged = isset($validated['room_charges']) && $oldCheckIn->room_charges !== null
            && round((float) $validated['room_charges'], 2) !== round((float) $oldCheckIn->room_charges, 2);

        $isTariffChanged = false;
        $tariffFields = ['total_gross', 'room_charges', 'total_tax', 'total_charges', 'no_of_nights', 'room_rate'];
        foreach ($tariffFields as $tField) {
            $oldVal = $oldCheckIn->{$tField} ?? null;
            $newVal = $validated[$tField] ?? $request->input($tField) ?? null;
            if ($newVal !== null && $oldVal !== null) {
                if (is_numeric($oldVal) && is_numeric($newVal)) {
                    if (round((float)$oldVal, 2) !== round((float)$newVal, 2)) {
                        $isTariffChanged = true;
                        break;
                    }
                }
            }
        }

        if ($isCpToday || $isCheckoutTimeChanged || $hasNonExemptedEdit || $isNameChanged || $isPhoneChanged || $isGstCompanyChanged || $isGstNoChanged || $isPrintBillChanged || $isTariffChanged) {
            $performingUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('tariff_by') ?: ($checkIn->tariff_by ?: 'ADMIN'));

            $isCheckInCredit = (bool)($checkIn->is_credit) || strtoupper($checkIn->pay_mode ?? '') === 'CREDIT' || ((float)($checkIn->credit ?? 0)) > 0;

            $updateStatusType = null;
            if ($isCpToday) {
                $updateStatusType = 'BREAKFAST (TODAY)';
            } elseif ($isCheckoutTimeChanged) {
                $updateStatusType = 'CH-OUT (TIME UPDATE)';
            } elseif ($isGstCompanyChanged || $isGstNoChanged) {
                $updateStatusType = 'Guest (GST No & Company Name)';
            } elseif ($isStayDatesChanged && !$isRateChanged) {
                // Stay extended (later check-out date) = "Check In Continue"; any other date change = update
                $isStayExtended = isset($validated['check_out_date']) && $oldCheckIn->check_out_date
                    && $normDate($validated['check_out_date']) > $normDate($oldCheckIn->check_out_date);
                $updateStatusType = $isStayExtended ? 'CHECK IN CONTINUE' : 'CHECK IN UPDATE';
            } elseif ($isTariffChanged) {
                $updateStatusType = 'Tariff(change)';
            } elseif ($hasNonExemptedEdit) {
                $updateStatusType = 'CHECK IN (EDIT)';
            } elseif ($isNameChanged) {
                $updateStatusType = 'CHECK IN (NAME EDIT)';
            } elseif ($isPhoneChanged) {
                $updateStatusType = 'CHECK IN (PHONE EDIT)';
            } elseif ($isPrintBillChanged) {
                $updateStatusType = $newPrintBill ? 'Print Bill Yes' : 'Print Bill No';
            }

            if ($updateStatusType) {
                \App\Models\DayAmountTransaction::create([
                    'reservation_id'      => $checkIn->reservation_id,
                    'booking_id'          => $checkIn->booking_id,
                    'phone_number'        => $checkIn->guest_phone_no ?? $checkIn->booking_phone_no,
                    'room_number'         => $checkIn->room_number,
                    'company_name'        => $checkIn->company_name,
                    'guest_name'          => $checkIn->booking_guest_name ?? $checkIn->check_in_guest_name,
                    'check_in_guest_name' => $checkIn->check_in_guest_name,
                    'guest_phone_no'      => $checkIn->guest_phone_no ?? $checkIn->booking_phone_no,
                    'booking_type'        => $checkIn->booking_type,
                    'room_type'           => $checkIn->room_type,
                    'payment_type'        => $updateStatusType,
                    'user_name'           => $performingUser,
                    'tariff_by'           => $performingUser,
                    'date'                => date('Y-m-d'),
                    'time'                => date('H:i:s'),
                    'receipt_date'        => date('Y-m-d'),
                    // A Continue is a kind of Check In Update: keep adv_type CHECK IN UPDATE so every report that
                    // treats updates as audit rows (no money) handles it the same way
                    'adv_type'            => $updateStatusType === 'CHECK IN CONTINUE' ? 'CHECK IN UPDATE' : $updateStatusType,
                    'total_gross'         => $checkIn->total_gross ?? 0,
                    'old_amount'          => $checkIn->total_gross ?? 0,
                    'cash'                => 0,
                    'upi'                 => 0,
                    'card'                => 0,
                    'bank'                => 0,
                    // Audit row: never carries money (the credit lives on the check-in / checkout credit rows)
                    'credit'              => 0,
                    'old_pay_mode'        => null,
                ]);
            }

            if ($isNameChanged || $isPhoneChanged) {
                $txUpdateData = [];
                if ($isNameChanged) {
                    $txUpdateData['check_in_guest_name'] = $validated['check_in_guest_name'];
                    $txUpdateData['guest_name'] = $validated['check_in_guest_name'];
                }
                if ($isPhoneChanged) {
                    $txUpdateData['guest_phone_no'] = $newPhone;
                    $txUpdateData['phone_number'] = $newPhone;
                }

                if (!empty($txUpdateData)) {
                    \App\Models\DayAmountTransaction::where(function ($q) use ($checkIn) {
                        if (!empty($checkIn->booking_id)) {
                            $q->orWhere('booking_id', $checkIn->booking_id);
                        }
                        if (!empty($checkIn->reservation_id)) {
                            $q->orWhere('reservation_id', $checkIn->reservation_id);
                        }
                        if (!empty($checkIn->room_number)) {
                            $q->orWhere('room_number', (string)$checkIn->room_number);
                        }
                    })->update($txUpdateData);
                }

                // A name correction (RAMESH -> RAMESH ALLA) also replaces the old name where this stay still holds it:
                // booking guest name, reservation, advances. Only exact matches of the old name change, so a
                // different booking guest (e.g. a company contact) keeps their own name.
                $oldName = trim((string) $oldCheckIn->check_in_guest_name);
                $newName = trim((string) $validated['check_in_guest_name']);
                if ($isNameChanged && $oldName !== '' && $newName !== '') {
                    $sameName = fn ($q, $col) => $q->whereRaw("UPPER(TRIM({$col})) = ?", [strtoupper($oldName)]);
                    if (strtoupper(trim((string) $checkIn->booking_guest_name)) === strtoupper($oldName)) {
                        CheckIn::where('id', $checkIn->id)->update(['booking_guest_name' => $newName]);
                    }
                    if ($checkIn->reservation_id) {
                        $sameName(Reservation::where('id', $checkIn->reservation_id), 'guest_name')->update(['guest_name' => $newName]);
                        foreach (['guest_name', 'check_in_guest_name'] as $col) {
                            $sameName(\App\Models\Advance::where('reservation_id', $checkIn->reservation_id), $col)->update([$col => $newName]);
                        }
                    }
                }
            }
        }

        // STAY EXTENSION transactions are non-monetary events and excluded from Day Amount Transactions report.

        // SYNC DATES TO ADDITIONAL SERVICES
        \App\Models\GuestAdditionalService::where('check_in_id', $checkIn->id)->update([
            'check_in_date' => $checkIn->check_in_date,
            'check_out_date' => $checkIn->check_out_date,
        ]);

        // Sync existing additional services and transactions if this check-in is linked to a reservation
        if ($checkIn->reservation_id) {
            // Only this room's services (or ones not linked to a stay yet). Re-pointing every service of a
            // multi-room booking to the room being saved moved room 306's early check-in charge onto 301's
            // check-in, and other rooms' ledgers showed it as their balance.
            \App\Models\GuestAdditionalService::where('reservation_id', $checkIn->reservation_id)
                ->where(function ($q) use ($checkIn) {
                    $q->whereNull('check_in_id')->orWhere('room_number', $checkIn->room_number);
                })
                ->update([
                    'check_in_id' => $checkIn->id
                ]);

            \App\Models\DayAmountTransaction::where('reservation_id', $checkIn->reservation_id)
                ->update([
                    'booking_id' => $checkIn->booking_id
                ]);

            $res = \App\Models\Reservation::find($checkIn->reservation_id);
            if ($res) {
                $res->update(['booking_id' => $checkIn->booking_id]);
            }
        }

        // Sync Additional Services if provided
        if ($request->has('additional_services')) {
            $services = $request->input('additional_services');
            if (is_array($services)) {
                foreach ($services as $service) {
                    \App\Models\GuestAdditionalService::create([
                        'check_in_id' => $checkIn->id,
                        'reservation_id' => $checkIn->reservation_id,
                        'room_number' => $checkIn->room_number,
                        'guest_name' => $checkIn->check_in_guest_name,
                        'phone_number' => $checkIn->guest_phone_no,
                        'company_name' => $checkIn->company_name,
                        'service_name' => $service['service_name'] ?? 'Other Service',
                        'no_of_days' => $service['no_of_days'] ?? 1,
                        'price_per_day' => $service['price_per_day'] ?? 0,
                        'total_charges' => $service['total_charges'] ?? 0,
                        'present_paid' => $service['present_paid'] ?? 0,
                        'remaining_balance' => $service['remaining_balance'] ?? ($service['total_charges'] ?? 0) - ($service['present_paid'] ?? 0),
                        'transaction_date' => $service['transaction_date'] ?? date('Y-m-d H:i:s'),
                        'payment_mode' => $service['payment_mode'] ?? 'CASH',
                        'payment_status' => $service['payment_status'] ?? (($service['remaining_balance'] ?? 0) > 0 ? 'PENDING' : 'PAID'),
                        'start_time' => $service['start_time'] ?? null,
                        'end_time' => $service['end_time'] ?? null,
                        'tariff_by' => $service['tariff_by'] ?? 'Admin',
                        'check_in_date' => $checkIn->check_in_date,
                        'check_out_date' => $checkIn->check_out_date,
                    ]);
                }
            }
        }

        // Determine the account name (bank) to use
        $bankToUse = $this->resolveBank($validated, $request, $checkIn->bank);
        if (empty($bankToUse)) {
            $companyName = $checkIn->company_name;
            if ($companyName) {
                $company = \App\Models\Company::whereRaw('LOWER(company_name) = ?', [strtolower(trim($companyName))])->first();
                if ($company && $company->account_name) {
                    $bankToUse = $company->account_name;
                    $checkIn->update(['bank' => $bankToUse]);
                }
            }
        }

        // Record any NEW advance amount added during this update
        $newAdvanceAdded = $advancePaid - ($oldCheckIn->advance_amt ?? 0);
        if ($newAdvanceAdded > 0) {
            $performingUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('tariff_by') ?: ($request->input('user_name') ?: ($checkIn->tariff_by ?: 'FO')));

            if ($checkIn->reservation_id) {
                \App\Models\Advance::create([
                    'reservation_id' => $checkIn->reservation_id,
                    'advance_amount' => $newAdvanceAdded,
                    'date' => date('Y-m-d'),
                    'time' => date('H:i:s'),
                    'pay_mode' => $validated['pay_mode'] ?? $checkIn->pay_mode ?? 'CASH',
                    'bank' => $bankToUse,
                    'user_name' => $performingUser,
                    'room_number' => $checkIn->room_number,
                    'guest_name' => $checkIn->check_in_guest_name,
                    'phone_no' => $checkIn->guest_phone_no,
                    'check_in_guest_name' => $checkIn->check_in_guest_name,
                    'guest_phone_no' => $checkIn->guest_phone_no,
                    'company_name' => $checkIn->company_name,
                    'booking_type' => $checkIn->booking_type,
                    'advance_type' => 'CHECKIN ADVANCE',
                ]);
            }

            // Sync with DayAmountTransaction Report
            $payMode = $validated['pay_mode'] ?? $checkIn->pay_mode ?? 'CASH';
            $userName = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : 'Admin';

            $transaction = \App\Models\DayAmountTransaction::create([
                'reservation_id'      => $checkIn->reservation_id,
                'booking_id'          => $checkIn->booking_id ?? null,
                'phone_number'        => $checkIn->guest_phone_no ?? null,
                'room_number'         => $checkIn->room_number ?? null,
                'company_name'        => $checkIn->company_name ?? null,
                'guest_name'          => $checkIn->check_in_guest_name ?? null,
                'check_in_guest_name' => $checkIn->check_in_guest_name ?? null,
                'guest_phone_no'      => $checkIn->guest_phone_no ?? null,
                'booking_type'        => $checkIn->booking_type ?? null,
                'room_type'           => $checkIn->room_type ?? null,
                'payment_type'        => 'CHECKIN ADVANCE',
                'user_name'           => $userName,
                'bank'                => $bankToUse,
                'date'                => date('Y-m-d'),
                'time'                => date('H:i:s'),
                'receipt_date'        => date('Y-m-d'),
                'adv_type'            => 'ADV',
                'old_amount'          => $newAdvanceAdded,
                'old_pay_mode'        => strtoupper($payMode),
                'cash'                => (strtoupper($payMode) === 'CASH')   ? $newAdvanceAdded : null,
                'upi'                 => (strtoupper($payMode) === 'UPI')    ? $newAdvanceAdded : null,
                'card'                => (strtoupper($payMode) === 'CARD')   ? $newAdvanceAdded : null,
                'credit'              => (strtoupper($payMode) === 'CREDIT') ? $newAdvanceAdded : null,
                'cheque'              => (strtoupper($payMode) === 'CHEQUE') ? $newAdvanceAdded : null,
            ]);

            $transaction->receipt_no = 'Rcp-' . str_pad($transaction->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($payMode) . ' ' . $newAdvanceAdded . '/-';
            $transaction->save();
        }

        // SYNC ROOM MASTER
        $reservationId = $checkIn->reservation_id;
        $roomTypeStr = strtoupper(($checkIn->room_type ?? '') . ' ' . ($checkIn->booking_type ?? '')); // AC / NON AC is saved in booking_type (labels swapped)
        $isNonAC = (strpos($roomTypeStr, 'NON AC') !== false);
        $bookingType = strtoupper($checkIn->booking_type ?? '');

        if ($bookingType === 'DAYUSE') {
            $newStatus = $isNonAC ? 'DAYUSE NON AC' : 'DAYUSE AC';
        } elseif ($bookingType === '3 HOURS') {
            $newStatus = $isNonAC ? '3 HOURS NON AC' : '3 HOURS AC';
        } elseif ($bookingType === '6 HOURS') {
            $newStatus = $isNonAC ? '6 HOURS NON AC' : '6 HOURS AC';
        } else {
            $newStatus = $isNonAC ? 'CHECK IN NON AC' : 'CHECK IN AC';
        }

        // 1. Clear old RoomMaster logic for dates outside the new range
        if ($reservationId) {
            RoomMaster::where('reservation_id', $reservationId)
                ->where('room_id', $checkIn->room_id)
                ->where(function ($q) use ($checkIn) {
                    $q->where('date', '<', $checkIn->check_in_date)
                        ->orWhere('date', '>', $checkIn->check_out_date);
                })
                ->delete();
        } else {
            RoomMaster::where('room_id', $checkIn->room_id)
                ->whereNull('reservation_id')
                ->where('guest_name', $oldCheckIn->check_in_guest_name)
                ->where(function ($q) use ($checkIn) {
                    $q->where('date', '<', $checkIn->check_in_date)
                        ->orWhere('date', '>', $checkIn->check_out_date);
                })
                ->delete();
        }

        // 2. Ensure records exist and are correct for the NEW stay range
        $startDate = new \DateTime($checkIn->check_in_date);
        $endDate = new \DateTime($checkIn->check_out_date);
        $interval = new \DateInterval('P1D');
        $endForLoop = (clone $endDate)->modify('+1 day');
        $dateRange = new \DatePeriod($startDate, $interval, $endForLoop);

        foreach ($dateRange as $date) {
            $dateStr = $date->format('Y-m-d');

            // CLEANUP CONFLICTING RECORDS for this room and date
            // Delete ANY records that are NOT for this check-in but fall into 'available/reserved' categories
            RoomMaster::where('room_id', $checkIn->room_id)
                ->where('date', $dateStr)
                ->where(function ($q) use ($reservationId) {
                    if ($reservationId) {
                        $q->where('reservation_id', '!=', $reservationId)
                            ->orWhereNull('reservation_id');
                    } else {
                        // For direct check-in, we just want to remove generic availability/reserved slots
                        // Note: Guest name check is done in updateOrCreate anyway
                    }
                })
                ->whereIn('status', ['AVAILABLE', 'Available', 'RESERVED ROOM', 'RESERVED', 'ROOM RESERVED', 'NOTREADY', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY'])
                // never another guest's reservation: it was moved above, or the save stopped
                ->where(function ($q) {
                    $q->whereNull('reservation_id')->orWhereNotIn('status', ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED']);
                })
                ->delete();

            RoomMaster::updateOrCreate(
                [
                    'room_id' => $checkIn->room_id,
                    'date' => $dateStr,
                    'reservation_id' => $reservationId
                ],
                [
                    'room_number' => $checkIn->room_number,
                    'status' => $newStatus,
                    'guest_name' => $checkIn->check_in_guest_name,
                    'start_time' => ($dateStr === $checkIn->check_in_date) ? ($checkIn->check_in_time ?? date('H:i:s')) : '00:00:00',
                    'end_time' => ($dateStr === $checkIn->check_out_date) ? ($checkIn->check_out_time ?? '11:00:00') : '23:59:59',
                ]
            );
        }

        // Sync details to Reservation
        if ($reservationId) {
            $reservation = Reservation::find($reservationId);
            if ($reservation) {
                $newBookingName = $validated['booking_guest_name'] ?? $checkIn->booking_guest_name;
                $newBookingPhone = $validated['booking_phone_no'] ?? $checkIn->booking_phone_no;

                $reservation->update([
                    'guest_name' => $newBookingName ?: $checkIn->check_in_guest_name,
                    'phone_no' => $newBookingPhone ?: ($validated['guest_phone_no'] ?? $checkIn->guest_phone_no),
                    // Optionally update dates in reservation too? User said "dates anni update avvali"
                    'arrival_date' => $checkIn->check_in_date,
                    'departure_date' => $checkIn->check_out_date,
                ]);

                // Sync across all check-ins in this reservation
                if (isset($validated['booking_guest_name']) || isset($validated['booking_phone_no'])) {
                    CheckIn::where('reservation_id', $reservationId)->update([
                        'booking_guest_name' => $newBookingName,
                        'booking_phone_no' => $newBookingPhone,
                    ]);
                }
            }
        }

        // Checked-out credit stay: a tariff change re-derives the credit everywhere (no-op otherwise)
        $checkIn->refresh()->syncCreditTotals();

        // Sync to RoomWiseLedger
        \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);

        return $this->appendExtraData($checkIn->fresh());
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        if (str_starts_with($id, 'RES-')) {
            $resId = str_replace('RES-', '', $id);
            $reservation = \App\Models\Reservation::findOrFail($resId);
            return response()->json(['message' => 'Cannot destroy NO SHOW reservation via Check-In form. Use Reservation form instead.', 'reservation' => $reservation], 422);
        }

        $checkIn = CheckIn::findOrFail($id);
        $reservationId = $checkIn->reservation_id;
        $oldRoomNumber = $checkIn->room_number;
        $guestName = $checkIn->check_in_guest_name ?? $checkIn->booking_guest_name;

        // Check for existing Room Advances, Early Checkin charges, or Additional Services before removing Check-In
        $hasRoomAdvance = \App\Models\Advance::where(function($q) use ($checkIn, $reservationId, $oldRoomNumber, $guestName) {
            if ($reservationId) {
                $q->where('reservation_id', $reservationId);
            } else {
                $q->where('room_number', $oldRoomNumber)
                  ->where(function($sq) use ($guestName, $checkIn) {
                      $sq->where('guest_name', $guestName)
                        ->orWhere('check_in_guest_name', $checkIn->check_in_guest_name);
                  });
            }
        })->where(function($q) {
            $q->whereRaw("UPPER(advance_type) LIKE '%ROOM%'")
              ->orWhereRaw("UPPER(advance_type) LIKE '%CHECKIN%'")
              ->orWhere(function($sq) {
                  $sq->whereRaw("UPPER(advance_type) NOT LIKE '%RESERVATION%'");
              });
        })->where('advance_amount', '>', 0)->exists();

        $hasRoomAdvOrEarlyTx = \App\Models\DayAmountTransaction::where(function($q) use ($checkIn, $reservationId, $oldRoomNumber, $guestName) {
            if ($reservationId) {
                $q->where('reservation_id', $reservationId);
            } else {
                $q->where('room_number', $oldRoomNumber)
                  ->where(function($sq) use ($guestName, $checkIn) {
                      $sq->where('guest_name', $guestName)
                        ->orWhere('check_in_guest_name', $checkIn->check_in_guest_name);
                  });
            }
        })->where(function($q) {
            $q->whereRaw("UPPER(payment_type) LIKE '%ROOM%'")
              ->orWhereRaw("UPPER(adv_type) LIKE '%ROOM%'")
              ->orWhereRaw("UPPER(payment_type) LIKE '%CHECKIN%'")
              ->orWhereRaw("UPPER(adv_type) LIKE '%CHECKIN%'")
              ->orWhereRaw("UPPER(payment_type) LIKE '%EARLY%'")
              ->orWhereRaw("UPPER(adv_type) LIKE '%EARLY%'");
        })->where(function($q) {
            // Only money-carrying rows block; zero audit rows (e.g. a waived "(SETTLEMENT)") do not
            $q->where('cash', '>', 0)->orWhere('upi', '>', 0)->orWhere('card', '>', 0)
              ->orWhere('cheque', '>', 0)->orWhere('credit', '>', 0)->orWhere('old_amount', '>', 0);
        })->exists();

        $servicesQuery = fn () => \App\Models\GuestAdditionalService::where(function ($w) use ($checkIn, $reservationId, $oldRoomNumber) {
            $w->where('check_in_id', $checkIn->id)
              ->orWhere(function($q) use ($reservationId, $oldRoomNumber) {
                  if ($reservationId) {
                      $q->where('reservation_id', $reservationId);
                  } else {
                      $q->where('room_number', (string)$oldRoomNumber);
                  }
              });
        });
        // Services with no charge and nothing paid (e.g. early check-in waived to 0) do not block
        $hasAdditionalService = $servicesQuery()
            ->where(function ($q) {
                $q->where('total_charges', '>', 0)->orWhere('present_paid', '>', 0);
            })
            ->exists();

        if (!$hasRoomAdvance && !$hasRoomAdvOrEarlyTx && !$hasAdditionalService) {
            // Clear zero-value leftovers so they do not linger on the removed / moved check-in
            $servicesQuery()->where('total_charges', '<=', 0)->where(function ($q) {
                $q->whereNull('present_paid')->orWhere('present_paid', '<=', 0);
            })->delete();
        }

        if ($hasRoomAdvance || $hasRoomAdvOrEarlyTx || $hasAdditionalService) {
            $reasons = [];
            if ($hasRoomAdvance) {
                $reasons[] = 'Room Advances';
            }
            if ($hasRoomAdvOrEarlyTx) {
                $reasons[] = 'Early Checkin / Room Advance Transactions';
            }
            if ($hasAdditionalService) {
                $reasons[] = 'Additional Services';
            }
            $itemsText = implode(', ', array_unique($reasons));
            $errorMessage = "Please remove existing " . $itemsText . " before removing check-in.";

            return response()->json([
                'error' => $errorMessage,
                'message' => $errorMessage
            ], 400);
        }

        if ($reservationId) {
            // Restore Reservation status
            $reservation = Reservation::find($reservationId);
            if ($reservation) {
                // Revert status from "Checked-In" back to "Confirmed"
                // Restore financials and room details
                $newRoomsCount = $reservation->no_of_rooms + 1;
                $newGross = (float)$reservation->total_gross_amt + (float)$checkIn->total_gross;
                $newAdvance = (float)$reservation->advance_amt + (float)$checkIn->advance_amt;
                $newBalance = $newGross - $newAdvance;

                // Handle room number list
                $currentRooms = array_filter(array_map('trim', explode(',', $reservation->room_number)));
                if ($reservation->no_of_rooms == 0) {
                    // It was fully checked in, so we restore the room number from the check-in
                    $roomNumbersList = [$checkIn->room_number];
                } else {
                    // Partially checked in: append this room number to the list of pending rooms if not already present
                    if (!in_array($checkIn->room_number, $currentRooms)) {
                        $currentRooms[] = $checkIn->room_number;
                    }
                    $roomNumbersList = $currentRooms;
                }

                $reservation->update([
                    'status' => 'Confirmed',
                    'no_of_rooms' => $newRoomsCount,
                    'total_gross_amt' => round($newGross, 2),
                    'advance_amt' => round($newAdvance, 2),
                    'balance_amt' => round($newBalance, 2),
                    'room_number' => implode(', ', $roomNumbersList),
                    'room_id' => $checkIn->room_id
                ]);

                // Put the room back on the RESERVATION's own dates/times (not the check-in's, which can be later
                // e.g. a guest who arrived a day late), and clear slots the check-in added outside that range.
                $resStartStr = $reservation->check_in_date ? \Carbon\Carbon::parse($reservation->check_in_date)->format('Y-m-d') : $checkIn->check_in_date;
                $resEndStr = $reservation->check_out_date ? \Carbon\Carbon::parse($reservation->check_out_date)->format('Y-m-d') : $checkIn->check_out_date;
                $resInTime = $reservation->check_in_time ?: '12:00:00';
                $resOutTime = $reservation->check_out_time ?: '11:00:00';

                // Free this room's slots of this stay that fall outside the reservation range
                $ciStart = \Carbon\Carbon::parse($checkIn->check_in_date)->format('Y-m-d');
                $ciEnd = \Carbon\Carbon::parse($checkIn->check_out_date)->format('Y-m-d');
                RoomMaster::where('room_id', $checkIn->room_id)
                    ->whereBetween('date', [min($ciStart, $resStartStr), max($ciEnd, $resEndStr)])
                    ->where(function ($q) use ($reservationId) {
                        $q->where('reservation_id', $reservationId)->orWhereNull('reservation_id');
                    })
                    ->where(function ($q) use ($resStartStr, $resEndStr) {
                        $q->where('date', '<', $resStartStr)->orWhere('date', '>', $resEndStr);
                    })
                    ->update(['status' => 'AVAILABLE', 'guest_name' => '', 'reservation_id' => null, 'start_time' => '00:00:00', 'end_time' => '23:59:59']);

                if ($resStartStr && $resEndStr) {
                    $startDate = new \DateTime($resStartStr);
                    $endDate = new \DateTime($resEndStr);
                    $interval = new \DateInterval('P1D');
                    $endForLoop = (clone $endDate)->modify('+1 day');
                    $dateRange = new \DatePeriod($startDate, $interval, $endForLoop);

                    foreach ($dateRange as $date) {
                        $dateStr = $date->format('Y-m-d');
                        $attrs = [
                            'room_number' => $checkIn->room_number,
                            'reservation_id' => $reservationId,
                            'status' => 'RESERVED ROOM',
                            'guest_name' => $reservation->guest_name ?: $checkIn->check_in_guest_name,
                            // arrival day starts at check-in time, departure day ends at check-out time
                            'start_time' => $dateStr === $resStartStr ? $resInTime : '00:00:00',
                            'end_time' => $dateStr === $resEndStr ? $resOutTime : '23:59:59',
                        ];

                        // This stay's own slots for the day (its reserved slot AND the check-in slot) plus empty
                        // AVAILABLE slots. Keep one as RESERVED ROOM and drop the rest, so no leftover "CHECK IN"
                        // slot keeps showing a check-in that no longer exists. Other guests' slots are not touched.
                        $daySlots = RoomMaster::where('room_id', $checkIn->room_id)
                            ->where('date', $dateStr)
                            ->where(function ($q) use ($reservationId) {
                                $q->where('reservation_id', $reservationId)
                                  ->orWhere(function ($a) {
                                      $a->whereNull('reservation_id')->whereRaw("UPPER(status) = 'AVAILABLE'");
                                  });
                            })
                            ->orderByRaw('reservation_id IS NULL') // prefer this reservation's own slot
                            ->orderBy('id')
                            ->get();

                        if ($daySlots->isEmpty()) {
                            RoomMaster::create(array_merge(['room_id' => $checkIn->room_id, 'date' => $dateStr], $attrs));
                        } else {
                            $daySlots->first()->update($attrs);
                            $extraIds = $daySlots->slice(1)->pluck('id');
                            if ($extraIds->isNotEmpty()) {
                                RoomMaster::whereIn('id', $extraIds)->delete();
                            }
                        }
                    }
                }
            }
        } else {
            // Direct Check-In: Reset room status to AVAILABLE for the stay period
            $startDate = $checkIn->check_in_date;
            $endDate = $checkIn->check_out_date;

            RoomMaster::where('room_id', $checkIn->room_id)
                ->where('date', '>=', $startDate)
                ->where('date', '<=', $endDate)
                ->whereNull('reservation_id')
                ->where('guest_name', $checkIn->check_in_guest_name)
                ->update([
                    'status' => 'AVAILABLE',
                    'guest_name' => '',
                    'reservation_id' => null
                ]);
        }

        // Delete advances and transactions created during this check-in process
        $checkInCreatedAt = $checkIn->created_at;

        // 1. Delete Advances
        $advanceQuery = \App\Models\Advance::query();
        if ($reservationId) {
            $advanceQuery->where('reservation_id', $reservationId);
        } else {
            $advanceQuery->where('room_number', $checkIn->room_number)
                ->where('guest_name', $checkIn->check_in_guest_name);
        }
        $advanceQuery->where(function ($q) use ($checkInCreatedAt) {
            $q->where('created_at', '>=', $checkInCreatedAt)
              ->orWhere('advance_type', 'CHECKIN ADVANCE');
        });
        $advancesToDelete = $advanceQuery->get();
        foreach ($advancesToDelete as $adv) {
            $adv->delete();
        }

        // 2. Delete DayAmountTransactions
        $dayAmountQuery = \App\Models\DayAmountTransaction::query();
        if ($reservationId) {
            $dayAmountQuery->where('reservation_id', $reservationId);
        } else {
            if ($checkIn->booking_id) {
                $dayAmountQuery->where('booking_id', $checkIn->booking_id);
            } else {
                $dayAmountQuery->where('room_number', $checkIn->room_number)
                    ->where('guest_name', $checkIn->check_in_guest_name);
            }
        }
        $dayAmountQuery->where('room_number', $checkIn->room_number)
            ->where(function ($q) use ($checkInCreatedAt) {
                $q->where('created_at', '>=', $checkInCreatedAt)
                  ->orWhere('payment_type', 'CHECKIN ADVANCE');
            });
        $dayAmountQuery->delete();

        // 3. Delete RoomShift records associated with this check-in / reservation
        $roomShiftQuery = \App\Models\RoomShift::query();
        if ($reservationId) {
            $roomShiftQuery->where('reservation_id', $reservationId);
        } else {
            $guestName = $checkIn->check_in_guest_name ?? $checkIn->booking_guest_name;
            if ($checkIn->booking_id) {
                $roomShiftQuery->where('booking_id', $checkIn->booking_id);
            } else {
                $roomShiftQuery->where(function($q) use ($checkIn) {
                    $q->where('old_room_number', $checkIn->room_number)
                      ->orWhere('new_room_number', $checkIn->room_number);
                })->where('guest_name', $guestName);
            }
        }
        $roomShiftQuery->delete();

        $checkIn->delete();

        return response()->json([
            'message' => 'Check-in record removed and room status updated to AVAILABLE / RESERVED successfully'
        ]);
    }
    /**
     * Shift a guest to a new room
     */
    public function shiftRoom(Request $request, CheckIn $checkIn)
    {
        $validated = $request->validate([
            'new_room_id' => 'required|exists:rooms,id',
            'new_room_number' => 'required|string',
        ]);

        $oldRoomId = $checkIn->room_id;
        $newRoomId = $validated['new_room_id'];
        $newRoomNumber = $validated['new_room_number'];

        // Find all dates for this stay
        $startDate = new \DateTime($checkIn->check_in_date);
        $endDate = new \DateTime($checkIn->check_out_date);
        $interval = new \DateInterval('P1D');
        $endForLoop = (clone $endDate)->modify('+1 day');
        $dateRange = new \DatePeriod($startDate, $interval, $endForLoop);

        // --- RELOCATE OVERLAPPING RESERVATIONS ---
        $overlappingResIds = \App\Models\RoomMaster::where('room_id', $newRoomId)
            ->whereBetween('date', [$checkIn->check_in_date, $checkIn->check_out_date])
            ->whereNotNull('reservation_id')
            ->distinct()
            ->pluck('reservation_id');

        if ($overlappingResIds->isNotEmpty()) {
            $allRooms = \App\Models\Room::all();
            $roomMasterController = app(\App\Http\Controllers\RoomMasterController::class);

            foreach ($overlappingResIds as $resId) {
                // skip if the reservation belongs to this check-in (shouldn't happen, but safe)
                if ($resId == $checkIn->reservation_id) continue;
                
                $resToMove = \App\Models\Reservation::find($resId);
                if (!$resToMove) continue;

                // Find a new room for this reservation
                $resStart = new \DateTime($resToMove->check_in_date);
                $resEnd = new \DateTime($resToMove->check_out_date);
                $resEndForLoop = (clone $resEnd)->modify('+1 day');
                $resDateRange = new \DatePeriod($resStart, $interval, $resEndForLoop);

                $foundRoom = null;

                foreach ($allRooms as $room) {
                    if ($room->id == $oldRoomId || $room->id == $newRoomId) continue;
                    
                    $isAvailable = true;
                    foreach ($resDateRange as $resDate) {
                        $dateStr = $resDate->format('Y-m-d');
                        $statusRes = $roomMasterController->resolveStatus($room->id, $dateStr, [$resId]);
                        $status = strtoupper(is_array($statusRes) ? $statusRes['status'] : $statusRes->status);
                        
                        if (!in_array($status, ['AVAILABLE', 'READY', 'IN PROGRESS', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY', 'NOTREADY', 'NOT READY', 'CLEANING', 'WAITING'])) {
                            $isAvailable = false;
                            break;
                        }
                    }

                    if ($isAvailable) {
                        $foundRoom = $room;
                        break;
                    }
                }

                if (!$foundRoom) {
                    return response()->json(['error' => "Cannot shift room. Room {$newRoomNumber} has a reservation for {$resToMove->guest_name} and no other available rooms were found to relocate them."], 400);
                }

                // Update reservations table (string replace for room_number and room_id update)
                // Note: room_number could be a comma separated string like "101, 102"
                $roomNumArray = array_map('trim', explode(',', $resToMove->room_number));
                $newRoomNumArray = [];
                foreach ($roomNumArray as $rn) {
                    if ($rn == $newRoomNumber) {
                        $newRoomNumArray[] = $foundRoom->room_number;
                    } else {
                        $newRoomNumArray[] = $rn;
                    }
                }
                $updatedRoomNumberString = implode(', ', $newRoomNumArray);

                $resToMove->update([
                    'room_number' => $updatedRoomNumberString,
                    // We also update room_id if it matched newRoomId. Though reservations.room_id is singular, we just set it.
                    'room_id' => ($resToMove->room_id == $newRoomId) ? $foundRoom->id : $resToMove->room_id
                ]);

                // Update RoomMaster records for this reservation
                \App\Models\RoomMaster::where('reservation_id', $resId)
                    ->where('room_id', $newRoomId)
                    ->update([
                        'room_id' => $foundRoom->id,
                        'room_number' => $foundRoom->room_number
                    ]);
            }
        }
        // --- END RELOCATION ---

        foreach ($dateRange as $date) {
            $dateStr = $date->format('Y-m-d');

            // 1. Mark Old Room as ROOM SHIFT (Blocked for new check-ins)
            \App\Models\RoomMaster::where('room_id', $oldRoomId)
                ->where('date', $dateStr)
                ->update([
                    'status' => 'ROOM SHIFT',
                    'guest_name' => 'Shifted to ' . $newRoomNumber,
                ]);

            // 1.5. Create AUTOMATIC Maintenance Record (Only on the first day of shift)
            if ($dateStr === $startDate->format('Y-m-d')) {
                // Resolve current status for record keeping
                $currentStatus = \App\Models\RoomMaster::resolveStatus($oldRoomId, $dateStr)->status;

                \App\Models\Maintenance::create([
                    'room_id' => $oldRoomId,
                    'room_number' => $checkIn->room_number,
                    'shift_to' => $newRoomNumber,
                    'current_condition' => $currentStatus,
                    'status' => 'ROOM SHIFT',
                    'issue_time' => date('Y-m-d H:i:s'),
                    'date' => $dateStr,
                    'user_name' => \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : 'ADMIN',
                    'department_name' => 'ROOM SHIFT',
                    'category' => 'ROOM SHIFT',
                    'issue_type' => 'ROOM SHIFT',
                    'remark' => 'Guest ' . $checkIn->check_in_guest_name . ' shifted to ' . $newRoomNumber,
                ]);
            }

            // 2. Clear New Room for that date if it was AVAILABLE
            RoomMaster::where('room_id', $newRoomId)
                ->where('date', $dateStr)
                ->whereIn('status', ['Available', 'AVAILABLE'])
                ->delete();

            // 3. Replicate status in New Room
            $roomType = strtoupper(($checkIn->room_type ?? '') . ' ' . ($checkIn->booking_type ?? '')); // AC / NON AC is in booking_type
            $newStatus = (strpos($roomType, 'NON AC') !== false) ? 'CHECK IN NON AC' : 'CHECK IN AC';

            RoomMaster::create([
                'room_id' => $newRoomId,
                'room_number' => $newRoomNumber,
                'status' => $newStatus,
                'date' => $dateStr,
                'start_time' => '00:00:00', // Simplify for shift
                'end_time' => '23:59:59',
                'guest_name' => 'Shifted from ' . $checkIn->room_number . ' to ' . $newRoomNumber,
                'reservation_id' => $checkIn->reservation_id
            ]);
        }

        $oldRoomNumber = $checkIn->room_number;

        $performingUser = $request->get('user_name') ?? $request->get('tariff_by') ?? $request->user()?->name ?? $request->header('X-User-Name') ?? $checkIn->tariff_by;

        \App\Models\RoomShift::create([
            'reservation_id' => $checkIn->reservation_id,
            'guest_name' => $checkIn->check_in_guest_name,
            'company_name' => $checkIn->company_name,
            'booking_type' => $checkIn->booking_type,
            'room_type' => $checkIn->room_type,
            'check_in_date' => $checkIn->check_in_date,
            'check_out_date' => $checkIn->check_out_date,
            'old_room_id' => $checkIn->room_id,
            'new_room_id' => $newRoomId,
            'old_room_number' => $oldRoomNumber,
            'new_room_number' => $newRoomNumber,
            'shift_date' => $validated['shift_date'],
            'shift_time' => date('H:i:s'),
            'department_name' => $validated['department_name'] ?? null,
            'category' => $validated['category'] ?? null,
            'issue_type' => $validated['issue_type'] ?? null,
            'remarks' => $validated['remarks'] ?? null,
            'user_name' => $performingUser,
            'tariff_by' => $performingUser,
        ]);

        // Update CheckIn record
        $checkIn->update([
            'room_id' => $newRoomId,
            'room_number' => $newRoomNumber,
        ]);

        // Sync to RoomWiseLedger
        \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);

        // Update room number in other related tables
        $this->updateRelatedRoomRecords($checkIn, $oldRoomNumber, $newRoomId, $newRoomNumber);

        return response()->json([
            'message' => 'Room shifted successfully',
            'check_in' => $checkIn->fresh()
        ]);
    }

    /**
     * Mistake Shift: the guest was put in the wrong room in the system. Everything of this stay moves to the
     * correct room as if the guest had been there from the start (any time: during the stay or after checkout):
     * room chart, check-in, reservation (only this room of a multi-room booking), advances, day transactions,
     * additional services, pending amounts, credit account, ID proofs, breakfast marks, ledger. Nothing is
     * deleted and no amount changes. A "MISTAKE SHIFT" record is kept so the reports show the correction.
     */
    public function mistakeShift(Request $request, CheckIn $checkIn)
    {
        $validated = $request->validate([
            'new_room_id' => 'required|exists:rooms,id',
            'new_room_number' => 'required|string',
        ]);

        $oldRoomId = $checkIn->room_id;
        $oldRoomNumber = (string) $checkIn->room_number;
        $newRoomId = (int) $validated['new_room_id'];
        $newRoom = \App\Models\Room::findOrFail($newRoomId);
        $newRoomNumber = (string) $newRoom->room_number;
        $reservationId = $checkIn->reservation_id;

        if ($newRoomId == $oldRoomId || $newRoomNumber === $oldRoomNumber) {
            return response()->json(['error' => 'Select a different room.', 'message' => 'Select a different room.'], 422);
        }

        $stayIn = \Carbon\Carbon::parse($checkIn->check_in_date)->format('Y-m-d');
        $stayOut = \Carbon\Carbon::parse($checkIn->check_out_date)->format('Y-m-d');
        $toTime = fn ($t, $default) => $t ? \Carbon\Carbon::parse($t)->format('H:i:s') : $default;
        $inTime = $toTime($checkIn->check_in_time, '12:00:00');
        $outTime = $toTime($checkIn->check_out_time, '11:00:00');
        $fail = fn ($msg) => response()->json(['error' => $msg, 'message' => $msg], 422);

        // --- CHECKS (nothing changes when one fails) ---
        // a strictly reserved (VIP) room of another guest
        $vip = RoomMaster::where('room_id', $newRoomId)->whereBetween('date', [$stayIn, $stayOut])
            ->where('status', 'ROOM RESERVED')->whereNotNull('reservation_id')
            ->when($reservationId, fn ($q) => $q->where('reservation_id', '!=', $reservationId))
            ->first();
        if ($vip) {
            $vipRes = Reservation::find($vip->reservation_id);
            return $fail("Room {$newRoomNumber} is strictly reserved for " . ($vipRes->guest_name ?? 'another guest') . '.');
        }
        // the correct room must not be another room of this same booking
        if ($reservationId && RoomMaster::where('reservation_id', $reservationId)->where('room_id', $newRoomId)
                ->whereBetween('date', [$stayIn, $stayOut])->exists()) {
            return $fail("Room {$newRoomNumber} already belongs to this booking.");
        }

        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            // another guest's waiting reservation in the correct room is moved to a free room
            $notMoved = $this->relocateReservationsInStay($newRoomId, $newRoomNumber, $stayIn, $stayOut, $inTime, $outTime, $reservationId, $checkIn->room_id);
            if (!empty($notMoved)) {
                \Illuminate\Support\Facades\DB::rollBack();
                return $fail("Room {$newRoomNumber} is reserved for " . implode(', ', array_unique($notMoved)) . ' on these dates and no free room was found to move that reservation.');
            }

            // the correct room must be free for the whole stay (not only today)
            $isFree = (new RoomMasterController)->checkRoomAvailability(
                $newRoomId, new \DateTime($stayIn), new \DateTime($stayOut), $inTime, $outTime, false, array_filter([$reservationId])
            );
            if (!$isFree) {
                \Illuminate\Support\Facades\DB::rollBack();
                return $fail("Room {$newRoomNumber} is not free from " . \Carbon\Carbon::parse($stayIn)->format('d-m-Y') . ' to ' . \Carbon\Carbon::parse($stayOut)->format('d-m-Y') . '.');
            }

            // --- ROOM CHART: this stay's entries move from the wrong room to the correct one (times kept) ---
            $stayRows = fn () => RoomMaster::where('room_id', $oldRoomId)
                ->whereBetween('date', [$stayIn, $stayOut])
                ->where(function ($q) use ($reservationId, $checkIn) {
                    if ($reservationId) {
                        $q->where('reservation_id', $reservationId);
                    } else {
                        $q->whereNull('reservation_id')->where('guest_name', 'LIKE', $checkIn->check_in_guest_name . '%');
                    }
                });
            $stayDates = $stayRows()->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->unique()->all();
            // empty placeholders of the correct room on those dates make way
            RoomMaster::where('room_id', $newRoomId)->whereIn('date', $stayDates)->whereNull('reservation_id')
                ->whereIn('status', ['AVAILABLE', 'Available', 'NOTREADY', 'NOT READY', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY'])
                ->delete();
            $movedRowIds = $stayRows()->pluck('id');
            $stayRows()->update(['room_id' => $newRoomId, 'room_number' => $newRoomNumber]);
            // a "Shifted from A to <wrong room>" label of an earlier shift now points to the correct room
            // (dropped when that brings the guest back to where they started: no real move)
            foreach (RoomMaster::whereIn('id', $movedRowIds)->get() as $row) {
                $label = preg_replace_callback('/\s*Shifted from (\S+) to (\S+)/i', function ($m) use ($oldRoomNumber, $newRoomNumber) {
                    if ($m[2] !== $oldRoomNumber) {
                        return $m[0];
                    }
                    return $m[1] === $newRoomNumber ? '' : " Shifted from {$m[1]} to {$newRoomNumber}";
                }, (string) $row->guest_name);
                if ($label !== $row->guest_name) {
                    $row->update(['guest_name' => trim($label)]);
                }
            }

            // --- CHECK-IN + RESERVATION (only this room of a multi-room booking) ---
            $checkIn->update(['room_id' => $newRoomId, 'room_number' => $newRoomNumber]);
            if ($reservationId && ($res = Reservation::find($reservationId))) {
                $roomList = array_map(fn ($rn) => trim($rn) === $oldRoomNumber ? $newRoomNumber : trim($rn), array_filter(explode(',', (string) $res->room_number)));
                $resUpdate = ['room_number' => implode(', ', $roomList) ?: $newRoomNumber];
                if ($res->room_id == $oldRoomId) {
                    $resUpdate['room_id'] = $newRoomId;
                }
                $res->update($resUpdate);
            }

            // --- MONEY + RECORDS of this stay (wrong room number -> correct one; never another room's) ---
            // records with no room belong to this stay only when the booking has just this one room
            $singleRoomBooking = !$reservationId || CheckIn::where('reservation_id', $reservationId)->count() <= 1;
            $ofThisStay = function ($q) use ($reservationId, $checkIn, $oldRoomNumber, $singleRoomBooking, $stayIn) {
                $q->where(function ($w) use ($reservationId, $checkIn, $stayIn) {
                    if ($reservationId) {
                        $w->where('reservation_id', $reservationId);
                    } elseif (!empty($checkIn->booking_id)) {
                        $w->where('booking_id', $checkIn->booking_id);
                    } else {
                        $w->where(function ($g) use ($checkIn) {
                            $g->where('guest_name', $checkIn->check_in_guest_name)->orWhere('check_in_guest_name', $checkIn->check_in_guest_name);
                        })->where('date', '>=', $stayIn);
                    }
                })->where(function ($r) use ($oldRoomNumber, $singleRoomBooking) {
                    $r->where('room_number', $oldRoomNumber);
                    if ($singleRoomBooking) {
                        $r->orWhereNull('room_number')->orWhere('room_number', '');
                    }
                });
            };
            $moved = [];
            $moved['day_transactions'] = \App\Models\DayAmountTransaction::where($ofThisStay)->update(['room_number' => $newRoomNumber]);
            $moved['advances'] = \App\Models\Advance::where(function ($q) use ($reservationId, $checkIn, $oldRoomNumber, $singleRoomBooking) {
                $q->where(function ($w) use ($reservationId, $checkIn) {
                    if ($reservationId) {
                        $w->where('reservation_id', $reservationId);
                    } else {
                        $w->where('guest_name', $checkIn->check_in_guest_name);
                    }
                })->where(function ($r) use ($oldRoomNumber, $singleRoomBooking) {
                    $r->where('room_number', $oldRoomNumber);
                    if ($singleRoomBooking) {
                        $r->orWhereNull('room_number')->orWhere('room_number', '');
                    }
                });
            })->update(['room_number' => $newRoomNumber]);
            $moved['services'] = \App\Models\GuestAdditionalService::where(function ($q) use ($checkIn, $reservationId, $oldRoomNumber) {
                $q->where('check_in_id', $checkIn->id);
                if ($reservationId) {
                    $q->orWhere(function ($r) use ($reservationId, $oldRoomNumber) {
                        $r->where('reservation_id', $reservationId)->where('room_number', $oldRoomNumber);
                    });
                }
            })->update(['room_number' => $newRoomNumber]);
            if (!empty($checkIn->booking_id)) {
                $moved['pending_amounts'] = \App\Models\PendingAmount::where('booking_id', $checkIn->booking_id)
                    ->where('room_number', $oldRoomNumber)->update(['room_number' => $newRoomNumber]);
                $moved['id_proofs'] = \App\Models\GuestImage::where('booking_id', $checkIn->booking_id)
                    ->where('room_number', $oldRoomNumber)->update(['room_number' => $newRoomNumber]);
            }
            $phone = $checkIn->guest_phone_no ?: $checkIn->booking_phone_no;
            if (!empty($phone)) {
                // ID proofs uploaded for the wrong room before the booking id was known
                $moved['id_proofs'] = ($moved['id_proofs'] ?? 0) + \App\Models\GuestImage::where('phone_number', $phone)
                    ->where('room_number', $oldRoomNumber)
                    ->where(function ($q) {
                        $q->whereNull('booking_id')->orWhere('booking_id', '');
                    })
                    ->where('created_at', '>=', \Carbon\Carbon::parse($stayIn)->subDay())
                    ->update(['room_number' => $newRoomNumber]);
            }
            $moved['credit_accounts'] = \App\Models\CreditAccount::where('check_in_id', $checkIn->id)->update(['room_number' => $newRoomNumber]);
            $moved['breakfast_marks'] = \App\Models\ComplimentaryBreakfast::where('check_in_id', $checkIn->id)->update(['room_number' => $newRoomNumber]);

            // --- HISTORY: a MISTAKE SHIFT record (reports show it as a correction, not a room shift) ---
            $performingUser = $request->get('user_name') ?? $request->get('tariff_by') ?? $request->user()?->name ?? $request->header('X-User-Name') ?? $checkIn->tariff_by;
            \App\Models\RoomShift::create([
                'reservation_id' => $reservationId,
                'guest_name' => $checkIn->check_in_guest_name,
                'company_name' => $checkIn->company_name,
                'booking_type' => $checkIn->booking_type,
                'room_type' => $checkIn->room_type,
                'check_in_date' => $checkIn->check_in_date,
                'check_out_date' => $checkIn->check_out_date,
                'old_room_id' => $oldRoomId,
                'new_room_id' => $newRoomId,
                'old_room_number' => $oldRoomNumber,
                'new_room_number' => $newRoomNumber,
                'shift_date' => date('Y-m-d'),
                'shift_time' => date('H:i:s'),
                'department_name' => 'MISTAKE SHIFT',
                'category' => 'MISTAKE SHIFT',
                'issue_type' => 'MISTAKE SHIFT',
                'remarks' => "Mistake shift: {$oldRoomNumber} corrected to {$newRoomNumber}",
                'user_name' => $performingUser,
                'tariff_by' => $performingUser,
            ]);

            \Illuminate\Support\Facades\DB::commit();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json(['error' => 'Mistake shift failed: ' . $e->getMessage(), 'message' => 'Mistake shift failed: ' . $e->getMessage()], 500);
        }

        \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);

        return response()->json([
            'message' => "Mistake corrected: {$checkIn->check_in_guest_name} moved from room {$oldRoomNumber} to {$newRoomNumber} with all payments and records.",
            'moved' => $moved,
            'check_in' => $checkIn->fresh(),
        ]);
    }

    /**
     * Switch the reservation linked to a check-in (mistake correction).
     */
    public function switchReservation(Request $request, CheckIn $checkIn)
    {
        $validated = $request->validate([
            'new_reservation_id' => 'required|exists:reservations,id',
        ]);

        $oldId = $checkIn->reservation_id;
        $newId = $validated['new_reservation_id'];

        if ($oldId == $newId) {
            return response()->json(['message' => 'Check-in is already linked to this reservation.']);
        }

        \DB::beginTransaction();
        try {
            $newRes = Reservation::findOrFail($newId);
            $oldRes = $oldId ? Reservation::find($oldId) : null;

            // Capture new reservation's original room before switching
            $newResOldRoomId = $newRes->room_id;
            $newResOldRoomNumber = $newRes->room_number;

            // 1. Revert Old Reservation to Confirmed and move it to New Reservation's old room slot
            if ($oldRes) {
                $targetRoomId = $newResOldRoomId ?: $checkIn->room_id;
                $targetRoomNumber = $newResOldRoomNumber ?: $checkIn->room_number;

                $restoredGross = (float)($checkIn->total_gross > 0 ? $checkIn->total_gross : ($checkIn->total_charges > 0 ? $checkIn->total_charges : ($oldRes->total_gross_amt > 0 ? $oldRes->total_gross_amt : 0)));
                if ($restoredGross <= 0 && $targetRoomId) {
                    $targetRoomObj = \App\Models\Room::find($targetRoomId);
                    if ($targetRoomObj && (float)($targetRoomObj->tariff ?? 0) > 0) {
                        $restoredGross = (float)$targetRoomObj->tariff;
                    }
                }
                $oldAdvSum = (float)\App\Models\Advance::where('reservation_id', $oldRes->id)->sum('advance_amount');
                if ($oldAdvSum <= 0 && (float)($checkIn->advance_amt ?? 0) > 0) {
                    $oldAdvSum = (float)$checkIn->advance_amt;
                }
                $restoredBal = max(0, $restoredGross - $oldAdvSum);

                $oldRes->update([
                    'status' => 'Confirmed',
                    'room_id' => $targetRoomId,
                    'room_number' => $targetRoomNumber,
                    'no_of_rooms' => max(1, (int)($oldRes->no_of_rooms ?: 1)),
                    'total_gross_amt' => $restoredGross,
                    'advance_amt' => $oldAdvSum,
                    'balance_amt' => $restoredBal,
                ]);

                // Transfer New Reservation's former RoomMaster slots to Old Reservation
                if ($newResOldRoomId && $newResOldRoomId != $checkIn->room_id) {
                    RoomMaster::where('reservation_id', $newId)
                        ->where('room_id', $newResOldRoomId)
                        ->update([
                            'reservation_id' => $oldId,
                            'status' => 'RESERVED ROOM',
                            'guest_name' => $oldRes->guest_name
                        ]);
                } else {
                    RoomMaster::where('reservation_id', $oldId)
                        ->where('room_id', '!=', $checkIn->room_id)
                        ->update([
                            'status' => 'RESERVED ROOM',
                            'guest_name' => $oldRes->guest_name
                        ]);
                }
            } else {
                // If old check-in had no reservation, clear former slots of new reservation
                if ($newResOldRoomId && $newResOldRoomId != $checkIn->room_id) {
                    RoomMaster::where('reservation_id', $newId)
                        ->where('room_id', $newResOldRoomId)
                        ->update([
                            'status' => 'AVAILABLE',
                            'reservation_id' => null,
                            'guest_name' => null
                        ]);
                }
            }

            // 2. Activate New Reservation in the current Check-In room
            $newRes->update([
                'status' => 'Checked-In',
                'room_id' => $checkIn->room_id,
                'room_number' => $checkIn->room_number
            ]);

            // 3. Update CheckIn record with New Reservation info, advance & tariff
            $switchGross = (float)($newRes->total_gross_amt ?? 0);
            $resAdv = (float)($newRes->advance_amt ?? 0);
            if ($resAdv <= 0 && $newId) {
                $resAdv = (float)\App\Models\Advance::where('reservation_id', $newId)->sum('advance_amount');
            }

            $checkInUpdateData = [
                'reservation_id' => $newId,
                'booking_id' => $newRes->booking_id ?? $checkIn->booking_id,
                'booking_guest_name' => $newRes->guest_name,
                'booking_phone_no' => $newRes->phone_no,
                'check_in_guest_name' => $newRes->guest_name,
                'guest_phone_no' => $newRes->phone_no,
                'booking_type' => $newRes->booking_type,
                'room_type' => $newRes->room_type,
                'company_name' => $newRes->company_name,
                'advance_amt' => $resAdv,
                'advance' => $resAdv,
                'total_adv' => $resAdv,
            ];
            if ($switchGross > 0) {
                $checkInUpdateData['total_gross'] = $switchGross;
                $checkInUpdateData['total_charges'] = $switchGross;
                $checkInUpdateData['room_charges'] = $switchGross;
                $checkInUpdateData['balance_amt'] = max(0, $switchGross - $resAdv);
            } else {
                $ciGross = (float)($checkIn->total_gross ?? 0);
                if ($ciGross > 0) {
                    $checkInUpdateData['balance_amt'] = max(0, $ciGross - $resAdv);
                }
            }
            $checkIn->update($checkInUpdateData);

            // 4. Update RoomMaster records for the current check-in room
            $roomType = strtoupper(($newRes->room_type ?? '') . ' ' . ($newRes->booking_type ?? '')); // AC / NON AC is in booking_type
            $newStatus = (strpos($roomType, 'NON AC') !== false) ? 'CHECK IN NON AC' : 'CHECK IN AC';

            // Sync slots for the stay duration
            RoomMaster::where('room_id', $checkIn->room_id)
                ->where('date', '>=', $checkIn->check_in_date)
                ->where('date', '<=', $checkIn->check_out_date)
                ->update([
                    'reservation_id' => $newId,
                    'status' => $newStatus,
                    'guest_name' => $newRes->guest_name
                ]);

            // Re-assign GuestAdditionalServices tied to this check-in to new reservation details
            \App\Models\GuestAdditionalService::where('check_in_id', $checkIn->id)
                ->when($oldId, function ($q) use ($oldId) {
                    $q->orWhere('reservation_id', $oldId);
                })
                ->update([
                    'reservation_id' => $newId,
                    'guest_name' => $newRes->guest_name,
                    'check_in_guest_name' => $newRes->guest_name,
                    'guest_phone_no' => $newRes->phone_no,
                    'phone_number' => $newRes->phone_no,
                    'company_name' => $newRes->company_name,
                ]);

            // Log Reservation Switch activity transaction so it appears in User Report
            $performingUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($checkIn->tariff_by ?: 'ADMIN');
            $oldGuestName = $oldRes ? $oldRes->guest_name : ($checkIn->booking_guest_name ?: $checkIn->check_in_guest_name);
            $newGuestName = $newRes->guest_name;
            $combinedGuestName = (!empty($oldGuestName) && strtoupper(trim($oldGuestName)) !== strtoupper(trim($newGuestName)))
                ? (strtoupper(trim($oldGuestName)) . ' TO ' . strtoupper(trim($newGuestName)))
                : strtoupper(trim($newGuestName));

            \App\Models\DayAmountTransaction::create([
                'reservation_id'      => $newId,
                'booking_id'          => $newRes->booking_id ?? $checkIn->booking_id,
                'phone_number'        => $newRes->phone_no ?? $checkIn->guest_phone_no,
                'room_number'         => $checkIn->room_number,
                'company_name'        => $newRes->company_name ?? $checkIn->company_name,
                'guest_name'          => $combinedGuestName,
                'check_in_guest_name' => $combinedGuestName,
                'guest_phone_no'      => $newRes->phone_no,
                'booking_type'        => $newRes->booking_type,
                'room_type'           => $newRes->room_type,
                'payment_type'        => 'Checkin(Mistake Booking)',
                'adv_type'            => 'CHECKIN (MISTAKE BOOKING)',
                'user_name'           => $performingUser,
                'tariff_by'           => $performingUser,
                'date'                => date('Y-m-d'),
                'time'                => date('H:i:s'),
                'receipt_date'        => date('Y-m-d'),
                'total_gross'         => 0.00,
                'old_amount'          => '0.00',
                'cash'                => 0,
                'upi'                 => 0,
                'card'                => 0,
                'bank'                => 0,
                'credit'              => 0,
                'refund'              => 0,
            ]);

            // Sync to RoomWiseLedger
            \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);

            \DB::commit();
            return response()->json([
                'message' => 'Reservation switched successfully.',
                'check_in' => $checkIn->fresh()
            ]);
        } catch (\Exception $e) {
            \DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Handle the Check-Out process for a specific CheckIn record.
     */
    public function checkout(Request $request, CheckIn $checkIn)
    {
        if (strtoupper($checkIn->status) === 'CHECKED-OUT') {
            return response()->json(['error' => 'This room is already checked out.'], 400);
        }

        // Validate final payment
        $validated = $request->validate([
            'amount_paid' => 'nullable|numeric|min:0',
            'pay_mode' => 'nullable|string',
            'bank' => 'nullable|string',
            'bank_name' => 'nullable|string',
            'account_name' => 'nullable|string',
            'transaction_id' => 'nullable|string',
            'check_out_date' => 'nullable|date',
            'check_out_time' => 'nullable|string',
            'no_of_nights' => 'nullable|integer',
            'total_gross' => 'nullable|numeric',
            'total_tax' => 'nullable|numeric',
            'total_charges' => 'nullable|numeric',
            'room_charges' => 'nullable|numeric',
            'original_check_out_date' => 'nullable|date',
            'original_check_out_time' => 'nullable|string',
        ]);

        \Illuminate\Support\Facades\DB::beginTransaction();

        try {
            // Sanitize invalid reservation links to prevent FK constraint failures
            if ($checkIn->reservation_id) {
                $resExists = \App\Models\Reservation::where('id', $checkIn->reservation_id)->exists();
                if (!$resExists) {
                    $checkIn->reservation_id = null;
                    $checkIn->save();
                }
            }

            $amountPaid = $validated['amount_paid'] ?? 0;
            // Log into Advances if payment is made
            $payModeStr = strtoupper($validated['pay_mode'] ?? 'CASH');

            $checkOutDate = $validated['check_out_date'] ?? $checkIn->check_out_date ?? date('Y-m-d');
            $checkOutTime = $validated['check_out_time'] ?? $checkIn->check_out_time ?? date('H:i:s');

            $bankToUse = $this->resolveBank($validated, $request, $checkIn->bank);

            $shiftedFrom = null;
            if ($checkIn->reservation_id) {
                $roomShift = \DB::table('room_shifts')->where('reservation_id', $checkIn->reservation_id)
                    ->orderBy('id', 'desc')
                    ->first();
                $shiftedFrom = $roomShift ? $roomShift->old_room_number : null;
            }

            if ($amountPaid > 0 && $checkIn->reservation_id && $payModeStr !== 'CREDIT') {
                $performingUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('tariff_by') ?: ($request->input('user_name') ?: ($checkIn->tariff_by ?: 'FO')));

                \App\Models\Advance::create([
                    'reservation_id' => $checkIn->reservation_id,
                    'advance_amount' => $amountPaid,
                    'date' => $checkOutDate,
                    'time' => $checkOutTime,
                    'pay_mode' => $payModeStr,
                    'bank' => $bankToUse,
                    'advance_type' => 'CHECKOUT PAY',
                    'user_name' => $performingUser,
                    'room_number' => $checkIn->room_number,
                    'shifted_from' => $shiftedFrom,
                    'guest_name' => $checkIn->check_in_guest_name,
                    'phone_no' => $checkIn->guest_phone_no,
                    'check_in_guest_name' => $checkIn->check_in_guest_name,
                    'guest_phone_no' => $checkIn->guest_phone_no,
                    'company_name' => $checkIn->company_name,
                    'booking_type' => $checkIn->booking_type,
                    'transaction_id' => $validated['transaction_id'] ?? null,
                ]);
            }

            // Calculate final balances
            // Refresh to get the advance calculated by Advance.php's booted event
            $checkIn->refresh();
            $newAdvance = $checkIn->advance_amt;
            $currentTotalGross = isset($validated['total_gross']) ? $validated['total_gross'] : $checkIn->total_gross;
            $newBalance = $currentTotalGross - $newAdvance;

            if (abs($newBalance) < 0.01) {
                $newBalance = 0;
            }

            $isCredit = ($payModeStr === 'CREDIT' || $checkIn->is_credit);

            $isLateCheckout = false;
            $isEarlyCheckout = false;
            $reqRemarksUpper = strtoupper($request->input('remarks') ?? $checkIn->remarks ?? '');
            if ($request->input('is_late_checkout') || $request->input('late_checkout') || str_contains($reqRemarksUpper, 'LATE CHECKOUT') || str_contains($reqRemarksUpper, 'LATE CHECK OUT') || str_contains($reqRemarksUpper, 'LATE CHECK-OUT')) {
                $isLateCheckout = true;
            } elseif (!empty($checkIn->original_check_out_date) && ($checkOutDate > $checkIn->original_check_out_date || ($checkOutDate == $checkIn->original_check_out_date && !empty($checkIn->original_check_out_time) && strtotime($checkOutTime) > strtotime($checkIn->original_check_out_time) + 1800))) {
                $isLateCheckout = true;
            }

            $schedCkoDate = null;
            // Use check_in_date + no_of_nights as the primary indicator (not altered during checkout)
            if (!empty($checkIn->check_in_date) && !empty($checkIn->no_of_nights) && (int)$checkIn->no_of_nights > 0) {
                // nights count from the reservation date when it is earlier than the check-in date
                $schedCkoDate = \Carbon\Carbon::parse($checkIn->stayStartDate())->addDays((int)$checkIn->no_of_nights)->format('Y-m-d');
            } elseif (!empty($checkIn->original_check_out_date)) {
                $candDate = \Carbon\Carbon::parse($checkIn->original_check_out_date)->format('Y-m-d');
                if ($candDate !== $checkOutDate) {
                    $schedCkoDate = $candDate;
                }
            }

            // Check-out time was updated (guest agreed a new time): checking out by it is a normal Check Out
            if ($schedCkoDate && $checkOutDate < $schedCkoDate && !$checkIn->hasCheckoutTimeUpdate()) {
                $isEarlyCheckout = true;
            }

            $checkoutPayType = $isEarlyCheckout ? 'Check Out (Early)' : ($isLateCheckout ? 'Late Checkout' : 'CHECKOUT PAY');
            $checkoutAdvType = $isEarlyCheckout ? 'CHECKOUT (EARLY)' : ($isLateCheckout ? 'LATE CHECKOUT' : 'CHECKOUT PAY');

            // 2. Add Standard Checkout Payment Transaction if amountPaid > 0 and not CREDIT
            if ($amountPaid > 0 && $payModeStr !== 'CREDIT') {
                $dt = \App\Models\DayAmountTransaction::create([
                    'reservation_id' => $checkIn->reservation_id,
                    'booking_id' => $checkIn->booking_id,
                    'room_number' => $checkIn->room_number ?? $validated['room_number'] ?? null,
                    'shifted_from' => $shiftedFrom,
                    'company_name' => $checkIn->company_name ?? $validated['company_name'] ?? null,
                    'guest_name' => $checkIn->check_in_guest_name ?? $validated['check_in_guest_name'] ?? null,
                    'check_in_guest_name' => $checkIn->check_in_guest_name ?? $validated['check_in_guest_name'] ?? null,
                    'guest_phone_no' => $checkIn->guest_phone_no ?? $validated['guest_phone_no'] ?? null,
                    'booking_type' => $checkIn->booking_type ?? $validated['booking_type'] ?? null,
                    'room_type' => $checkIn->room_type ?? $validated['room_type'] ?? null,
                    'payment_type' => $checkoutPayType,
                    'adv_type' => $checkoutAdvType,
                    'tariff_by' => \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('user_name') ?? 'FO'),
                    'user_name' => \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('user_name') ?? 'FO'),
                    'receipt_date' => $checkOutDate,
                    'old_amount' => $amountPaid,
                    'old_pay_mode' => $payModeStr,
                    'cash' => ($payModeStr === 'CASH') ? $amountPaid : 0,
                    'upi' => ($payModeStr === 'UPI') ? $amountPaid : 0,
                    'card' => ($payModeStr === 'CARD') ? $amountPaid : 0,
                    'cheque' => ($payModeStr === 'CHEQUE') ? $amountPaid : 0,
                    'credit' => 0,
                    'bank' => $bankToUse,
                    'date' => $checkOutDate,
                    'time' => $checkOutTime,
                    'receipt_no' => $validated['transaction_id'] ?? null,
                ]);

                if (empty($dt->receipt_no)) {
                    // Checkout payment is an advance receipt: same "Rcp-" format as the other advances
                    $rcpAmt = ((float) $amountPaid == floor((float) $amountPaid)) ? (int) $amountPaid : number_format((float) $amountPaid, 2, '.', '');
                    $dt->receipt_no = 'Rcp-' . str_pad($dt->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($payModeStr) . ' ' . $rcpAmt . '/-';
                    $dt->save();
                }
            }

            // 3. Add Credit Transaction if it's a CREDIT checkout and has positive balance
            if ($isCredit && $newBalance > 0) {
                $dt = \App\Models\DayAmountTransaction::create([
                    'reservation_id' => $checkIn->reservation_id,
                    'booking_id' => $checkIn->booking_id,
                    'room_number' => $checkIn->room_number ?? $validated['room_number'] ?? null,
                    'shifted_from' => $shiftedFrom,
                    'company_name' => $checkIn->company_name ?? $validated['company_name'] ?? null,
                    'guest_name' => $checkIn->check_in_guest_name ?? $validated['check_in_guest_name'] ?? null,
                    'check_in_guest_name' => $checkIn->check_in_guest_name ?? $validated['check_in_guest_name'] ?? null,
                    'guest_phone_no' => $checkIn->guest_phone_no ?? $validated['guest_phone_no'] ?? null,
                    'booking_type' => $checkIn->booking_type ?? $validated['booking_type'] ?? null,
                    'room_type' => $checkIn->room_type ?? $validated['room_type'] ?? null,
                    'payment_type' => $checkoutPayType,
                    'adv_type' => $checkoutAdvType,
                    'tariff_by' => \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('user_name') ?? 'FO'),
                    'user_name' => \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('user_name') ?? 'FO'),
                    'receipt_date' => $checkOutDate,
                    'old_amount' => $newBalance,
                    'old_pay_mode' => 'CREDIT',
                    'cash' => 0,
                    'upi' => 0,
                    'card' => 0,
                    'cheque' => 0,
                    'credit' => $newBalance,
                    'bank' => $bankToUse,
                    'date' => $checkOutDate,
                    'time' => $checkOutTime,
                    'receipt_no' => $validated['transaction_id'] ?? null,
                ]);

                // Credit transactions intentionally have no receipt number
            }

            // --- CREDIT LOGIC START ---
            if ($payModeStr === 'CREDIT' && $newBalance > 0) {
                \App\Models\CreditAccount::create([
                    'check_in_id' => $checkIn->id,
                    'reservation_id' => $checkIn->reservation_id,
                    // set below once the stay's invoice no is given (Print Bill on only)
                    'invoice_no' => null,
                    'guest_name' => $checkIn->check_in_guest_name,
                    'room_number' => $checkIn->room_number,
                    'company_name' => $request->input('credit_company') ?? $checkIn->credit_company,
                    'booking_id' => $checkIn->booking_id,
                    'phone_no' => $checkIn->guest_phone_no,
                    'check_in_date' => $checkIn->check_in_date,
                    'check_out_date' => $checkIn->check_out_date,
                    'check_in_time' => date('H:i:s'), // Default to now if not tracked separately
                    'check_out_time' => date('H:i:s'),
                    'pax' => $checkIn->no_of_guests ?? 0,
                    'room_type' => $checkIn->room_type,
                    'booking_type' => $checkIn->booking_type,
                    'tariff' => $checkIn->room_charges ?? 0,
                    'nights' => $checkIn->no_of_nights ?? 1,
                    'total_rent' => $checkIn->total_gross ?? 0,
                    'total_tax' => $checkIn->total_tax ?? 0,
                    'total_bill' => $checkIn->total_charges,
                    'advance_paid' => $newAdvance,
                    'paid_amount' => 0,
                    'balance_amount' => $newBalance,
                    'status' => 'PENDING',
                    'date' => date('Y-m-d'),
                ]);
            }
            // --- CREDIT LOGIC END ---

            $performingUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('tariff_by') ?: ($request->input('user_name') ?: ($checkIn->tariff_by ?: 'FO')));

            $isCredit = ($payModeStr === 'CREDIT' || $checkIn->is_credit);
            $updateData = [
                'status' => 'Checked-Out',
                'check_out_date' => $checkOutDate,
                'check_out_time' => $checkOutTime,
                'original_check_out_date' => $checkOutDate,
                'original_check_out_time' => $checkOutTime,
                'tariff_by' => $performingUser,
                'advance_amt' => $newAdvance,
                'balance_amt' => $isCredit ? 0 : $newBalance,
                'credit' => $isCredit ? $newBalance : 0,
                'is_credit' => $isCredit,
                'pay_mode' => $payModeStr,
                'credit_company' => $request->input('credit_company') ?? $checkIn->credit_company,
                'remarks' => $request->input('remarks') ?? $checkIn->remarks,
            ];

            if (isset($validated['check_out_date'])) {
                $updateData['check_out_date'] = $validated['check_out_date'];
                $updateData['original_check_out_date'] = $validated['check_out_date'];
            }
            if (isset($validated['check_out_time'])) {
                $updateData['check_out_time'] = $validated['check_out_time'];
                $updateData['original_check_out_time'] = $validated['check_out_time'];
            }
            if (isset($validated['no_of_nights'])) $updateData['no_of_nights'] = $validated['no_of_nights'];
            if (isset($validated['total_gross'])) $updateData['total_gross'] = $validated['total_gross'];
            if (isset($validated['total_tax'])) $updateData['total_tax'] = $validated['total_tax'];
            if (isset($validated['total_charges'])) $updateData['total_charges'] = $validated['total_charges'];
            if (isset($validated['room_charges'])) $updateData['room_charges'] = $validated['room_charges'];

            $checkIn->update($updateData);

            // Assign sequential invoice number if print_bill is true and not already assigned
            if ($checkIn->print_bill && empty($checkIn->invoice_no)) {
                $checkIn->invoice_no = (new ReportController)->generateInvoiceNo('HOV');
                $checkIn->save();
            }
            // The stay's credit rows carry its real invoice no (Print Bill on), or none
            \App\Models\CreditAccount::where('check_in_id', $checkIn->id)
                ->update(['invoice_no' => $checkIn->print_bill ? ($checkIn->invoice_no ?: null) : null]);

            // Sync to RoomWiseLedger to update status to Checked-Out
            \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);

            $reservationId = $checkIn->reservation_id;

            // 1. Handle Today's Slot: Split Guest Stay and NOTREADY/IN PROGRESS NOT READY status
            $today = date('Y-m-d');
            $now = date('H:i:s');

            $currentSlot = \App\Models\RoomMaster::where('room_id', $checkIn->room_id)
                ->where('date', $today)
                ->where(function ($q) use ($reservationId, $checkIn) {
                    if ($reservationId)
                        $q->where('reservation_id', $reservationId);
                    else
                        $q->where('guest_name', $checkIn->check_in_guest_name);
                })
                ->first();

            // Check if there is an active Maintenance record for this room
            $priorityIssue = \App\Models\Maintenance::getPriorityIssue($checkIn->room_id);
            
            if ($priorityIssue) {
                if (in_array(strtoupper($priorityIssue->status), ['IN PROGRESS', 'IN PROGRESS AVAILABLE', 'IN PROGRESS NOT READY'])) {
                    $checkoutStatus = 'IN PROGRESS NOT READY';
                    $checkoutGuestName = 'In Progress Not Ready: Active Minor Complaint';
                } else {
                    $checkoutStatus = $priorityIssue->status;
                    $checkoutGuestName = 'Under Maintenance: ' . $priorityIssue->remark;
                }
            } else {
                $checkoutStatus = 'NOTREADY';
                $checkoutGuestName = '';
            }

            if ($currentSlot) {
                // End the guest's slot at current time
                $currentSlot->update(['end_time' => $now]);

                // Create a NEW slot for the remainder of today
                \App\Models\RoomMaster::create([
                    'room_id' => $checkIn->room_id,
                    'room_number' => $checkIn->room_number,
                    'status' => $checkoutStatus,
                    'date' => $today,
                    'start_time' => $now,
                    'end_time' => '23:59:59',
                    'guest_name' => $checkoutGuestName,
                    'reservation_id' => null
                ]);
            }

            // Also delete any background 'AVAILABLE' or 'IN PROGRESS AVAILABLE' slots for today and future dates
            \App\Models\RoomMaster::where('room_id', $checkIn->room_id)
                ->where('date', '>=', $today)
                ->whereIn('status', ['AVAILABLE', 'Available', 'READY', 'IN PROGRESS AVAILABLE'])
                ->delete();

            // 2. Handle Future Slots: Change tomorrow onwards
            \App\Models\RoomMaster::where('room_id', $checkIn->room_id)
                ->where('date', '>', $today)
                ->where(function ($q) use ($reservationId, $checkIn) {
                    if ($reservationId) {
                        $q->where('reservation_id', $reservationId);
                    } else {
                        $q->whereNull('reservation_id')
                            ->where('guest_name', $checkIn->check_in_guest_name);
                    }
                })
                ->update([
                    'status' => $checkoutStatus,
                    'guest_name' => $checkoutGuestName,
                    'reservation_id' => null
                ]);

            // Sync parent Reservation status
            $parentReservation = null;
            $parentClosed = false;
            if ($reservationId) {
                $parentReservation = \App\Models\Reservation::find($reservationId);
                // The reservation's pending rooms were closed as No Show / Cancelled / Refund / Deleted: that
                // status describes those rooms and must survive a later checkout of another room of the group
                $parentClosed = $parentReservation && in_array(
                    strtoupper(trim((string) $parentReservation->status)),
                    ['NO SHOW', 'NOSHOW', 'CANCELLED', 'CANCEL', 'RESERVATION CANCELLED', 'REFUND', 'RESERVATION REFUND', 'DELETED', 'DELETE']
                );
            }
            if ($reservationId && $parentReservation && !$parentClosed) {
                $hasRemainingReserved = RoomMaster::where('reservation_id', $reservationId)
                    ->whereIn('status', ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED'])
                    ->exists();

                $hasActiveCheckIns = CheckIn::where('reservation_id', $reservationId)
                    ->where('status', 'Checked-In')
                    ->exists();

                if (!$hasRemainingReserved && !$hasActiveCheckIns) {
                    $parentReservation->update(['status' => 'Checked-Out']);
                } else {
                    $parentReservation->update(['status' => 'Partially Checked-Out']);
                }
            }

            \Illuminate\Support\Facades\DB::commit();

            // Auto-complete any pending checkout request for this check-in
            \App\Models\CheckoutRequest::where('check_in_id', $checkIn->id)
                ->where('status', 'PENDING')
                ->update([
                    'status' => 'COMPLETED',
                    'completed_by' => \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : 'Admin',
                    'completed_at' => now(),
                ]);

            return $this->appendExtraData($checkIn->fresh());

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * List all currently occupied rooms.
     */
    public function occupiedRooms()
    {
        $occupied = CheckIn::where('status', 'Checked-In')->get();
        return response()->json([
            'count' => $occupied->count(),
            'data' => $occupied
        ]);
    }

    /**
     * Get the most recent checkout record for a room to pre-fill rollback form.
     */
    public function getLastCheckoutDetails($roomId)
    {
        $lastCheckout = CheckIn::where('room_id', $roomId)
            ->where('status', 'Checked-Out')
            ->orderBy('updated_at', 'desc')
            ->first();

        if (!$lastCheckout) {
            return response()->json(['message' => 'No recent checkout found for this room'], 404);
        }

        return $this->appendExtraData($lastCheckout);
    }

    /**
     * Rollback a checkout and optionally extend the stay.
     */
    public function rollbackAndExtendStay(Request $request, CheckIn $checkIn)
    {
        // 1. Status Check
        if (strtoupper($checkIn->status) !== 'CHECKED-OUT') {
            return response()->json(['error' => 'Only checked-out records can be rolled back'], 400);
        }

        // Basic validation for dates and counts (Optional: use existing values if body is empty for 'mistake checkout' case)
        $validated = $request->validate([
            'check_out_date' => 'sometimes|date',
            'no_of_nights' => 'sometimes|integer',
            'total_gross' => 'nullable|numeric',
            'advance_amt' => 'nullable|numeric',
            'balance_amt' => 'nullable|numeric',
        ]);

        \DB::beginTransaction();
        try {
            $performingUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : ($request->input('tariff_by') ?: ($checkIn->tariff_by ?: 'ADMIN'));

            // 2. UPDATING CHECK-IN RECORD (RE-OPENING)
            $checkIn->update(array_merge($request->all(), [
                'status' => 'Checked-In',
                'tariff_by' => $performingUser
            ]));

            // CLEANUP CHECKOUT PAYMENTS
            $advanceQuery = \App\Models\Advance::where('advance_type', 'CHECKOUT PAY')
                ->where('guest_name', $checkIn->check_in_guest_name)
                ->where('date', '>=', $checkIn->check_in_date);

            // Every checkout payment / credit row of the stay: CHECKOUT PAY, Check Out (Early), Late Checkout.
            // Only 'CHECKOUT PAY' was deleted before, so an early / late checkout's row (e.g. its credit)
            // stayed in Day Amount Transactions after the rollback.
            $dayAmountQuery = \App\Models\DayAmountTransaction::whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(TRIM(payment_type))'), [
                    'CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT',
                    'CHECK OUT (EARLY)', 'CHECKOUT (EARLY)', 'CHECK OUT(EARLY)',
                    'LATE CHECKOUT', 'LATE CHECK OUT',
                ])
                ->where('guest_name', $checkIn->check_in_guest_name)
                ->where('date', '>=', $checkIn->check_in_date);

            if ($checkIn->reservation_id) {
                $advanceQuery->where('reservation_id', $checkIn->reservation_id);
                $dayAmountQuery->where('reservation_id', $checkIn->reservation_id);
                // Multi-room reservation: this room's checkout rows only, not the other rooms'
                if (CheckIn::where('reservation_id', $checkIn->reservation_id)->count() > 1) {
                    $dayAmountQuery->where('room_number', (string) $checkIn->room_number);
                }
            } else {
                $advanceQuery->where('room_number', $checkIn->room_number);
                $dayAmountQuery->where('room_number', $checkIn->room_number);
            }
            
            $advancesToDelete = $advanceQuery->get();
            foreach ($advancesToDelete as $adv) {
                $adv->delete();
            }
            $dayAmountQuery->delete();

            // Create Rollback audit transaction for User Date-Wise Entry Report
            \App\Models\DayAmountTransaction::create([
                'reservation_id'      => $checkIn->reservation_id,
                'booking_id'          => $checkIn->booking_id,
                'room_number'         => $checkIn->room_number,
                'company_name'        => $checkIn->company_name,
                'guest_name'          => $checkIn->check_in_guest_name,
                'check_in_guest_name' => $checkIn->check_in_guest_name,
                'guest_phone_no'      => $checkIn->guest_phone_no,
                'booking_type'        => $checkIn->booking_type,
                'room_type'           => $checkIn->room_type,
                'payment_type'        => 'ROLLBACK CHECKOUT',
                'adv_type'            => 'ROLLBACK CHECKOUT',
                'tariff_by'           => $performingUser,
                'user_name'           => $performingUser,
                'receipt_date'        => date('Y-m-d'),
                'old_amount'          => 0,
                'old_pay_mode'        => 'CASH',
                'cash'                => 0,
                'upi'                 => 0,
                'card'                => 0,
                'cheque'              => 0,
                'credit'              => 0,
                'date'                => date('Y-m-d'),
                'time'                => date('H:i:s'),
            ]);

            // Also reset the checkIn credit field to 0, because it was a checkout credit
            // The is_credit flag remains untouched, but the numerical credit amount from checkout should be cleared
            $checkIn->update(['credit' => 0]);

            // 3. ROOM MASTER CLEANUP & RESTORATION
            // Delete NOTREADY slots created during checkout for this room from today onwards
            \App\Models\RoomMaster::where('room_id', $checkIn->room_id)
                ->where('date', '>=', date('Y-m-d'))
                ->where('status', 'NOTREADY')
                ->delete();

            // Restore/Update guest slots
            $startDate = new \DateTime($checkIn->check_in_date);
            $endDate = new \DateTime($checkIn->check_out_date);
            $interval = new \DateInterval('P1D');
            $endForLoop = (clone $endDate)->modify('+1 day');
            $dateRange = new \DatePeriod($startDate, $interval, $endForLoop);

            $roomType = strtoupper(($checkIn->room_type ?? '') . ' ' . ($checkIn->booking_type ?? '')); // AC / NON AC is in booking_type
            $newStatus = (strpos($roomType, 'NON AC') !== false) ? 'CHECK IN NON AC' : 'CHECK IN AC';

            foreach ($dateRange as $date) {
                $dateStr = $date->format('Y-m-d');

                \App\Models\RoomMaster::updateOrCreate(
                    [
                        'room_id' => $checkIn->room_id,
                        'date' => $dateStr,
                        'reservation_id' => $checkIn->reservation_id
                    ],
                    [
                        'room_number' => $checkIn->room_number,
                        'status' => $newStatus,
                        'guest_name' => $checkIn->check_in_guest_name,
                        'start_time' => ($dateStr === $checkIn->check_in_date) ? '12:00:00' : '00:00:00',
                        'end_time' => '23:59:59',
                    ]
                );
            }

            // 4. Reservation Sync
            if ($checkIn->reservation_id) {
                \App\Models\Reservation::where('id', $checkIn->reservation_id)
                    ->update(['status' => 'Checked-In']);
            }

            // 5. LEDGER SYNC
            \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);

            \DB::commit();
            return $this->appendExtraData($checkIn->fresh());

        } catch (\Exception $e) {
            \DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Update room number in related tables when a room shift occurs.
     */
    private function updateRelatedRoomRecords(CheckIn $checkIn, $oldRoomNumber, $newRoomId, $newRoomNumber)
    {
        $reservationId = $checkIn->reservation_id;

        // 1. Update GuestAdditionalService
        \App\Models\GuestAdditionalService::where('check_in_id', $checkIn->id)
            ->orWhere(function ($q) use ($reservationId, $oldRoomNumber) {
                if ($reservationId && $oldRoomNumber) {
                    $q->where('reservation_id', $reservationId)->where('room_number', $oldRoomNumber);
                }
            })
            ->update(['room_number' => $newRoomNumber]);

        // 2. Update DayAmountTransaction
        \App\Models\DayAmountTransaction::where(function ($q) use ($reservationId, $oldRoomNumber, $checkIn) {
            if ($reservationId) {
                $q->where('reservation_id', $reservationId)
                    ->where(function ($sq) use ($oldRoomNumber) {
                        $sq->where('room_number', $oldRoomNumber)
                            ->orWhereNull('room_number')
                            ->orWhere('room_number', '');
                    });
            } else {
                $q->where('room_number', $oldRoomNumber)
                    ->where('guest_name', $checkIn->check_in_guest_name)
                    ->where('date', '>=', $checkIn->check_in_date);
            }
        })->update([
            'room_number' => $newRoomNumber,
            'shifted_from' => $oldRoomNumber
        ]);

        // 3. Update Advance
        \App\Models\Advance::where(function ($q) use ($reservationId, $oldRoomNumber, $checkIn) {
            if ($reservationId) {
                $q->where('reservation_id', $reservationId)
                    ->where(function ($sq) use ($oldRoomNumber) {
                        $sq->where('room_number', $oldRoomNumber)
                            ->orWhereNull('room_number')
                            ->orWhere('room_number', '');
                    });
            } else {
                $q->where('room_number', $oldRoomNumber)
                    ->where('guest_name', $checkIn->check_in_guest_name);
            }
        })->update([
            'room_number' => $newRoomNumber,
            'shifted_from' => $oldRoomNumber
        ]);

        // 4. Update Reservation if linked
        if ($reservationId) {
            \App\Models\Reservation::where('id', $reservationId)->update([
                'room_id' => $newRoomId,
                'room_number' => $newRoomNumber
            ]);
        }

        // 5. Re-sync RoomWiseLedger so updated room_number services & payments reflect in ledger
        \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);

        // 6. Update GuestImage record if exists FOR OLD ROOM ONLY
        $phoneNo = $checkIn->guest_phone_no ?? $checkIn->booking_phone_no;
        if (!empty($oldRoomNumber)) {
            \App\Models\GuestImage::where('room_number', $oldRoomNumber)
                ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT'])
                ->update([
                    'room_number' => $newRoomNumber,
                    'status'      => 'Checked-In',
                    'guest_name'  => $checkIn->check_in_guest_name ?? $checkIn->booking_guest_name,
                    'company_name' => $checkIn->company_name,
                    'booking_id'  => $checkIn->booking_id,
                ]);
        }
    }

    /**
     * Dedicated API for calculation preview (Calculator).
     * Does not save to database.
     */
    public function calculate(Request $request)
    {
        // Inputs
        $roomChargesPerNight = $request->input('room_charges_per_night');
        $inputGross = $request->input('total_gross');
        $inputCharges = $request->input('total_charges');
        $nights = max(1, (int) ($request->input('no_of_nights') ?? 1));

        // Handle boolean flag for include_tax
        $rawIncludeTax = $request->input('include_tax');
        $includeTax = false; // Default to exclusive tax if not specified
        if ($request->has('include_tax')) {
            $includeTax = ($rawIncludeTax === 'true' || $rawIncludeTax === true || $rawIncludeTax === 1 || $rawIncludeTax === '1');
        }

        // Get Tax Percentage
        $taxRecord = \App\Models\Tax::first();
        $taxPercentage = $taxRecord ? (float) $taxRecord->tax_value : 0;

        // Auto-calculate nights if dates provided
        if ($request->filled('check_in_date') && $request->filled('check_out_date')) {
            $d1 = new \DateTime($request->check_in_date);
            $d2 = new \DateTime($request->check_out_date);
            $diff = $d1->diff($d2);
            $nights = max(1, $diff->days);
        }

        // Logic Selection
        if ($roomChargesPerNight !== null) {
            $rate = (float) $roomChargesPerNight;

            if ($includeTax) {
                // INCLUSIVE: rate is the gross per night
                $gross = round($rate * $nights, 2);
                $totalTax = round($gross * ($taxPercentage / (100 + $taxPercentage)), 2);
                $totalCharges = $gross - $totalTax;
            } else {
                // EXCLUSIVE: rate is the base per night
                $totalCharges = round($rate * $nights, 2);
                $gross = round($totalCharges * ((100 + $taxPercentage) / 100));
                $totalTax = round($gross - $totalCharges, 2);
            }
        } elseif ($inputGross !== null) {
            // BACK-CALCULATE from Gross
            $gross = round((float) $inputGross, 2);
            $totalTax = round($gross * ($taxPercentage / (100 + $taxPercentage)), 2);
            $totalCharges = $gross - $totalTax;
        } elseif ($inputCharges !== null) {
            // CALCULATE from base (Backward compatibility)
            $totalCharges = round((float) $inputCharges, 2);
            if ($includeTax) {
                // If they say "include tax" on a base amount, it's ambiguous, 
                // but usually means the amount provided is already inclusive.
                $gross = $totalCharges;
                $totalTax = round($gross * ($taxPercentage / (100 + $taxPercentage)), 2);
                $totalCharges = $gross - $totalTax;
            } else {
                $gross = round($totalCharges * ((100 + $taxPercentage) / 100));
                $totalTax = round($gross - $totalCharges, 2);
            }
        } else {
            return response()->json([
                'error' => 'Please provide room_charges_per_night, total_gross or total_charges',
                'debug_input' => $request->all()
            ], 422);
        }

        return response()->json([
            'room_charges_per_night' => (float) round($totalCharges / $nights, 2),
            'no_of_nights' => $nights,
            'total_charges' => round($totalCharges, 2),
            'total_tax' => round($totalTax, 2),
            'total_gross' => round($gross, 2),
            'tax_percentage' => $taxPercentage,
            'is_inclusive' => $includeTax,
            'debug_notice' => ($request->check_in_date === $request->check_out_date) ? "Same day stay: Night count adjusted to 1 for billing." : null
        ]);
    }
    public function validateGuestsCount(Request $request)
    {
        $validated = $request->validate([
            'reservation_id' => 'required|exists:reservations,id',
            'room_number' => 'required|string',
            'guests_count' => 'required|integer|min:1',
            'room_capacity' => 'nullable|integer|min:1', // Default to 3 if not provided
        ]);

        $reservationId = $validated['reservation_id'];
        $roomNumber = $validated['room_number'];
        $guestsCount = (int)$validated['guests_count'];
        $roomCapacity = (int)($validated['room_capacity'] ?? 3);

        $reservation = \App\Models\Reservation::findOrFail($reservationId);
        
        // Each check-in takes its room and guests off the reservation, so no_of_persons / no_of_rooms already
        // hold what is still to come (6 booked, 2 + 1 checked in -> 3 persons, 1 room left). Work in those
        // pending numbers; subtracting the other check-ins' guests again said "Only 0 person(s) left".
        $totalPersons = (int)$reservation->no_of_persons;
        $totalRooms = max(1, (int)$reservation->no_of_rooms);

        // Re-validating a room that is already checked in: its guests / room are not on the reservation any more
        $thisRoomCheckIn = \App\Models\CheckIn::where('reservation_id', $reservationId)
            ->where('room_number', $roomNumber)
            ->latest('id')
            ->first();
        if ($thisRoomCheckIn) {
            $totalPersons += (int)$thisRoomCheckIn->no_of_guests;
            $totalRooms += 1;
        }

        // other check-ins are already off the pending numbers
        $checkedInRoomsCount = 0;
        $checkedInGuestsSum = 0;
        
        // 1. Basic capacity check
        if ($guestsCount > $roomCapacity) {
            return response()->json([
                'is_valid' => false,
                'message' => "Cannot exceed maximum room capacity of {$roomCapacity} persons per room."
            ], 422);
        }
        
        // 2. Exceeding total reservation persons
        if (($checkedInGuestsSum + $guestsCount) > $totalPersons) {
            $remainingAllowed = max(0, $totalPersons - $checkedInGuestsSum);
            return response()->json([
                'is_valid' => false,
                'message' => "Only {$remainingAllowed} person(s) left in this reservation. Cannot allow {$guestsCount}."
            ], 422);
        }
        
        // 3. Ensuring remaining persons can fit in remaining rooms
        $remainingPersonsAfterThis = $totalPersons - ($checkedInGuestsSum + $guestsCount);
        $remainingRoomsAfterThis = max(0, $totalRooms - ($checkedInRoomsCount + 1));

        if ($remainingRoomsAfterThis > 0) {
            // Check TOO MANY persons for remaining rooms (overflow)
            $capacityOfRemainingRooms = $remainingRoomsAfterThis * $roomCapacity;
            if ($remainingPersonsAfterThis > $capacityOfRemainingRooms) {
                return response()->json([
                    'is_valid' => false,
                    'message' => "If you allow {$guestsCount} here, the remaining {$remainingPersonsAfterThis} persons cannot fit into the remaining {$remainingRoomsAfterThis} room(s) (Max capacity: {$capacityOfRemainingRooms}). Please reduce persons in this room."
                ], 422);
            }

            // Check TOO FEW persons for remaining rooms (each room needs at least 1)
            if ($remainingPersonsAfterThis < $remainingRoomsAfterThis) {
                $maxAllowedHere = $totalPersons - $checkedInGuestsSum - $remainingRoomsAfterThis;
                return response()->json([
                    'is_valid' => false,
                    'message' => "Cannot assign {$guestsCount} persons to this room. Remaining {$remainingRoomsAfterThis} room(s) would have no persons. Maximum allowed here is {$maxAllowedHere}."
                ], 422);
            }
        }

        return response()->json([
            'is_valid' => true,
            'message' => 'Valid guest count.'
        ]);
    }

    public function remainingCheckIns(Request $request)
    {
        $validated = $request->validate([
            'reservation_id' => 'required|exists:reservations,id',
        ]);

        $reservationId = $validated['reservation_id'];
        $reservation = \App\Models\Reservation::findOrFail($reservationId);

        $totalPersons = (int) $reservation->no_of_persons;

        // All rooms associated with this reservation
        $totalRooms = \App\Models\RoomMaster::where('reservation_id', $reservationId)
            ->pluck('room_number')
            ->unique()
            ->values();

        // Already checked-in rooms and persons
        $checkedInList = \App\Models\CheckIn::where('reservation_id', $reservationId)
            ->whereIn('status', ['CHECKED-IN', 'CHECKED-OUT'])
            ->get(['id', 'room_number', 'no_of_guests', 'status', 'check_in_guest_name']);

        $checkedInPersons = (int) $checkedInList->whereIn('status', ['CHECKED-IN', 'CHECKED-OUT'])->sum('no_of_guests');
        $activeCheckIns   = $checkedInList->where('status', 'CHECKED-IN');
        $checkedInRooms   = $activeCheckIns->pluck('room_number')->unique()->values();

        // Remaining rooms (not yet checked-in)
        $remainingRooms = $totalRooms->diff($checkedInRooms)->values();

        // no_of_persons already holds the persons still to come (each check-in takes its guests off),
        // so the booking total = still to come + checked in
        $remainingPersons = max(0, $totalPersons);
        $totalPersons = $remainingPersons + $checkedInPersons;

        return response()->json([
            'reservation_id'       => $reservationId,
            'guest_name'           => $reservation->guest_name,
            'booking_id'           => $reservation->booking_id,
            'total_persons'        => $totalPersons,
            'checked_in_persons'   => $checkedInPersons,
            'remaining_persons'    => $remainingPersons,
            'total_rooms'          => $totalRooms->count(),
            'checked_in_rooms'     => $checkedInRooms->count(),
            'remaining_rooms'      => $remainingRooms->count(),
            'remaining_rooms_list' => $remainingRooms,
            // rooms still to be checked in (no_of_rooms holds what is still to come, even when rooms aren't assigned)
            'rooms_to_come'        => max(0, (int) $reservation->no_of_rooms),
            'checked_in_details'   => $activeCheckIns->values(),
        ]);
    }
}


