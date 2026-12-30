<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Advance extends Model
{
    protected $fillable = [
        'reservation_id',
        'booking_id',
        'advance_amount',
        'date',
        'time',
        'pay_mode',
        'bank',
        'advance_type',
        'user_name',
        'room_number',
        'shifted_from',
        'guest_name',
        'phone_no',
        'check_in_guest_name',
        'guest_phone_no',
        'company_name',
        'booking_type',
        'room_type',
        'food_plan',
        'total_gross_amt',
    ];

    protected $casts = [
        'advance_amount' => 'decimal:2',
        'date' => 'date:Y-m-d',
        'total_gross_amt' => 'decimal:2',
    ];

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }

    protected static function booted()
    {

        static::saved(function ($advance) {
            // Recalculate only when money/allocation changed. A time/user edit (shift record edit) must not
            // touch the check-in: it would move its updated_at (= Check Out time) and re-add refunded amounts.
            if ($advance->wasRecentlyCreated
                || $advance->wasChanged(['advance_amount', 'reservation_id', 'room_number', 'advance_type'])) {
                self::updateReservationFinancials($advance->reservation_id);
            }
        });

        static::deleted(function ($advance) {
            self::updateReservationFinancials($advance->reservation_id);
        });
    }

    /**
     * Advance type to store for a payment entered against ONE room. A "Reservation" type is shared by all rooms
     * of the reservation (split equally), so a payment for one checked-in room of a multi-room reservation
     * typed "RESERVATION ADV" moved a third of it to the other rooms (301 / 302 overpaid, 304 short).
     * Such a payment is the room's own: ROOM ADVANCE. Anything else keeps its type.
     */
    public static function typeForRoomPayment($reservationId, $roomNumber, $type)
    {
        $room = trim((string) $roomNumber);
        if (!$reservationId || $room === '' || str_contains($room, ',')
            || !str_contains(strtoupper((string) $type), 'RESERVATION')) {
            return $type;
        }
        $stayRooms = \App\Models\CheckIn::where('reservation_id', $reservationId)->pluck('room_number')
            ->map(fn ($r) => trim((string) $r));
        return ($stayRooms->count() > 1 && $stayRooms->contains($room)) ? 'ROOM ADVANCE' : $type;
    }

    /** A "Reservation" advance shared equally by the reservation's rooms (no single own room). */
    public static function isSharedAdvance($adv): bool
    {
        return empty($adv->room_number) || strpos($adv->room_number, ',') !== false
            || stripos((string) $adv->advance_type, 'Reservation') !== false;
    }

    /**
     * Rooms a shared advance is split between. Rooms already checked in when it was paid (e.g. a
     * RESERVATION UPDATE ADVANCE taken for the room still waiting) do not get a share; the payment
     * belongs to the rooms still in the reservation. Returns [rooms count, ids of check-ins left out].
     * If every room was already checked in, it is split over all of them as before.
     */
    public static function sharedSplit($adv, $checkIns, int $originalCount): array
    {
        $paidAt = $adv->created_at;
        $own = trim((string) $adv->room_number);
        $earlier = $paidAt ? $checkIns->filter(fn ($c) => $c->created_at && $c->created_at < $paidAt
            && trim((string) $c->room_number) !== $own)->pluck('id')->all() : [];
        $rooms = $originalCount - count($earlier);
        if ($rooms < 1) {
            return [$originalCount, []];
        }
        return [$rooms, $earlier];
    }

    private static function updateReservationFinancials($reservationId)
    {
        $reservation = \App\Models\Reservation::find($reservationId);
        
        if ($reservation) {
            // Re-calculate the advance for the pending reservation properly.
            // Do not just sum all advances, because some might belong specifically to checked-in rooms!
            $advances = \App\Models\Advance::where('reservation_id', $reservationId)->get();
            
            // Determine how many rooms were originally in the reservation using RoomMaster for robust calculation
            $actualRoomCount = \App\Models\RoomMaster::reservationRoomCount($reservationId);
            $originalCount = max(1, $reservation->no_of_rooms, $actualRoomCount);
            
            // Get the current TRUE pending room numbers by querying RoomMaster for 'RESERVED' status
            $pendingRooms = \App\Models\RoomMaster::where('reservation_id', $reservationId)
                ->whereIn('status', ['RESERVED ROOM', 'RESERVED', 'ROOM RESERVED'])
                ->pluck('room_number')
                ->unique()
                ->toArray();
            
            $pendingRooms = array_map('trim', $pendingRooms);
            $pendingCount = count($pendingRooms);
            
            $pendingAdvanceTotal = 0;
            $totalAdvance = 0; // The absolute sum for all rooms
            $checkIns = \App\Models\CheckIn::where('reservation_id', $reservationId)->get();

            foreach ($advances as $adv) {
                $totalAdvance += (float)$adv->advance_amount;

                $isShared = self::isSharedAdvance($adv);

                if ($isShared) {
                    // It's a shared advance. The pending reservation gets its proportional share.
                    [$splitRooms] = self::sharedSplit($adv, $checkIns, $originalCount);
                    $perRoom = (float)$adv->advance_amount / $splitRooms;
                    $pendingAdvanceTotal += ($perRoom * $pendingCount);
                } else {
                    // It's a specific room advance. Does it belong to any of our pending rooms?
                    if (in_array(trim($adv->room_number), $pendingRooms)) {
                        $pendingAdvanceTotal += (float)$adv->advance_amount;
                    }
                }
            }
            
            $reservation->advance_amt = round($pendingAdvanceTotal, 2);
            $reservation->balance_amt = $reservation->total_gross_amt - $reservation->advance_amt;
            $reservation->save();

            // --- SYNC LINKED CHECK-INS ---
            foreach ($checkIns as $checkIn) {
                $checkInAdvanceTotal = 0;

                foreach ($advances as $adv) {
                    $isShared = self::isSharedAdvance($adv);

                    if ($isShared) {
                        [$splitRooms, $leftOut] = self::sharedSplit($adv, $checkIns, $originalCount);
                        if (!in_array($checkIn->id, $leftOut)) {
                            $checkInAdvanceTotal += ((float)$adv->advance_amount / $splitRooms);
                        }
                    } else {
                        if (trim($adv->room_number) === trim($checkIn->room_number)) {
                            $checkInAdvanceTotal += (float)$adv->advance_amount;
                        }
                    }
                }
                
                $newBalance = (float)$checkIn->total_gross - $checkInAdvanceTotal;
                
                $updatePayload = [
                    'advance_amt' => round($checkInAdvanceTotal, 2),
                ];
                if ($checkIn->is_credit) {
                    $updatePayload['balance_amt'] = 0;
                    $updatePayload['credit'] = round($newBalance, 2);
                } else {
                    $updatePayload['balance_amt'] = round($newBalance, 2);
                    $updatePayload['credit'] = 0;
                }
                $checkIn->update($updatePayload);

                // Sync RoomWiseLedger to ensure reports are accurate
                if (class_exists('\App\Models\RoomWiseLedger')) {
                    \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);
                }
            }
        }
    }
}
