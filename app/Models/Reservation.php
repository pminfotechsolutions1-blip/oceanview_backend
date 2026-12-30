<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    protected static function booted()
    {
        static::deleting(function ($reservation) {
            // 1. Clean up RoomMaster slots
            \App\Models\RoomMaster::where('reservation_id', $reservation->id)->delete();

            // 2. Clean up CheckIns
            \App\Models\CheckIn::where('reservation_id', $reservation->id)->delete();

            // 3. Clean up Advances
            \App\Models\Advance::where('reservation_id', $reservation->id)->delete();

            // 4. Clean up Room Shifts
            \App\Models\RoomShift::where('reservation_id', $reservation->id)->delete();
        });
    }

    protected $fillable = [
        'no_show_by',
        'no_show_at',
        'room_id',
        'room_number',
        'company_name',
        'guest_name',
        'booking_id',
        'phone_no',
        'booking_type',
        'room_type',
        'food_plan',
        'reference',
        'remark',
        'check_in_date',
        'check_out_date',
        'no_of_nights',
        'check_in_time',
        'check_out_time',
        'no_of_rooms',
        'no_of_persons',
        'total_gross_amt',
        'advance_amt',
        'balance_amt',
        'pay_mode',
        'bank',
        'status',
        'payment_status',
        'is_room_reserved',
        'original_check_in_time',
        'original_check_out_time',
        'original_check_in_date',
        'original_check_out_date',
        'invoice_no',
        'room_invoice_nos',
        'tariff_by',
        'low_price',
        'low_price_approved',
    ];

    protected $appends = ['rooms_summary', 'visit_count', 'remaining_rooms', 'remaining_persons', 'reserved_username', 'user_name'];

    /**
     * Credit of a No Show: when the guest paid an advance, the unpaid balance (gross - advances) goes to
     * credit; with no advance paid nothing goes to credit. Used by every report so they all agree.
     */
    public static function noShowCredit(self $res, ?float $gross = null): float
    {
        $gross = $gross ?? (float) ($res->total_gross_amt ?? 0);
        $paid = max((float) ($res->advance_amt ?? 0), (float) Advance::where('reservation_id', $res->id)->sum('advance_amount'));
        return $paid > 0 ? max(0, round($gross - $paid, 2)) : 0.0;
    }

    public function getReservedUsernameAttribute()
    {
        return $this->tariff_by;
    }

    public function getUserNameAttribute()
    {
        return $this->tariff_by;
    }

    // Each check-in already takes its room and its guests off the reservation (no_of_rooms / no_of_persons
    // hold what is still to come), so they must not be subtracted again here (that showed 0 persons left).
    public function getRemainingRoomsAttribute()
    {
        return max(0, (int) $this->no_of_rooms);
    }

    public function getRemainingPersonsAttribute()
    {
        return max(0, (int) $this->no_of_persons);
    }

    public function getVisitCountAttribute()
    {
        return CheckIn::visitNumber($this->phone_no, $this->check_in_date, $this->id);
    }

    /**
     * Whole booking's amounts (booking_*). A reservation's own total / advance / balance only hold the rooms still
     * waiting for check-in (0 once every room is in), so the checked-in rooms' amounts are added back.
     */
    public static function attachBookingAmounts($reservations): void
    {
        $rooms = CheckIn::whereIn('reservation_id', $reservations->pluck('id'))
            ->selectRaw('reservation_id, SUM(total_gross) as gross, SUM(advance_amt) as paid, SUM(credit) as credit, SUM(balance_amt) as balance')
            ->groupBy('reservation_id')
            ->toBase()->get()->keyBy('reservation_id');

        foreach ($reservations as $r) {
            $in = $rooms[$r->id] ?? null;
            // The reservation's own amounts count only while it still has rooms waiting for check-in
            // (a single-room stay can keep its old gross after check-in / check-out)
            $pending = (float) ($in->gross ?? 0) <= 0 || (int) $r->no_of_rooms > 0;
            $r->setAttribute('booking_checked_in', $in !== null);
            $r->setAttribute('booking_gross', round((float) ($in->gross ?? 0) + ($pending ? (float) $r->total_gross_amt : 0), 2));
            $r->setAttribute('booking_paid', round((float) ($in->paid ?? 0) + ($pending ? (float) $r->advance_amt : 0), 2));
            $r->setAttribute('booking_credit', round((float) ($in->credit ?? 0), 2));
            $r->setAttribute('booking_balance', round((float) ($in->balance ?? 0) + ($pending ? (float) $r->balance_amt : 0), 2));
        }
    }

    /** Gross of the whole booking: the rooms checked in (or out) + the rooms still waiting. */
    public function bookingGross(): float
    {
        self::attachBookingAmounts(collect([$this]));
        return (float) $this->booking_gross;
    }

    protected $casts = [
        'room_invoice_nos' => 'array',
        'total_gross_amt' => 'decimal:2',
        'advance_amt' => 'decimal:2',
        'balance_amt' => 'decimal:2',
        'low_price' => 'boolean',
        'low_price_approved' => 'boolean',
        'check_in_date' => 'date:Y-m-d',
        'check_out_date' => 'date:Y-m-d',
        'original_check_in_date' => 'date:Y-m-d',
        'original_check_out_date' => 'date:Y-m-d',
    ];

    public function getRoomsSummaryAttribute()
    {
        $rooms = \App\Models\RoomMaster::where('reservation_id', $this->id)
            ->pluck('room_number')
            ->unique()
            ->filter()
            ->values()
            ->toArray();
            
        $count = count($rooms);
        
        if ($count <= 0) {
            return [];
        }

        $summary = [];

        $checkedInRecords = \App\Models\CheckIn::where('reservation_id', $this->id)->get()->keyBy(function($item) {
            return trim($item->room_number);
        });
        
        $pendingRoomsCount = $count - $checkedInRecords->count();
        $perRoomGross = 0;
        if ($pendingRoomsCount > 0) {
            $perRoomGross = round((float)$this->total_gross_amt / max(1, $this->no_of_rooms, $pendingRoomsCount), 2);
        }

        // Accurately calculate advance for each pending room
        $advances = \App\Models\Advance::where('reservation_id', $this->id)->get();
        $actualRoomCount = \App\Models\RoomMaster::reservationRoomCount($this->id);
        $originalCount = max(1, $this->no_of_rooms, $actualRoomCount);
        
        foreach ($rooms as $room) {
            $room = trim($room);
            
            if ($checkedInRecords->has($room)) {
                $checkIn = $checkedInRecords->get($room);
                $summary[] = [
                    'room_number' => $room,
                    'total_gross_amt' => number_format((float)$checkIn->total_gross, 2, '.', ''),
                    'advance_amt' => number_format((float)$checkIn->advance_amt, 2, '.', ''),
                    'balance_amt' => number_format((float)$checkIn->balance_amt, 2, '.', '')
                ];
            } else {
                $roomAdvance = 0;
                foreach ($advances as $adv) {
                    $isShared = empty($adv->room_number) || strpos($adv->room_number, ',') !== false || stripos($adv->advance_type, 'Reservation') !== false;
                    if ($isShared) {
                        $roomAdvance += ((float)$adv->advance_amount / $originalCount);
                    } else if (trim($adv->room_number) === $room) {
                        $roomAdvance += (float)$adv->advance_amount;
                    }
                }
                
                $roomAdvance = round($roomAdvance, 2);
                $summary[] = [
                    'room_number' => $room,
                    'total_gross_amt' => number_format($perRoomGross, 2, '.', ''),
                    'advance_amt' => number_format($roomAdvance, 2, '.', ''),
                    'balance_amt' => number_format($perRoomGross - $roomAdvance, 2, '.', '')
                ];
            }
        }

        return $summary;
    }

    public function advances()
    {
        return $this->hasMany(Advance::class);
    }
}
