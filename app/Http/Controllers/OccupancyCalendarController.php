<?php

namespace App\Http\Controllers;

use App\Models\CheckIn;
use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Occupancy Calendar: for every day of a month, how many rooms are
 *  - continue     : checked in before the day and staying that night (checkout day not counted)
 *  - checkin      : checked in on the day (not counted when checked out the same day)
 *  - reservation  : still reserved (not checked in) for that night
 * with the guests behind each count. Read only.
 */
class OccupancyCalendarController extends Controller
{
    // Reservations that no longer hold a room by themselves (refunded / no show / cancelled / deleted = not a reservation any more)
    private const CLOSED = ['CHECKED-IN', 'CHECKED-OUT', 'PARTIALLY CHECKED-OUT', 'CANCELLED', 'CANCELED', 'DELETED', 'NO SHOW', 'NO-SHOW', 'NOSHOW', 'REFUND', 'REFUNDED'];

    public function index(Request $request)
    {
        $request->validate(['date' => 'nullable|date']);
        $first = Carbon::parse($request->input('date') ?: 'today')->startOfMonth();
        $from = $first->format('Y-m-d');
        $to = $first->copy()->endOfMonth()->format('Y-m-d');
        $today = Carbon::today()->format('Y-m-d');
        $ymd = fn ($d) => $d ? Carbon::parse($d)->format('Y-m-d') : null;

        $stays = CheckIn::whereDate('check_in_date', '<=', $to)
            ->where(fn ($q) => $q->whereDate('check_out_date', '>=', $from)
                ->orWhereNull('check_out_date')
                ->orWhereRaw("UPPER(status) NOT IN ('CHECKED-OUT', 'CHECKED OUT')"))
            ->get()
            ->map(function ($ci) use ($ymd, $today) {
                $in = $ymd($ci->check_in_date);
                $out = $ymd($ci->check_out_date) ?: $in;
                // last night in the room; the checkout day itself is never counted.
                $last = Carbon::parse($out)->subDay()->format('Y-m-d');
                if (!in_array(strtoupper((string) $ci->status), ['CHECKED-OUT', 'CHECKED OUT']) && $out < $today) {
                    $last = $today;
                }
                return [
                    'in' => $in,
                    'last' => $last,
                    'row' => [
                        'id' => $ci->id,
                        'room_no' => (string) $ci->room_number,
                        'guest_name' => $ci->check_in_guest_name ?: $ci->booking_guest_name,
                        'phone_no' => $ci->guest_phone_no ?: $ci->booking_phone_no,
                        'company_name' => $ci->company_name,
                        'booking_id' => $ci->booking_id,
                        'check_in_date' => $in,
                        'check_out_date' => $out,
                        'nights' => (int) $ci->no_of_nights,
                        'persons' => (int) $ci->no_of_guests,
                        'rooms' => 1,
                    ],
                ];
            })
            ->sortBy('row.room_no', SORT_NATURAL)->values();

        $reservations = Reservation::whereDate('check_in_date', '<=', $to)
            ->whereDate('check_out_date', '>=', $from)
            ->whereNotIn(\DB::raw('UPPER(status)'), self::CLOSED)
            ->get()
            ->map(function ($r) use ($ymd) {
                $in = $ymd($r->check_in_date);
                $out = $ymd($r->check_out_date) ?: $in;
                // room_number holds the rooms still to check in
                $rooms = count(array_filter(array_map('trim', explode(',', (string) $r->room_number))));
                return [
                    'in' => $in,
                    'last' => max($in, Carbon::parse($out)->subDay()->format('Y-m-d')), // same day booking = that day
                    'row' => [
                        'id' => $r->id,
                        'room_no' => (string) $r->room_number,
                        'guest_name' => $r->guest_name,
                        'phone_no' => $r->phone_no,
                        'company_name' => $r->company_name,
                        'booking_id' => $r->booking_id,
                        'check_in_date' => $in,
                        'check_out_date' => $out,
                        'nights' => (int) $r->no_of_nights,
                        'persons' => (int) $r->no_of_persons,
                        'rooms' => $rooms ?: max(1, (int) $r->no_of_rooms),
                    ],
                ];
            })
            ->sortBy('row.room_no', SORT_NATURAL)->values();

        $days = [];
        for ($d = $first->copy(); $d->format('Y-m-d') <= $to; $d->addDay()) {
            $day = $d->format('Y-m-d');
            $continue = $stays->filter(fn ($s) => $s['in'] < $day && $s['last'] >= $day);
            $checkin = $stays->filter(fn ($s) => $s['in'] === $day && $s['last'] >= $day);
            $reserved = $reservations->filter(fn ($s) => $s['in'] <= $day && $s['last'] >= $day);
            $resRooms = (int) $reserved->sum('row.rooms');
            $days[] = [
                'date' => $day,
                'continue' => $continue->count(),
                'checkin' => $checkin->count(),
                'reservation' => $resRooms,
                'total' => $continue->count() + $checkin->count() + $resRooms,
                'continue_ids' => $continue->pluck('row.id')->values(),
                'checkin_ids' => $checkin->pluck('row.id')->values(),
                'reservation_ids' => $reserved->pluck('row.id')->values(),
            ];
        }

        return response()->json([
            'month' => $first->format('Y-m'),
            'days' => $days,
            'stays' => $stays->pluck('row')->keyBy('id'),
            'reservations' => $reservations->pluck('row')->keyBy('id'),
        ]);
    }
}