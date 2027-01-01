<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RoomMaster extends Model
{
    protected $table = 'room_masters';

    protected $fillable = [
        'room_id',
        'room_number',
        'status',
        'date',
        'start_time',
        'end_time',
        'guest_name',
        'reservation_id',
        'user_name',
        'tariff_by',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'start_time' => 'string', // Ensure H:i:s comparison
        'end_time' => 'string',   // Ensure H:i:s comparison
    ];

    public static function resolveStatus($roomId, $date, $time = null, $ignoreReservationIds = [])
    {
        // If no specific time is provided, we want the "Main" status for the entire day.
        // For 'Today', we should default to the current time to show the most accurate status.
        if ($time === null && $date instanceof \DateTimeInterface) {
            if ($date->format('Y-m-d') === date('Y-m-d')) {
                $time = date('H:i:s');
            }
        } elseif ($time === null && is_string($date)) {
            if (substr($date, 0, 10) === date('Y-m-d')) {
                $time = date('H:i:s');
            }
        }

        if ($time === null) {
            // Priority 1: Is there ANY manual status explicitly set today?
            $manual = self::where('room_id', $roomId)->where('date', $date)
                ->whereNull('reservation_id')
                ->orderByRaw("CASE 
                    WHEN status IN ('BLOCK', 'BLOCKED') THEN 1
                    WHEN status = 'ROOM SHIFT' THEN 2
                    WHEN status IN ('MAINTENANCE', 'IN PROGRESS') THEN 3
                    WHEN status IN ('NOTREADY', 'NOT READY', 'IN PROGRESS NOT READY') THEN 4
                    WHEN status = 'CLEANING' THEN 5
                    WHEN status = 'WAITING' THEN 6
                    WHEN status IN ('AVAILABLE', 'Available', 'READY', 'IN PROGRESS AVAILABLE') THEN 8
                    ELSE 7
                END")
                ->first();

            if ($manual) {
                // If it's a blocking status, return it immediately
                if (!in_array(strtoupper($manual->status), ['AVAILABLE', 'Available', 'READY', 'IN PROGRESS AVAILABLE'])) {
                    return $manual;
                }
                // If it's explicitly AVAILABLE today, we skip carry-forward from previous days
            } else {
                // Priority 2: Carry forward from previous days ONLY if no manual status is set today
                // We look for the most recent manual status. If it's blocking, we carry it forward.
                // If the most recent one was AVAILABLE, it "breaks" the chain.
                $prev = self::where('room_id', $roomId)->where('date', '<', $date)
                    ->whereNull('reservation_id')
                    ->orderBy('date', 'desc')->orderBy('start_time', 'desc')
                    ->first();
                if ($prev && !in_array(strtoupper($prev->status), ['AVAILABLE', 'Available', 'READY', 'IN PROGRESS AVAILABLE'])) {
                    return $prev;
                }
            }

            // Priority 3: Is there a reservation on this day?
            $reservations = self::where('room_id', $roomId)->where('date', $date)->whereNotNull('reservation_id')
                ->when(!empty($ignoreReservationIds), function ($q) use ($ignoreReservationIds) {
                    $q->whereNotIn('reservation_id', $ignoreReservationIds);
                })
                ->get();
            $activeRes = null;
            foreach ($reservations as $r) {
                // Check if this reservation has checked out
                $checkInRecord = \App\Models\CheckIn::where('reservation_id', $r->reservation_id)
                    ->where('room_id', $roomId)
                    ->latest()
                    ->first();
                if ($checkInRecord) {
                    if (strtoupper($checkInRecord->status) !== 'CHECKED-OUT') {
                        $activeRes = $r;
                        break;
                    }
                } else {
                    $parentRes = \App\Models\Reservation::find($r->reservation_id);
                    if ($parentRes && !in_array(strtoupper($parentRes->status), ['CHECKED-OUT', 'CANCELLED', 'NO SHOW'])) {
                        $activeRes = $r;
                        break;
                    }
                }
            }
            if ($activeRes) {
                return $activeRes;
            }

            // Priority 4: Overstay / Active Guest Check (ONLY FOR TODAY)
            if ($date === date('Y-m-d')) {
                $activeCheckIn = \App\Models\CheckIn::where('room_id', $roomId)
                    ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in'])
                    ->when(!empty($ignoreReservationIds), function ($q) use ($ignoreReservationIds) {
                        $q->whereNotIn('reservation_id', $ignoreReservationIds);
                    })
                    ->first();

                if ($activeCheckIn) {
                    return (object) [
                        'status' => (strpos(strtoupper($activeCheckIn->room_type), 'NON AC') !== false) ? 'CHECK IN NON AC' : 'CHECK IN AC',
                        'guest_name' => $activeCheckIn->check_in_guest_name,
                        'reservation_id' => $activeCheckIn->reservation_id,
                        'id' => null
                    ];
                }
            }

            // If a manual AVAILABLE or IN PROGRESS AVAILABLE status exists today, return it instead of generic AVAILABLE
            if ($manual) {
                return $manual;
            }

            // Priority 5: Fallback
            return (object) [
                'status' => 'AVAILABLE',
                'guest_name' => '',
                'reservation_id' => null
            ];
        }

        // --- EXACT TIME RESOLUTION (When $time is provided) ---
        // 1. Check for active Reservation slot at this specific date and time
        $record = self::where('room_id', $roomId)
            ->where('date', $date)
            ->where('start_time', '<=', $time)
            ->where('end_time', '>', $time)
            ->whereNotNull('reservation_id')
            ->when(!empty($ignoreReservationIds), function ($q) use ($ignoreReservationIds) {
                $q->whereNotIn('reservation_id', $ignoreReservationIds);
            })
            ->first();

        // 1.5. If exact time missed (e.g. current time is 10AM but check-in is 12PM), 
        // check if there's any active reservation for today to prevent showing 'AVAILABLE' prematurely.
        if (!$record) {
            $reservations = self::where('room_id', $roomId)->where('date', $date)->whereNotNull('reservation_id')
                ->when(!empty($ignoreReservationIds), function ($q) use ($ignoreReservationIds) {
                    $q->whereNotIn('reservation_id', $ignoreReservationIds);
                })
                ->get();
            foreach ($reservations as $r) {
                $checkInRecord = \App\Models\CheckIn::where('reservation_id', $r->reservation_id)
                    ->where('room_id', $roomId)
                    ->latest()
                    ->first();
                if ($checkInRecord) {
                    if (strtoupper($checkInRecord->status) !== 'CHECKED-OUT') {
                        $record = $r;
                        break;
                    }
                } elseif (!self::guestShiftedOut($roomId, $r->reservation_id)) {
                    // (a guest shifted to another room keeps an ended slot here: this room is free of them)
                    $parentRes = \App\Models\Reservation::find($r->reservation_id);
                    if ($parentRes && !in_array(strtoupper($parentRes->status), ['CHECKED-OUT', 'CANCELLED', 'NO SHOW'])) {
                        $record = $r;
                        break;
                    }
                }
            }
        }

        // 2. Check for manual status (any status) for this specific date and time
        if (!$record) {
            $record = self::where('room_id', $roomId)
                ->where('date', $date)
                ->where('start_time', '<=', $time)
                ->where('end_time', '>', $time)
                ->whereNull('reservation_id')
                ->orderByRaw("CASE 
                    WHEN status IN ('BLOCK', 'BLOCKED') THEN 1
                    WHEN status = 'ROOM SHIFT' THEN 2
                    WHEN status IN ('MAINTENANCE', 'IN PROGRESS') THEN 3
                    WHEN status IN ('NOTREADY', 'NOT READY', 'IN PROGRESS NOT READY') THEN 4
                    WHEN status = 'CLEANING' THEN 5
                    WHEN status = 'WAITING' THEN 6
                    WHEN status IN ('AVAILABLE', 'Available', 'READY', 'IN PROGRESS AVAILABLE') THEN 8
                    ELSE 7
                END")
                ->orderBy('id', 'desc')
                ->first();
        }

        // 3. Carry-forward: ONLY if there are NO manual records for this day's specific time, 
        // we look back for persistence (MAINTENANCE, NOTREADY, ROOM SHIFT, etc.)
        if (!$record) {
            $prev = self::where('room_id', $roomId)
                ->where('date', '<', $date)
                ->whereNull('reservation_id')
                ->orderBy('date', 'desc')
                ->orderBy('start_time', 'desc')
                ->first();

            if ($prev && !in_array(strtoupper($prev->status), ['AVAILABLE', 'Available', 'READY', 'IN PROGRESS AVAILABLE'])) {
                return $prev;
            }

            // 4. Fallback default
            return (object) [
                'status' => 'AVAILABLE',
                'guest_name' => '',
                'reservation_id' => null
            ];
        }

        return $record;
    }

    /**
     * Was this reservation's guest shifted OUT of this room (and not back into it)? The room keeps the
     * guest's slot up to the shift time as history, so a slot alone does not mean they are still here.
     */
    public static function guestShiftedOut($roomId, $reservationId): bool
    {
        if (!$reservationId || \App\Models\CheckIn::where('reservation_id', $reservationId)->where('room_id', $roomId)->exists()) {
            return false;
        }
        $last = \App\Models\RoomShift::where('reservation_id', $reservationId)
            ->where(fn ($q) => $q->where('old_room_id', $roomId)->orWhere('new_room_id', $roomId))
            ->orderByDesc('id')
            ->first();

        return $last && (int) $last->new_room_id !== (int) $roomId;
    }

    /**
     * Number of rooms a reservation really holds: distinct rooms in its RoomMaster slots,
     * minus rooms the guest was shifted OUT of (the old room keeps its pre-shift slots).
     */
    public static function reservationRoomCount($reservationId): int
    {
        $rooms = array_fill_keys(
            self::where('reservation_id', $reservationId)->distinct()->pluck('room_id')->map(fn ($r) => (int) $r)->all(),
            true
        );
        $shifts = \App\Models\RoomShift::where('reservation_id', $reservationId)->orderBy('id')->get(['old_room_id', 'new_room_id']);
        foreach ($shifts as $s) {
            unset($rooms[(int) $s->old_room_id]);
            if ($s->new_room_id) {
                $rooms[(int) $s->new_room_id] = true;
            }
        }
        return count($rooms);
    }

    public function room()
    {
        return $this->belongsTo(Room::class);
    }

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }
}
