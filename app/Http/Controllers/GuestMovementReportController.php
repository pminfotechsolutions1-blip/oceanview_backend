<?php

namespace App\Http\Controllers;

use App\Models\CheckIn;
use App\Models\GuestImage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Guest Movement Report: one row for every check-in and one row for every check-out
 * that happened in the selected date range (when the guest came in, when the guest left).
 */
class GuestMovementReportController extends Controller
{
    private const CHECKED_OUT = ['CHECKED-OUT', 'CHECKED_OUT', 'CHECKED OUT'];

    public function index(Request $request)
    {
        $date = $request->input('date') ?: Carbon::now('Asia/Kolkata')->format('Y-m-d');
        $from = $request->input('from_date') ?: $date;
        $to = $request->input('to_date') ?: $from;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        // Actual arrival: original_check_in_date/time hold the real check-in moment
        $checkIns = CheckIn::query()
            ->whereRaw('DATE(COALESCE(original_check_in_date, check_in_date)) BETWEEN ? AND ?', [$from, $to])
            ->get();

        // Actual departure: check_out_date/time are set to the real moment on check-out
        $checkOuts = CheckIn::query()
            ->whereIn(DB::raw('UPPER(status)'), self::CHECKED_OUT)
            ->whereRaw('DATE(check_out_date) BETWEEN ? AND ?', [$from, $to])
            ->get();

        $rows = [];
        foreach ($checkIns as $ci) {
            $rows[] = $this->buildRow($ci, 'CHECK-IN');
        }
        foreach ($checkOuts as $ci) {
            $rows[] = $this->buildRow($ci, 'CHECK-OUT');
        }

        // Latest event first
        usort($rows, fn ($a, $b) => strcmp((string) $b['event_at'], (string) $a['event_at']));

        return response()->json([
            'success' => true,
            'from_date' => $from,
            'to_date' => $to,
            'summary' => [
                'check_ins' => count($checkIns),
                'check_outs' => count($checkOuts),
                'check_in_persons' => (int) $checkIns->sum(fn ($c) => (int) $c->no_of_guests + (int) $c->child),
                'check_out_persons' => (int) $checkOuts->sum(fn ($c) => (int) $c->no_of_guests + (int) $c->child),
            ],
            'data' => array_values($rows),
        ]);
    }

    private function buildRow(CheckIn $ci, string $event): array
    {
        $isCheckedOut = in_array(strtoupper(trim((string) $ci->status)), self::CHECKED_OUT);

        $inDate = $this->ymd($ci->original_check_in_date ?: $ci->check_in_date);
        $inTime = $ci->original_check_in_time ?: $ci->check_in_time;
        $outDate = $this->ymd($ci->check_out_date);
        $outTime = $ci->check_out_time;

        $checkInAt = $inDate ? trim($inDate . ' ' . ($inTime ?: '00:00:00')) : null;
        $checkOutAt = $outDate ? trim($outDate . ' ' . ($outTime ?: '00:00:00')) : null;

        $guestImage = $this->guestImage($ci);

        // tariff_by is overwritten later (credit / settlement / check-out), so the check-in user is the one
        // who uploaded the guest's ID proof (Saved Submissions), else whoever posted a transaction right at check-in
        $checkInUser = $this->checkInUser($ci, $guestImage, $isCheckedOut);
        $checkOutUser = $isCheckedOut ? $ci->tariff_by : null;

        $images = $this->images($ci, $guestImage);

        return [
            'key' => $event . '-' . $ci->id,
            'event_type' => $event,
            'event_at' => $event === 'CHECK-IN' ? $checkInAt : $checkOutAt,
            'event_user' => $event === 'CHECK-IN' ? $checkInUser : $checkOutUser,
            'check_in_id' => $ci->id,
            'reservation_id' => $ci->reservation_id,
            'room_number' => $ci->room_number,
            'guest_name' => $ci->check_in_guest_name ?: $ci->booking_guest_name,
            'booking_guest_name' => $ci->booking_guest_name,
            'phone' => $ci->guest_phone_no ?: $ci->booking_phone_no,
            'company_name' => $ci->company_name,
            'booking_id' => $ci->booking_id,
            'booking_type' => $ci->booking_type,
            'room_type' => $ci->room_type,
            'food_plan' => $ci->ep_cp_plan,
            'persons' => (int) $ci->no_of_guests,
            'child' => (int) ($ci->child ?? 0),
            'nights' => (int) $ci->no_of_nights,
            'check_in_at' => $checkInAt,
            'check_out_at' => $checkOutAt,
            'check_in_user' => $checkInUser,
            'check_out_user' => $checkOutUser,
            'current_status' => $isCheckedOut ? 'CHECKED-OUT' : 'CHECKED-IN',
            'total_gross' => (float) $ci->total_gross,
            'advance_amt' => (float) $ci->advance_amt,
            'balance_amt' => (float) $ci->balance_amt,
            'credit' => (float) $ci->credit,
            'pay_mode' => $ci->pay_mode,
            'id_proof_type' => $ci->id_proof_type,
            'id_proof_no' => $ci->id_proof_no,
            'images' => $images,
        ];
    }

    private function checkInUser(CheckIn $ci, ?GuestImage $guestImage, bool $isCheckedOut): ?string
    {
        if ($guestImage && !empty(trim((string) $guestImage->user_name))) {
            return trim($guestImage->user_name);
        }

        $created = Carbon::parse($ci->created_at);
        $q = DB::table('day_amount_transactions')
            ->where('room_number', $ci->room_number)
            ->whereBetween('created_at', [$created->copy()->subMinutes(5), $created->copy()->addMinutes(15)])
            ->whereNotNull('user_name')
            ->where('user_name', '!=', '');
        if ($ci->reservation_id) {
            $q->where('reservation_id', $ci->reservation_id);
        } else {
            $q->where(function ($w) use ($ci) {
                $w->where('check_in_guest_name', $ci->check_in_guest_name)
                  ->orWhere('guest_name', $ci->check_in_guest_name);
            });
        }
        $user = $q->orderBy('created_at')->orderBy('id')->value('user_name');

        if (!$user && !$isCheckedOut) {
            $user = $ci->tariff_by;
        }
        return $user ?: null;
    }

    private function images(CheckIn $ci, ?GuestImage $guestImage): array
    {
        $imgs = $ci->guest_images;
        if (is_string($imgs)) {
            $imgs = json_decode($imgs, true);
        }
        if (is_array($imgs) && count($imgs)) {
            return array_values($imgs);
        }

        return ($guestImage && is_array($guestImage->images)) ? array_values($guestImage->images) : [];
    }

    /**
     * The ID-proof upload (Saved Submissions) of this guest for this room: the last one made
     * before the check-in (up to 2 days earlier), else one made shortly after it.
     */
    private function guestImage(CheckIn $ci): ?GuestImage
    {
        $phones = array_values(array_unique(array_filter([
            trim((string) $ci->guest_phone_no),
            trim((string) $ci->booking_phone_no),
        ])));
        if (!$phones) {
            return null;
        }
        $created = Carbon::parse($ci->created_at);
        $base = GuestImage::whereIn('phone_number', $phones)->where('room_number', $ci->room_number);

        return (clone $base)->whereBetween('created_at', [$created->copy()->subDays(2), $created->copy()->addMinutes(5)])
                ->orderByDesc('created_at')->first()
            ?: (clone $base)->whereBetween('created_at', [$created, $created->copy()->addHours(12)])
                ->orderBy('created_at')->first();
    }

    private function ymd($value): ?string
    {
        if (empty($value)) {
            return null;
        }
        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }
}
