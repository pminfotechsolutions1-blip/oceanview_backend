<?php

namespace App\Http\Controllers;

use App\Models\Advance;
use Illuminate\Http\Request;

class AdvanceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = Advance::with('reservation');

        $period = $request->get('period');
        
        if ($period === 'yesterday') {
            $query->where('date', date('Y-m-d', strtotime('-1 day')));
        } elseif ($period === 'this_month') {
            $query->where('date', '>=', date('Y-m-01'))->where('date', '<=', date('Y-m-d'));
        } elseif ($period === 'today') {
            $query->where('date', date('Y-m-d'));
        } elseif ($request->filled('from') && $request->filled('to')) {
            $query->where('date', '>=', $request->from)->where('date', '<=', $request->to);
        } elseif ($request->filled('from_date') && $request->filled('to_date')) {
            $query->where('date', '>=', $request->from_date)->where('date', '<=', $request->to_date);
        } elseif ($request->filled('date')) {
            $query->where('date', $request->date);
        }

        if ($request->filled('reservation_id')) {
            $reservationId = $request->reservation_id;
            $reservation = \App\Models\Reservation::find($reservationId);
            
            if ($reservation) {
                $pendingRooms = array_map('trim', explode(',', $reservation->room_number ?? ''));
                
                $query->where('reservation_id', $reservationId)
                      ->where(function($q) use ($pendingRooms) {
                          // Include generic/shared advances
                          $q->whereNull('room_number')
                            ->orWhere('room_number', '')
                            ->orWhere('room_number', 'LIKE', '%,%')
                            ->orWhere('advance_type', 'LIKE', '%Reservation%');
                            
                          // Include specific advances for rooms still pending
                          if (!empty($pendingRooms)) {
                              foreach ($pendingRooms as $room) {
                                  if (!empty($room)) {
                                      $q->orWhere('room_number', $room);
                                  }
                              }
                          }
                      });
            } else {
                $query->where('reservation_id', $reservationId);
            }
        }
        
        $advances = $query->orderBy('id', 'desc')->get();

        $resCheckIns = ($request->filled('reservation_id') && isset($reservation)) ? \App\Models\CheckIn::where('reservation_id', $reservationId)->get() : collect();
        $checkedInCount = $resCheckIns->count();
        $pendingCount = isset($reservation) ? $reservation->no_of_rooms : 0;
        $originalCount = max(1, $checkedInCount + $pendingCount);

        foreach ($advances as $adv) {
            if (empty($adv->user_name)) {
                $adv->user_name = $adv->reservation->tariff_by ?? $adv->reservation->reserved_username ?? 'FO';
            }

            if ($request->filled('reservation_id') && isset($reservation)) {
                $isShared = empty($adv->room_number) || strpos($adv->room_number, ',') !== false || stripos($adv->advance_type, 'Reservation') !== false;
                if ($isShared && $originalCount > 1) {
                    // rooms already checked in when it was paid get no share (Advance::sharedSplit)
                    [$splitRooms] = Advance::sharedSplit($adv, $resCheckIns, $originalCount);
                    $adv->advance_amount = round((float)$adv->advance_amount / $splitRooms * $pendingCount, 2);
                }
            }
        }

        return response()->json($advances);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'reservation_id' => 'required|exists:reservations,id',
            'advance_amount' => 'required|numeric|min:0',
            'date' => 'nullable|date',
            'time' => 'nullable|string',
            'pay_mode' => 'nullable|string',
            'bank' => 'nullable|string',
            'bank_name' => 'nullable|string',
            'account_name' => 'nullable|string',
            'advance_type' => 'nullable|string',
            'user_name' => 'nullable|string',
            'room_number' => 'nullable|string',
            'guest_name' => 'nullable|string',
            'phone_no' => 'nullable|string',
            'company_name' => 'nullable|string',
            'booking_type' => 'nullable|string',
            'room_type' => 'nullable|string',
            'food_plan' => 'nullable|string',
            'booking_id' => 'nullable|string',
            'total_gross_amt' => 'nullable|numeric',
        ]);

        $validated['bank'] = $this->resolveBank($validated, $request, null);

        if (empty($validated['date'])) {
            $validated['date'] = date('Y-m-d');
        }
        
        if (empty($validated['time'])) {
            $validated['time'] = date('H:i:s');
        }

        if (empty($validated['user_name'])) {
            $validated['user_name'] = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : 'Admin';
        }

        $reservation = \App\Models\Reservation::findOrFail($validated['reservation_id']);
        
        // Find active check-in if it exists to get the actual guest name
        $activeCheckIn = \App\Models\CheckIn::where('reservation_id', $reservation->id)
            ->where('room_number', $validated['room_number'] ?? $reservation->room_number)
            ->where('status', 'Checked-In')
            ->first();

        // Auto-fill missing fields, prioritize active check-in details
        $validated['room_number'] = $validated['room_number'] ?? $reservation->room_number;
        $validated['guest_name'] = $validated['guest_name'] ?? ($activeCheckIn ? $activeCheckIn->check_in_guest_name : $reservation->guest_name);
        $validated['phone_no'] = $validated['phone_no'] ?? ($activeCheckIn ? $activeCheckIn->guest_phone_no : $reservation->phone_no);
        $validated['company_name'] = $validated['company_name'] ?? ($activeCheckIn ? $activeCheckIn->company_name : $reservation->company_name);
        $validated['booking_type'] = $validated['booking_type'] ?? ($activeCheckIn ? $activeCheckIn->booking_type : $reservation->booking_type);
        $validated['room_type'] = $validated['room_type'] ?? ($activeCheckIn ? $activeCheckIn->room_type : ($reservation->room_type ?? null));
        $validated['food_plan'] = $validated['food_plan'] ?? ($activeCheckIn ? $activeCheckIn->ep_cp_plan : ($reservation->ep_cp_plan ?? null));
        $validated['booking_id'] = $validated['booking_id'] ?? ($activeCheckIn ? $activeCheckIn->booking_id : ($reservation->booking_id ?? null));
        $validated['check_in_guest_name'] = $validated['check_in_guest_name'] ?? ($activeCheckIn ? $activeCheckIn->check_in_guest_name : $reservation->guest_name);
        $validated['guest_phone_no'] = $validated['guest_phone_no'] ?? ($activeCheckIn ? $activeCheckIn->guest_phone_no : $reservation->phone_no);

        // Check if there was a previous room shift for this reservation to carry over shifted_from
        $roomShift = \DB::table('room_shifts')->where('reservation_id', $reservation->id)
            ->orderBy('id', 'desc')
            ->first();
        $shiftedFrom = $roomShift ? $roomShift->old_room_number : null;

        $validated['shifted_from'] = $shiftedFrom;
        // A payment taken for one chosen room is that room's own (ROOM ADVANCE), never split across the
        // reservation's rooms. Without a chosen room (e.g. from the reservation form) the type is kept.
        if ($request->filled('room_number') && !empty($validated['advance_type'])) {
            $validated['advance_type'] = Advance::typeForRoomPayment($reservation->id, $validated['room_number'], $validated['advance_type']);
        }
        $advance = Advance::create($validated);

        // 2. Sync with DayAmountTransaction Report (Create one entry for the total payment)
        $amt = $validated['advance_amount'];
        $payMode = $validated['pay_mode'] ?? 'Cash';

        $transaction = \App\Models\DayAmountTransaction::create([
            'reservation_id'      => $reservation->id,
            'booking_id'          => $validated['booking_id'] ?? $reservation->booking_id ?? null,
            'phone_number'        => $reservation->phone_no ?? null,
            'room_number'         => $validated['room_number'] ?? $reservation->room_number ?? null,
            'shifted_from'        => $shiftedFrom,
            'company_name'        => $advance->company_name ?? $validated['company_name'] ?? $reservation->company_name ?? null,
            'guest_name'          => $advance->guest_name ?? $validated['guest_name'] ?? $reservation->guest_name ?? null,
            'check_in_guest_name' => $advance->check_in_guest_name ?? $validated['check_in_guest_name'] ?? $reservation->guest_name ?? null,
            'guest_phone_no'      => $advance->guest_phone_no ?? $validated['guest_phone_no'] ?? $reservation->phone_no ?? null,
            'booking_type'        => $validated['booking_type'] ?? $advance->booking_type ?? $reservation->booking_type ?? null,
            'room_type'           => $validated['room_type'] ?? $reservation->room_type ?? null,
            'payment_type'        => strtoupper($validated['advance_type'] ?? 'ROOM ADVANCE'),
            'user_name'           => $validated['user_name'],
            'bank'                => $validated['bank'] ?? null,
            'date'                => $validated['date'],
            'time'                => $validated['time'],
            'receipt_date'        => $validated['date'],
            'adv_type'            => strtoupper($validated['advance_type'] ?? 'ADV'),
            'tariff_by'           => $validated['tariff_by'] ?? $validated['user_name'],
            'total_gross'         => $activeCheckIn->total_gross ?? $reservation->total_gross_amt ?? $validated['total_gross_amt'] ?? null,
            'old_amount'          => $amt,
            'old_pay_mode'        => strtoupper($payMode),
            'cash'                => (strtoupper($payMode) === 'CASH')   ? $amt : null,
            'upi'                 => (strtoupper($payMode) === 'UPI')    ? $amt : null,
            'card'                => (strtoupper($payMode) === 'CARD')   ? $amt : null,
            'credit'              => (strtoupper($payMode) === 'CREDIT') ? $amt : null,
            'cheque'              => (strtoupper($payMode) === 'CHEQUE') ? $amt : null,
        ]);


        $transaction->receipt_no = 'Rcp-' . str_pad($transaction->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($payMode) . ' ' . $amt . '/-';
        $transaction->save();

        if (class_exists('\App\Models\RoomWiseLedger')) {
            $checkInsToSync = \App\Models\CheckIn::where('reservation_id', $reservation->id)->get();
            foreach ($checkInsToSync as $ciSync) {
                \App\Models\RoomWiseLedger::syncFromCheckIn($ciSync->id);
            }
        }

        return response()->json($advance, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Advance $advance)
    {
        return response()->json($advance->load('reservation'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Advance $advance)
    {
        $validated = $request->validate([
            'reservation_id' => 'sometimes|exists:reservations,id',
            'advance_amount' => 'sometimes|numeric|min:0',
            'date'           => 'nullable|date',
            'time'           => 'nullable|string',
            'pay_mode'       => 'nullable|string',
            'bank'           => 'nullable|string',
            'bank_name'      => 'nullable|string',
            'account_name'   => 'nullable|string',
            'advance_type'   => 'nullable|string',
            'user_name'      => 'nullable|string',
            'room_number'    => 'nullable|string',
            'booking_type'   => 'nullable|string',
            'room_type'      => 'nullable|string',
            'tariff_by'      => 'nullable|string',
            'receipt_date'   => 'nullable|date',
        ]);

        $validated['bank'] = $this->resolveBank($validated, $request, $advance->bank);

        // An advance stays on the day it was taken: an edit never moves it to another date
        if (!empty($advance->date)) {
            unset($validated['date'], $validated['receipt_date']);
        }

        // One room's payment changed to a "Reservation" type stays that room's ROOM ADVANCE (see
        // Advance::typeForRoomPayment); an unchanged type is left as it is
        if (!empty($validated['advance_type'])
            && strtoupper(trim($validated['advance_type'])) !== strtoupper(trim((string) $advance->advance_type))) {
            $validated['advance_type'] = Advance::typeForRoomPayment(
                $validated['reservation_id'] ?? $advance->reservation_id,
                $validated['room_number'] ?? $advance->room_number,
                $validated['advance_type']
            );
        }

        // Capture old values BEFORE update for audit trail
        $oldAmount  = (float) $advance->advance_amount;
        $oldPayMode = $advance->pay_mode;
        $oldRoom    = $advance->room_number;
        $oldDate    = $advance->date;

        $advance->update($validated);

        // Sync linked DayAmountTransaction — the row of THIS advance's room (rooms of a multi-room reservation
        // pay the same amounts on the same day; without the room another room's row was overwritten)
        $txQuery = fn () => \App\Models\DayAmountTransaction::where('reservation_id', $advance->reservation_id)
            ->whereNull('guest_additional_service_id') // never an additional-service payment (also "Rcp-")
            ->where('date', $oldDate ?? $advance->date ?? date('Y-m-d'));
        $transaction = $txQuery()->where('room_number', $oldRoom)->latest('id')->first()
            ?? $txQuery()->where(function($q) use ($advance) {
                    $q->where('receipt_no', 'LIKE', 'Rcp-%')
                      ->orWhere('room_number', $advance->room_number);
                })->latest('id')->first();

        if ($transaction) {
            $newAmt     = (float) $advance->advance_amount;
            $newPayMode = strtoupper($advance->pay_mode ?? 'CASH');

            $transaction->update([
                'old_amount'   => $oldAmount,
                'old_pay_mode' => strtoupper($oldPayMode ?? 'CASH'),
                'cash'         => ($newPayMode === 'CASH')   ? $newAmt : 0,
                'upi'          => ($newPayMode === 'UPI')    ? $newAmt : 0,
                'card'         => ($newPayMode === 'CARD')   ? $newAmt : 0,
                'credit'       => ($newPayMode === 'CREDIT') ? $newAmt : 0,
                'cheque'       => ($newPayMode === 'CHEQUE') ? $newAmt : 0,
                'adv_type'     => strtoupper($advance->advance_type ?? 'ADV'),
                'tariff_by'    => $validated['tariff_by'] ?? $advance->user_name,
                'receipt_date' => $validated['receipt_date'] ?? $advance->date,
                'date'         => $advance->date,
                'time'         => $advance->time,
                'created_at'   => $advance->date . ' ' . ($advance->time ?? date('H:i:s')),
                'booking_type' => $validated['booking_type'] ?? $advance->booking_type,
                'room_type'    => $validated['room_type']    ?? $advance->room_type ?? null,
                'user_name'    => $validated['user_name']    ?? $advance->user_name,
                'bank'         => $validated['bank']         ?? $advance->bank,
                'receipt_no'   => 'RCP-' . str_pad($transaction->id, 4, '0', STR_PAD_LEFT)
                                  . '-' . $newPayMode . ' ' . $newAmt . '/-',
            ]);
        }

        return response()->json($advance->load('reservation'));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Advance $advance)
    {
        $advance->delete();
        return response()->json(['message' => 'Advance record deleted successfully']);
    }
    public function getAdvanceDetailsByRoom(Request $request)
    {
        $roomNumber = $request->get('room_number');
        if (!$roomNumber) {
            return response()->json(['error' => 'Room number is required'], 422);
        }

        $date = date('Y-m-d');
        $time = date('H:i:s');

        // Resolve current guest from RoomMaster (prioritize checked-in or reserved slots for today and current time)
        $roomMaster = \App\Models\RoomMaster::where('room_number', $roomNumber)
            ->where('date', $date)
            ->where(function($q) use ($time) {
                 $q->where('start_time', '<=', $time)
                   ->where('end_time', '>=', $time);
            })
            ->whereIn('status', ['CHECK IN AC', 'CHECK IN NON AC', 'RESERVED ROOM', 'RESERVED', 'IN PROGRESS', 'NOTREADY'])
            ->whereNotNull('reservation_id')
            ->orderBy('id', 'desc') // Pick the most recent if overlaps exist
            ->first();

        // Fallback: If not found exactly for today with active status, try checking the active check_in table
        $activeCheckIn = \App\Models\CheckIn::where('room_number', $roomNumber)
            ->where('check_in_date', '<=', $date)
            ->where('check_out_date', '>=', $date)
            ->where('status', 'Checked-In')
            ->latest()
            ->first();

        if (!$roomMaster && !$activeCheckIn) {
            return response()->json(['error' => 'No active reservation or guest found in room ' . $roomNumber], 404);
        }

        $reservationId = $activeCheckIn ? $activeCheckIn->reservation_id : ($roomMaster ? $roomMaster->reservation_id : null);
        
        if (!$reservationId) {
             return response()->json(['error' => 'No reservation linked to this room'], 404);
        }

        $reservation = \App\Models\Reservation::findOrFail($reservationId);

        // Fetch total assigned rooms from RoomMaster for robust total calculation
        $actualRoomCount = \App\Models\RoomMaster::reservationRoomCount($reservationId);
        $effectiveRooms = max(1, $reservation->no_of_rooms, $actualRoomCount);

        // Fetch advances for history, filtered by the specific room OR general reservation advances
        $rawHistory = Advance::where('reservation_id', $reservation->id)
            ->where(function($q) use ($roomNumber, $reservation) {
                $q->whereNull('room_number')
                  ->orWhere('room_number', '')
                  ->orWhere('room_number', $roomNumber)
                  ->orWhere('room_number', 'LIKE', '%' . $roomNumber . '%')
                  ->orWhere('advance_type', 'LIKE', '%Reservation%');
            })
            ->orderBy('created_at', 'desc')
            ->get();

        // If it's a multi-room reservation, generic advances must be split for this room-specific view
        // Rooms already checked in when a shared advance was paid get no share of it (Advance::sharedSplit)
        $resCheckIns = \App\Models\CheckIn::where('reservation_id', $reservation->id)->get();
        $rawHistory = $rawHistory->filter(function ($adv) use ($activeCheckIn, $resCheckIns, $effectiveRooms) {
            if (!$activeCheckIn || !Advance::isSharedAdvance($adv)) return true;
            [, $leftOut] = Advance::sharedSplit($adv, $resCheckIns, $effectiveRooms);
            return !in_array($activeCheckIn->id, $leftOut);
        })->values();

        $history = $rawHistory->map(function($adv) use ($effectiveRooms, $activeCheckIn, $reservation, $resCheckIns) {
            $adv->original_amount = (float)$adv->advance_amount; // Add original for frontend clarity

            // If it's a Reservation Advance OR a multi-room advance (empty room number or comma separated)
            if (stripos($adv->advance_type, 'Reservation') !== false || empty($adv->room_number) || strpos($adv->room_number, ',') !== false) {
                [$splitRooms] = Advance::sharedSplit($adv, $resCheckIns, $effectiveRooms);
                $adv->advance_amount = round((float)$adv->advance_amount / $splitRooms, 2);
                $adv->is_split = $splitRooms > 1; // Flag for frontend
            } else {
                $adv->is_split = false;
            }

            // Sync history names with active check-in if it matches
            if ($activeCheckIn && ($adv->room_number == $activeCheckIn->room_number || empty($adv->room_number))) {
                $adv->guest_name = $activeCheckIn->check_in_guest_name;
                $adv->check_in_guest_name = $activeCheckIn->check_in_guest_name;
                $adv->guest_phone_no = $activeCheckIn->guest_phone_no;
                $adv->phone_no = $activeCheckIn->guest_phone_no;
            }
            
            return $adv;
        });

        $previousAdvancePaid = round($history->sum('advance_amount'), 2);
        
        // Calculate proportionate gross if multi-room
        $totalGrossForThisRoom = $reservation->total_gross_amt;
        // Since $reservation->total_gross_amt already gets reduced during check-in for remaining rooms, 
        // and CheckIn records have their own specific gross, we just need to ensure the balance is right.
        if ($activeCheckIn) {
            $totalGrossForThisRoom = $activeCheckIn->total_gross;
        } elseif ($effectiveRooms > 1) {
            // It's still a pending reservation part
            $totalGrossForThisRoom = $reservation->total_gross_amt / max(1, $effectiveRooms);
        }

        return response()->json([
            'reservation_id' => $reservation->id,
            'booking_id'     => $activeCheckIn ? $activeCheckIn->booking_id : ($reservation->booking_id ?? null),
            'guest_name'     => $activeCheckIn ? $activeCheckIn->check_in_guest_name : $reservation->guest_name,
            'check_in_guest_name' => $activeCheckIn ? $activeCheckIn->check_in_guest_name : $reservation->guest_name,
            'phone_no'       => $activeCheckIn ? $activeCheckIn->guest_phone_no : $reservation->phone_no,
            'guest_phone_no' => $activeCheckIn ? $activeCheckIn->guest_phone_no : $reservation->phone_no,
            'company_name'   => $activeCheckIn ? $activeCheckIn->company_name : $reservation->company_name,
            'booking_type'   => $activeCheckIn ? $activeCheckIn->booking_type : $reservation->booking_type,
            'room_type'      => $activeCheckIn ? $activeCheckIn->room_type : ($reservation->room_type ?? null),
            'food_plan'      => $activeCheckIn ? $activeCheckIn->ep_cp_plan : ($reservation->ep_cp_plan ?? null),
            'total_gross_amt'=> $totalGrossForThisRoom,
            'previous_advance_paid' => $previousAdvancePaid,
            'balance_amount' => $totalGrossForThisRoom - $previousAdvancePaid,
            'history'        => $history,
        ]);
    }
    public function summary(Request $request)
    {
        $targetDate = $request->query('date') ?? date('Y-m-d');
        $yesterdayDate = date('Y-m-d', strtotime('-1 day', strtotime($targetDate)));
        $startOfMonth = date('Y-m-01', strtotime($targetDate));

        $todayTotal = \App\Models\Advance::where('date', $targetDate)->sum('advance_amount');
        $yesterdayTotal = \App\Models\Advance::where('date', $yesterdayDate)->sum('advance_amount');
        $monthTotal = \App\Models\Advance::where('date', '>=', $startOfMonth)
            ->where('date', '<=', $targetDate)
            ->sum('advance_amount');

        return response()->json([
            'target_date' => $targetDate,
            'yesterday_date' => $yesterdayDate,
            'today' => [
                'total' => number_format($todayTotal, 2, '.', '')
            ],
            'yesterday' => [
                'total' => number_format($yesterdayTotal, 2, '.', '')
            ],
            'this_month' => [
                'total' => number_format($monthTotal, 2, '.', '')
            ]
        ]);
    }
}

