<?php

namespace App\Http\Controllers;

use App\Models\CheckIn;
use App\Models\Advance;
use App\Models\DayAmountTransaction;
use App\Models\GuestAdditionalService;
use App\Models\OtaCommissionStructure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ReportController extends Controller
{
    private function getInvoiceNo($type, $id)
    {
        static $settings = null;
        if ($settings === null) {
            $settings = \App\Models\InvoiceSetting::orderBy('id', 'desc')->get();
        }

        $offset = 0;
        $setting = $settings->first();
        foreach ($settings as $s) {
            if (($type === 'HOV' && $id > $s->check_in_offset) || 
                ($type === 'RES' && $id > $s->reservation_offset)) {
                $offset = $type === 'HOV' ? $s->check_in_offset : $s->reservation_offset;
                $setting = $s;
                break;
            }
        }

        $prefix = $setting ? $setting->prefix : ($type . '-');
        $startNumber = $setting ? $setting->start_number : 1;
        $padding = $setting ? $setting->padding : 0;

        $num = ($id - $offset) + ($startNumber - 1);
        $finalNum = $padding > 0 ? str_pad($num, $padding, '0', STR_PAD_LEFT) : $num;

        return $prefix . $finalNum;
    }

    public function resetInvoiceSequence(Request $request)
    {
        $request->validate([
            'pattern' => 'nullable|string', // e.g. HOV-2026-00001
        ]);

        $pattern = $request->input('pattern', 'HOV-1');
        
        // Use regex to find the trailing numeric part
        if (preg_match('/^(.*?)([0-9]+)$/', $pattern, $matches)) {
            $prefix = $matches[1];
            $numPart = $matches[2];
            $startNumber = (int) $numPart;
            $padding = strlen($numPart);
        } else {
            // Fallback if no numbers at the end
            $prefix = $pattern;
            $startNumber = 1;
            $padding = 0;
        }

        $checkInOffset = CheckIn::max('id') ?? 0;
        $reservationOffset = \App\Models\Reservation::max('id') ?? 0;

        \App\Models\InvoiceSetting::create([
            'check_in_offset' => $checkInOffset,
            'reservation_offset' => $reservationOffset,
            'prefix' => $prefix,
            'start_number' => $startNumber,
            'padding' => $padding
        ]);

        $nextInvoice = $prefix . ($padding > 0 ? str_pad($startNumber, $padding, '0', STR_PAD_LEFT) : $startNumber);

        return response()->json([
            'message' => "Invoice sequence reset successfully! Next invoice will be: " . $nextInvoice
        ]);
    }

    /**
     * The pattern last saved by resetInvoiceSequence (shown in the Invoice Pattern master)
     */
    public function getInvoicePattern()
    {
        $setting = \App\Models\InvoiceSetting::latest('id')->first();
        if (!$setting) {
            return response()->json(['pattern' => null]);
        }
        $padding = (int) $setting->padding;
        $start = (int) $setting->start_number;

        return response()->json([
            'pattern' => $setting->prefix . ($padding > 0 ? str_pad($start, $padding, '0', STR_PAD_LEFT) : $start),
        ]);
    }

    /**
     * Reservation Advance Date Report: reservation advances paid between from / to (Day Amount rows), and for each
     * advance the share each checked-in room got (advance / booked rooms).
     * no_advance=1 also lists the reservations made between from / to that never paid a reservation advance (amount 0).
     */
    public function reservationAdvanceReport(Request $request)
    {
        $from = $request->query('from') ?: now()->startOfMonth()->toDateString();
        $to = $request->query('to') ?: now()->toDateString();
        $resTypes = ['RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE'];
        $shortRcp = fn ($r) => preg_match('/^(Rcp-\d+)/i', (string) $r, $m) ? $m[1] : (string) $r;
        $ymd = fn ($d) => $d ? Carbon::parse($d)->format('Y-m-d') : null; // date casts would serialize as UTC

        $txs =DayAmountTransaction::whereIn(DB::raw('UPPER(payment_type)'), $resTypes)
            ->where('old_amount', '>', 0)
            ->whereBetween('date', [$from, $to])
            ->orderBy('date')->orderBy('time')->get();

        $bookingCache = [];
        $bookingFor = function ($resId) use (&$bookingCache, $resTypes, $shortRcp, $ymd) {
            if (!$resId) return null;
            if (isset($bookingCache[$resId])) return $bookingCache[$resId];

            $res = \App\Models\Reservation::find($resId);
            $checkIns = CheckIn::where('reservation_id', $resId)->orderBy('check_in_date')->orderBy('id')->get();
            // booked rooms: rooms still listed on the reservation + rooms already checked in (no_of_rooms only holds the pending ones)
            $listed = $res ? array_filter(array_map('trim', explode(',', (string) $res->room_number))) : [];
            $allRooms = array_unique(array_merge($listed, $checkIns->pluck('room_number')->map(fn ($r) => trim((string) $r))->all()));
            $totalRooms = max(1, count($allRooms), $checkIns->count() + (int) ($res->no_of_rooms ?? 0));

            // every reservation advance of the booking (whatever its date), shared out to each checked-in room
            $advances = DayAmountTransaction::where('reservation_id', $resId)
                ->whereIn(DB::raw('UPPER(payment_type)'), $resTypes)
                ->where('old_amount', '>', 0)
                ->orderBy('date')->orderBy('time')->get();
            $details = [];
            foreach ($checkIns as $ci) {
                foreach ($advances as $adv) {
                    $details[] = [
                        'advance_id' => $adv->id,
                        'check_in_date' => $ymd($ci->check_in_date),
                        'room_number' => $ci->room_number,
                        'booking_name' => $ci->booking_guest_name ?: ($res->guest_name ?? $ci->check_in_guest_name),
                        'booking_id' => $ci->booking_id ?: ($res->booking_id ?? ''),
                        'check_in_guest_name' => $ci->check_in_guest_name,
                        'res_amount' => round((float) $adv->old_amount / $totalRooms, 2),
                        'res_mode' => strtoupper((string) $adv->old_pay_mode),
                        'receipt_no' => $shortRcp($adv->receipt_no),
                        'res_date' => $ymd($adv->date),
                    ];
                }
            }

            return $bookingCache[$resId] = ['reservation' => $res, 'total_rooms' => $totalRooms, 'details' => $details];
        };

        $totals = ['cash' => 0.0, 'upi' => 0.0, 'card' => 0.0, 'bank' => 0.0, 'total' => 0.0];
        $rows = $txs->map(function ($tx) use ($bookingFor, $shortRcp, $ymd, &$totals) {
            $amt = (float) $tx->old_amount;
            $mode = strtoupper((string) $tx->old_pay_mode);
            $bucket = in_array($mode, ['CASH', 'UPI', 'CARD']) ? strtolower($mode) : 'bank';
            $totals[$bucket] += $amt;
            $totals['total'] += $amt;

            $b = $bookingFor($tx->reservation_id);
            $res = $b['reservation'] ?? null;

            return [
                'id' => $tx->id,
                'reservation_id' => $tx->reservation_id,
                'guest_name' => $res->guest_name ?? $tx->guest_name,
                'booking_id' => $res->booking_id ?? $tx->booking_id,
                'phone_no' => $res->phone_no ?? $tx->phone_number,
                'no_of_rooms' => $b['total_rooms'] ?? 1,
                'paid_amount' => number_format($amt, 2, '.', ''),
                'pay_mode' => $mode,
                'receipt_no' => $shortRcp($tx->receipt_no),
                'date' => $ymd($tx->date),
                'time' => $tx->time,
                'user_name' => $tx->user_name ?: $tx->tariff_by,
                'status' => $res->status ?? '',
                'check_in_date' => $ymd($res->check_in_date ?? null),
                'check_out_date' => $ymd($res->check_out_date ?? null),
                // the whole booking's gross / advance / balance (as on the reservation)
                'gross_amount' => $res->total_gross_amt ?? null,
                'advance_amount' => $res->advance_amt ?? null,
                'balance_amount' => $res->balance_amt ?? null,
                // only this advance's share per checked-in room (a room not checked in yet shows nothing)
                'check_in_details' => array_values(array_filter($b['details'] ?? [], fn ($d) => $d['advance_id'] === $tx->id)),
            ];
        })->values();

        if ($request->boolean('no_advance')) {
            $unpaid = \App\Models\Reservation::whereRaw("UPPER(status) <> 'DELETED'")
                ->whereDate('created_at', '>=', $from)
                ->whereDate('created_at', '<=', $to)
                ->whereNotExists(function ($q) use ($resTypes) {
                    $q->select(DB::raw(1))->from('day_amount_transactions as d')
                        ->whereColumn('d.reservation_id', 'reservations.id')
                        ->whereIn(DB::raw('UPPER(d.payment_type)'), $resTypes)
                        ->where('d.old_amount', '>', 0);
                })->get();
            $roomsIn = CheckIn::whereIn('reservation_id', $unpaid->pluck('id'))->get(['reservation_id', 'room_number'])->groupBy('reservation_id');

            $unpaidRows = $unpaid->map(function ($res) use ($roomsIn) {
                // booked rooms: counted the same way as for the paid rows above
                $in = $roomsIn->get($res->id, collect());
                $listed = array_filter(array_map('trim', explode(',', (string) $res->room_number)));
                $allRooms = array_unique(array_merge($listed, $in->pluck('room_number')->map(fn ($r) => trim((string) $r))->all()));

                return [
                    'id' => 'RES-' . $res->id,
                    'reservation_id' => $res->id,
                    'guest_name' => $res->guest_name,
                    'booking_id' => $res->booking_id,
                    'phone_no' => $res->phone_no,
                    'no_of_rooms' => max(1, count($allRooms), $in->count() + (int) $res->no_of_rooms),
                    'paid_amount' => '0.00',
                    'pay_mode' => '',
                    'receipt_no' => '',
                    // nothing paid: the day / time the reservation was made
                    'date' => $res->created_at->format('Y-m-d'),
                    'time' => $res->created_at->format('H:i:s'),
                    'user_name' => $res->tariff_by,
                    'status' => $res->status,
                    'check_in_date' => $res->check_in_date ? \Carbon\Carbon::parse($res->check_in_date)->format('Y-m-d') : null,
                    'check_out_date' => $res->check_out_date ? \Carbon\Carbon::parse($res->check_out_date)->format('Y-m-d') : null,
                    'gross_amount' => $res->total_gross_amt,
                    'advance_amount' => $res->advance_amt,
                    'balance_amount' => $res->balance_amt,
                    'no_advance' => true,
                    'check_in_details' => [],
                ];
            });
            $rows = collect($rows->all())->concat($unpaidRows->all())
                ->sortBy(fn ($r) => $r['date'] . ' ' . $r['time'])->values();
        }

        return response()->json([
            'data' => $rows,
            'totals' => array_map(fn ($v) => number_format($v, 2, '.', ''), $totals),
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Delete an existing invoice number
     */
    public function deleteInvoiceNumber($id)
    {
        if (str_starts_with($id, 'RES-')) {
            $resId = (int) str_replace('RES-', '', $id);
            $res = \App\Models\Reservation::find($resId);
            if (!$res) {
                return response()->json(['error' => 'Reservation not found'], 404);
            }
            $res->invoice_no = null;
            $res->save();
            return response()->json(['message' => 'Invoice number removed successfully.']);
        }

        $ci = CheckIn::find($id);
        if (!$ci) {
            return response()->json(['error' => 'Check-in not found'], 404);
        }

        $ci->invoice_no = null;
        $ci->print_bill = false;
        $ci->save();

        return response()->json(['message' => 'Invoice number removed successfully.']);
    }

    /**
     * Manually update/set an invoice number with uniqueness check
     */
    public function updateInvoiceNumber(Request $request, $id)
    {
        $request->validate([
            'invoice_no' => 'required|string'
        ]);

        $newInvoiceNo = strtoupper($request->invoice_no);

        // Cross-table uniqueness check
        $existsInCheckIn = CheckIn::where('invoice_no', $newInvoiceNo)
            ->when(!str_starts_with($id, 'RES-'), function ($q) use ($id) {
                $q->where('id', '!=', $id);
            })
            ->exists();

        $existsInReservation = \App\Models\Reservation::where('invoice_no', $newInvoiceNo)
            ->when(str_starts_with($id, 'RES-'), function ($q) use ($id) {
                $resId = (int) str_replace('RES-', '', $id);
                $q->where('id', '!=', $resId);
            })
            ->exists();

        if ($existsInCheckIn || $existsInReservation) {
            return response()->json(['error' => 'This invoice number is already assigned to another guest.'], 422);
        }

        if (str_starts_with($id, 'RES-')) {
            $resId = (int) str_replace('RES-', '', $id);
            $res = \App\Models\Reservation::find($resId);
            if (!$res) {
                return response()->json(['error' => 'Reservation not found'], 404);
            }
            $res->invoice_no = $newInvoiceNo;
            $res->save();
            return response()->json(['message' => 'Invoice number updated successfully.', 'invoice_no' => $res->invoice_no]);
        }

        $ci = CheckIn::find($id);
        if (!$ci) {
            return response()->json(['error' => 'Check-in not found'], 404);
        }

        $ci->invoice_no = $newInvoiceNo;
        $ci->print_bill = true;
        $ci->save();

        return response()->json(['message' => 'Invoice number updated successfully.', 'invoice_no' => $ci->invoice_no]);
    }

    /**
     * Generate the next sequential invoice number for storage
     */
    public function generateInvoiceNo($type)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($type) {
            $latestSetting = \App\Models\InvoiceSetting::latest()->lockForUpdate()->first();
            if (!$latestSetting) {
                // Ensure a default setting exists if table is empty, so we can lock a row
                \App\Models\InvoiceSetting::create([
                    'check_in_offset' => 0,
                    'reservation_offset' => 0,
                    'prefix' => $type . '-',
                    'start_number' => 1,
                    'padding' => 0
                ]);
                $latestSetting = \App\Models\InvoiceSetting::latest()->lockForUpdate()->first();
            }

            $prefix = $latestSetting ? $latestSetting->prefix : ($type . '-');
            $startNumber = $latestSetting ? $latestSetting->start_number : 1;
            $padding = $latestSetting ? $latestSetting->padding : 0;

            if ($type === 'HOV') {
                $checkInInvoices = CheckIn::whereNotNull('invoice_no')
                    ->where('invoice_no', 'LIKE', $prefix . '%')
                    ->pluck('invoice_no');
                    
                $reservationInvoices = \App\Models\Reservation::whereNotNull('invoice_no')
                    ->where('invoice_no', 'LIKE', $prefix . '%')
                    ->pluck('invoice_no');
                    
                $maxNum = $startNumber - 1;

                foreach ($checkInInvoices as $inv) {
                    $numPart = str_replace($prefix, '', $inv);
                    if (is_numeric($numPart)) {
                        $maxNum = max($maxNum, (int)$numPart);
                    }
                }
                // Per-room invoices of multi-room No Shows
                $roomInvoiceLists = \App\Models\Reservation::whereNotNull('room_invoice_nos')->pluck('room_invoice_nos');
                foreach ($roomInvoiceLists as $list) {
                    foreach ((array) $list as $inv) {
                        if (is_string($inv) && str_starts_with($inv, $prefix)) {
                            $reservationInvoices->push($inv);
                        }
                    }
                }
                foreach ($reservationInvoices as $inv) {
                    $numPart = str_replace($prefix, '', $inv);
                    if (is_numeric($numPart)) {
                        $maxNum = max($maxNum, (int)$numPart);
                    }
                }
                
                $nextNum = max((int)$startNumber, $maxNum + 1);
            } else {
                // For RES or others, continue using the fallback pattern for now
                return $this->getInvoiceNo($type, \App\Models\Reservation::max('id') + 1);
            }

            // Apply padding
            $finalNum = $padding > 0 ? str_pad($nextNum, $padding, '0', STR_PAD_LEFT) : $nextNum;

            return $prefix . $finalNum;
        });
    }

    /**
     * Get the next upcoming invoice number
     */
    public function getNextInvoiceNumber()
    {
        $nextInvoice = $this->generateInvoiceNo('HOV');
        
        return response()->json([
            'next_invoice_no' => $nextInvoice
        ]);
    }

    /**
     * Guest Summary Report
     */
    /**
     * Company / OTA commission breakdown on the room tariff (used for check-ins and no-shows).
     * Returns [comm_per, commission, gst18, tds, gst, tcs05, tcs01, total_commission].
     */
    private function computeCompanyCommission($companyName, float $totalCharges): array
    {
        $commPer = 0; $commission = 0; $gst18 = 0; $tds = 0; $gst = 0; $tcs05 = 0; $tcs01 = 0;

        $companyMaster = \App\Models\CompanyMaster::where('company_name', $companyName)->first();
        if ($companyMaster) {
            $commPer = (float) $companyMaster->commission_percentage;
            $commission = round(($totalCharges * $commPer) / 100, 2);

            $gstPerc = (float) $companyMaster->gst_on_commission_percentage;
            if ($gstPerc == 0) {
                $gstPerc = (float) $companyMaster->gst_percentage;
            }

            $gst18 = round(($commission * $gstPerc) / 100, 2);
            $gst = $gst18;
            $tcs05 = round(($totalCharges * (float) $companyMaster->tcs_percentage) / 100, 2);
            $tds = round(($totalCharges * (float) $companyMaster->tds_percentage) / 100, 2);
            $tcs01 = $tds;
            $totalComm = $commission + $gst18 + $tcs05 + $tds;
        } else {
            $ota = OtaCommissionStructure::where('name', $companyName)->first();
            if ($ota) {
                $commPer = (float) $ota->value;
                $commission = round(($totalCharges * $commPer) / 100, 2);
                $gst18 = round($commission * 0.18, 2);
                $gst = $gst18;
                $tds = round(($totalCharges * 0.01), 2); // 1% TDS u/s 194-O
                $tcs05 = round(($totalCharges * 0.005), 2);
                $tcs01 = round(($totalCharges * 0.001), 2);
            }
            $totalComm = $commission + $gst18 + $tds + $tcs05 + $tcs01;
        }

        return [
            'comm_per' => $commPer, 'commission' => $commission, 'gst18' => $gst18, 'tds' => $tds,
            'gst' => $gst, 'tcs05' => $tcs05, 'tcs01' => $tcs01, 'total_commission' => $totalComm,
        ];
    }

    /**
     * Commission for one check-in: the amounts saved on the Invoice Modification page when
     * that record was edited, otherwise the company master percentages (computeCompanyCommission).
     */
    private function checkInCommission($ci, float $totalCharges): array
    {
        if ($ci->inv_commission === null) {
            return $this->computeCompanyCommission($ci->company_name, $totalCharges);
        }
        $commission = round((float) $ci->inv_commission, 2);
        $gst18 = round((float) $ci->inv_comm_gst, 2);
        $tcs05 = round((float) $ci->inv_tcs, 2);
        $tds = round((float) $ci->inv_tds, 2);

        return [
            'comm_per' => $totalCharges > 0 ? round($commission / $totalCharges * 100, 2) : 0,
            'commission' => $commission, 'gst18' => $gst18, 'tds' => $tds,
            'gst' => $gst18, 'tcs05' => $tcs05, 'tcs01' => $tds,
            'total_commission' => round($commission + $gst18 + $tcs05 + $tds, 2),
        ];
    }

    /**
     * A check-in's "Ota Payments" exactly as the Total Summary report shows it:
     * Total Charges − Total Adv − Total Commission (never negative). Used by Credit Clearance as the balance due.
     */
    public function otaPaymentsForCheckIn(\App\Models\CheckIn $ci): float
    {
        return $this->otaBreakdownForCheckIn($ci)['ota_payments'];
    }

    /** Total Summary's charges / advance / commission split / Ota Payments for one check-in. */
    public function otaBreakdownForCheckIn(\App\Models\CheckIn $ci): array
    {
        $actualRoomCount = $ci->reservation_id ? \App\Models\CheckIn::where('reservation_id', $ci->reservation_id)->count() : 0;
        $res = $ci->reservation_id ? \App\Models\Reservation::find($ci->reservation_id) : null;
        $effectiveRooms = $res ? max(1, $res->no_of_rooms, $actualRoomCount) : max(1, $actualRoomCount);

        $advances = Advance::where(function ($q) use ($ci) {
            if ($ci->reservation_id) {
                $q->where('reservation_id', $ci->reservation_id);
            } else {
                $q->where('room_number', $ci->room_number)->where('guest_name', $ci->check_in_guest_name);
            }
        })->get();

        $totalAdv = 0;
        $checkoutAdvSum = 0;
        foreach ($advances as $adv) {
            $type = strtoupper($adv->advance_type ?? '');
            $amount = (float) $adv->advance_amount;
            if (str_contains($type, 'CHECKOUT') || str_contains($type, 'CHECK OUT') || str_contains($type, 'CHECK-OUT')) {
                if (empty($adv->room_number) || $adv->room_number == $ci->room_number) {
                    $checkoutAdvSum += $amount;
                }
                continue;
            }
            $isMulti = (stripos($type, 'RESERVATION') !== false || empty($adv->room_number) || strpos($adv->room_number, ',') !== false);
            if ($isMulti) {
                $amount = round($amount / $effectiveRooms, 2);
            } elseif (!empty($adv->room_number) && $adv->room_number != $ci->room_number && strpos($adv->room_number, $ci->room_number) === false) {
                continue;
            }
            if ($amount > 0) {
                $totalAdv += $amount;
            }
        }
        $ciAdvBeforeCheckout = max(0, (float) $ci->advance_amt - $checkoutAdvSum);
        if ($totalAdv < $ciAdvBeforeCheckout) {
            $totalAdv = $ciAdvBeforeCheckout;
        }
        $totalAdv += $checkoutAdvSum;

        $ciNights = max(1, (int) $ci->no_of_nights);
        $storedBase = (float) $ci->total_charges;
        $totalCharges = ($storedBase > 0 && abs($storedBase + (float) $ci->total_tax - (float) $ci->total_gross) < 0.05)
            ? $storedBase
            : (float) $ci->room_charges * $ciNights;
        $comm = $this->checkInCommission($ci, $totalCharges);

        return [
            'total_charges' => round($totalCharges, 2),
            'total_adv' => round((float) $totalAdv, 2),
            'comm_per' => (float) $comm['comm_per'],
            'commission' => (float) $comm['commission'],
            'gst18' => (float) $comm['gst18'],
            'tcs05' => (float) $comm['tcs05'],
            'tcs01' => (float) $comm['tcs01'],
            'total_commission' => round((float) $comm['total_commission'], 2),
            // OTA Payments = Gross Amount (with tax) - Advance - Total Commission
            'ota_payments' => max(0, round(((float) $ci->total_gross > 0 ? (float) $ci->total_gross : $totalCharges) - (float) $totalAdv - $comm['total_commission'], 2)),
        ];
    }

    /**
     * Rate as per the company master (company + booking type + room type + food plan):
     * per-room rate for the number of persons (single / double / triple / quad, tax inclusive) x nights.
     * Null when no master row matches.
     */
    private static function masterRate($ci): ?float
    {
        static $masters = null;
        if ($masters === null) {
            $masters = \Illuminate\Support\Facades\DB::table('company_masters')->get();
        }
        $up = fn ($v) => strtoupper(trim((string) $v));
        $has = fn ($list, $v) => $v !== '' && in_array($v, array_map('trim', explode(',', $up($list))), true);
        $rows = $masters->filter(fn ($m) => $up($m->company_name) === $up($ci->company_name)
            && ($has($m->booking_types ?: $m->booking_type, $up($ci->booking_type)) || $up($m->booking_type) === $up($ci->booking_type))
            && ($has($m->room_types ?: $m->room_type, $up($ci->room_type)) || $up($m->room_type) === $up($ci->room_type)));
        if ($rows->isEmpty()) {
            return null;
        }
        $plan = $up($ci->ep_cp_plan);
        $m = $rows->first(fn ($r) => $has($r->breakfast_plans ?: $r->food_plan, $plan)) ?? $rows->first();

        $rates = [1 => $m->single_person_rate, 2 => $m->double_person_rate, 3 => $m->triple_person_rate, 4 => $m->quad_person_rate];
        $offered = array_filter($rates, fn ($v) => $v !== null && $v !== '');
        if (!$offered) {
            return null;
        }
        $persons = min(max(1, (int) $ci->no_of_guests), max(array_keys($offered)));
        $rate = (float) ($rates[$persons] ?? end($offered));
        return round($rate * max(1, (int) $ci->no_of_nights), 2);
    }

    public function guestSummary(Request $request)
    {
        $masterTax = \App\Models\Tax::first();
        $masterTaxValue = $masterTax ? (float) $masterTax->tax_value : 0;

        $query = CheckIn::whereIn(\DB::raw('UPPER(status)'), ['CHECKED-OUT', 'CHECKED OUT']);

        // Filter by Date Range (using check_out_date)
        if ($request->filled('this_month') && ($request->this_month == 'true' || $request->this_month == 1)) {
            $fromDate = \Carbon\Carbon::now()->startOfMonth()->format('Y-m-d');
            $toDate = \Carbon\Carbon::now()->endOfMonth()->format('Y-m-d');
            $query->whereBetween('check_out_date', [$fromDate, $toDate]);
            // Merge into request so that no-shows query later can also use these dates
            $request->merge(['from_date' => $fromDate, 'to_date' => $toDate]);
        } else if ($request->filled('today') && ($request->today == 'true' || $request->today == 1)) {
            $date = \Carbon\Carbon::today()->format('Y-m-d');
            $query->whereDate('check_out_date', $date);
            $request->merge(['from_date' => $date, 'to_date' => $date]);
        } else if ($request->filled('date')) {
            try {
                $date = \Carbon\Carbon::parse($request->date)->format('Y-m-d');
            } catch (\Exception $e) {
                $date = $request->date;
            }
            $query->whereDate('check_out_date', $date);
            $request->merge(['from_date' => $date, 'to_date' => $date]);
        } else if ($request->filled('from_date') && $request->filled('to_date')) {
            try {
                $fromDate = \Carbon\Carbon::parse($request->from_date)->format('Y-m-d');
            } catch (\Exception $e) {
                $fromDate = $request->from_date;
            }
            try {
                $toDate = \Carbon\Carbon::parse($request->to_date)->format('Y-m-d');
            } catch (\Exception $e) {
                $toDate = $request->to_date;
            }
            $query->whereBetween('check_out_date', [$fromDate, $toDate]);
            $request->merge(['from_date' => $fromDate, 'to_date' => $toDate]);
        }

        // --- FILTER BY LOW PRICE / LOW INVEST ADMIN ---
        if ($request->has('low_invest_admin')) {
            $lowInvestAdmin = filter_var($request->input('low_invest_admin'), FILTER_VALIDATE_BOOLEAN);
            $query->where('low_price', $lowInvestAdmin)->where('low_price_approved', $lowInvestAdmin);
        }
        if ($request->has('low_price')) {
            $lowPriceVal = filter_var($request->input('low_price'), FILTER_VALIDATE_BOOLEAN);
            $query->where('low_price', $lowPriceVal);
        }
        if ($request->has('low_price_approved')) {
            $approvedVal = filter_var($request->input('low_price_approved'), FILTER_VALIDATE_BOOLEAN);
            $query->where('low_price_approved', $approvedVal);
        }

        // Company dropdown: only that company's stays
        $companyFilter = trim((string) $request->input('company', ''));
        if ($companyFilter !== '' && strtoupper($companyFilter) !== 'ALL') {
            $query->where('company_name', $companyFilter);
        }

        // --- NEW: SEARCH FILTER ---
        // invoice_only=1 (mobile Invoice page): the search matches the invoice number only
        $invoiceOnly = $request->boolean('invoice_only');
        // search_all=1 (web Total Summary): the search looks in every text column of the report
        $searchAll = $request->boolean('search_all');
        if ($request->filled('search') && $searchAll) {
            $like = '%' . addcslashes(trim((string) $request->input('search')), '%_\\') . '%';
            $clearedIds = \App\Models\CreditClearanceItem::whereHas('clearance', fn ($q) => $q
                    ->where('trans_no', 'LIKE', $like)->orWhere('receipt_no', 'LIKE', $like))
                ->pluck('check_in_id')->filter()->unique();
            $query->where(function ($q) use ($like, $clearedIds) {
                $q->whereIn('id', $clearedIds);
                foreach (['booking_id', 'invoice_no', 'room_number', 'check_in_guest_name', 'booking_guest_name',
                    'guest_phone_no', 'booking_phone_no', 'company_name', 'credit_company', 'booking_type', 'room_type',
                    'ep_cp_plan', 'cust_gst_company', 'customer_gst_no', 'reference', 'remarks', 'id_proof_type',
                    'id_proof_no', 'visiting_purpose'] as $col) {
                    $q->orWhere($col, 'LIKE', $like);
                }
            });
        } elseif ($request->filled('search') && $invoiceOnly) {
            $query->where('invoice_no', 'LIKE', '%' . $request->input('search') . '%');
        } elseif ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('check_in_guest_name', 'LIKE', "%{$search}%")
                    ->orWhere('guest_phone_no', 'LIKE', "%{$search}%")
                    ->orWhere('booking_id', 'LIKE', "%{$search}%")
                    ->orWhere('room_number', 'LIKE', "%{$search}%")
                    // any invoice prefix (HMG-2026-0003, HOV-...) as stored on the stay
                    ->orWhere('invoice_no', 'LIKE', "%{$search}%");

                // Invoice No search logic
                if (str_contains(strtoupper($search), 'HOV-') || is_numeric($search)) {
                    $searchNum = (int) str_replace('HOV-', '', strtoupper($search));
                    $settings = \App\Models\InvoiceSetting::all();
                    $possibleIds = [$searchNum];
                    foreach ($settings as $setting) {
                        $possibleIds[] = $searchNum + $setting->check_in_offset;
                    }
                    $q->orWhereIn('id', $possibleIds)
                      ->orWhere('invoice_no', 'LIKE', "%{$search}%");
                }
            });
        }

        $checkIns = $query->orderBy('check_in_date', 'desc')->get();
        $reportData = [];
        $grandTotals = [
            'total_gross' => 0,
            'total_tax' => 0,
            'total_invoice' => 0,
            'total_adv' => 0,
            'cash' => 0,
            'upi' => 0,
            'card' => 0,
            'cheque' => 0,
            'bank' => 0,
            'credit' => 0,
            'refund' => 0,
            'commission' => 0,
            'gst18' => 0,
            'tds' => 0,
            'gst' => 0,
            'tcs05' => 0,
            'tcs01' => 0,
            'total_commission' => 0,
            'total_charges' => 0,
            'ota_payments' => 0,
            'pay_at_hotel' => 0,
        ];

        // Low Price Data Report (low_invest_admin / low_price filter)
        $lowPriceOnly = filter_var($request->input('low_invest_admin'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('low_price'), FILTER_VALIDATE_BOOLEAN);

        foreach ($checkIns as $ci) {
            // Calculate effective rooms for splitting reservation-level amounts
            $actualRoomCount = \App\Models\CheckIn::where('reservation_id', $ci->reservation_id)->count();
            $res = \App\Models\Reservation::find($ci->reservation_id);
            $effectiveRooms = $res ? max(1, $res->no_of_rooms, $actualRoomCount) : max(1, $actualRoomCount);

            // 1. Fetch Advances
            $advances = Advance::where(function($q) use ($ci) {
                if ($ci->reservation_id) {
                    $q->where('reservation_id', $ci->reservation_id);
                } else {
                    $q->where('room_number', $ci->room_number)
                      ->where('guest_name', $ci->check_in_guest_name);
                }
            })->get();

            $roomAdvances = [];
            $checkoutAdvSum = 0;
            foreach ($advances as $adv) {
                $type = strtoupper($adv->advance_type ?? '');

                $amount = (float) $adv->advance_amount;
                // Money paid at checkout is logged as an Advance (type CHECKOUT PAY) but belongs in Ch-Out Pay
                if (str_contains($type, 'CHECKOUT') || str_contains($type, 'CHECK OUT') || str_contains($type, 'CHECK-OUT')) {
                    if (empty($adv->room_number) || $adv->room_number == $ci->room_number) {
                        $checkoutAdvSum += $amount;
                    }
                    continue;
                }
                $isMulti = (stripos($type, 'RESERVATION') !== false || empty($adv->room_number) || strpos($adv->room_number, ',') !== false);
                
                if ($isMulti) {
                    $amount = round($amount / $effectiveRooms, 2);
                } else if (!empty($adv->room_number) && $adv->room_number != $ci->room_number && strpos($adv->room_number, $ci->room_number) === false) {
                    continue; // Skip advances strictly meant for another room
                }
                
                if ($amount > 0) {
                    $roomAdvances[] = [
                        'pay_mode' => $adv->pay_mode,
                        'amount' => $amount
                    ];
                }
            }
            
            $totalAdv = collect($roomAdvances)->sum('amount');
            // check_ins.advance_amt also includes the checkout payment
            $ciAdvBeforeCheckout = max(0, (float)$ci->advance_amt - $checkoutAdvSum);
            if ($totalAdv < $ciAdvBeforeCheckout) {
                $totalAdv = $ciAdvBeforeCheckout;
            }

            $advDetails = collect($roomAdvances)->map(function ($adv) {
                $amount = $adv['amount'];
                $amountVal = ($amount == floor($amount)) ? (int)$amount : number_format($amount, 2, '.', '');
                return $adv['pay_mode'] . "-" . $amountVal;
            })->implode(', ');

            if (empty($advDetails) && (float)$ci->advance_amt > 0) {
                $amt = (float)$ci->advance_amt;
                $amtVal = ($amt == floor($amt)) ? (int)$amt : number_format($amt, 2, '.', '');
                $advDetails = ($ci->pay_mode ?: 'CASH') . '-' . $amtVal;
            }

            // 2. Fetch Additional Services
            $services = GuestAdditionalService::where(function ($q) use ($ci) {
                $q->where('check_in_id', $ci->id);
                if ($ci->reservation_id)
                    $q->orWhere('reservation_id', $ci->reservation_id);
            })->get();
            
            $addlTotal = 0;
            $addlDetailsArr = [];
            foreach ($services as $s) {
                $amount = (float) $s->present_paid;
                // If the service is tied to the reservation but not specifically this check_in, split it
                if ($s->check_in_id == null && $s->reservation_id) {
                    $amount = round($amount / $effectiveRooms, 2);
                } else if ($s->check_in_id != null && $s->check_in_id != $ci->id) {
                    continue;
                }

                if ($amount <= 0) {
                    continue;
                }

                $addlTotal += $amount;

                $serviceName = strtoupper(str_replace(' ', '', $s->service_name));
                $payMode = $s->payment_mode ? strtoupper(str_replace(' ', '', $s->payment_mode)) : '';
                $amountVal = ($amount == floor($amount)) ? (int)$amount : $amount;

                // The service payment's Day Amount receipt no (e.g. "Rcp-0135-UPI 400/-"), like Advance Details
                $srvReceipt = trim((string) DayAmountTransaction::where('guest_additional_service_id', $s->id)->value('receipt_no'));
                if ($srvReceipt !== '') {
                    $detailsStr = $serviceName . '_' . $srvReceipt;
                } elseif ($payMode) {
                    $detailsStr = $serviceName . '_' . $payMode . '_' . $amountVal;
                } else {
                    $detailsStr = $serviceName . '_' . $amountVal;
                }

                $addlDetailsArr[] = $detailsStr;
            }
            $addlDetails = implode(', ', $addlDetailsArr);

            // 3. Fetch Transactions (Robust check: reservation_id or room+name match during check-in period)
            $txQuery = DayAmountTransaction::query();
            if ($ci->reservation_id) {
                $txQuery->where('reservation_id', $ci->reservation_id);
            } else {
                $txQuery->where('room_number', $ci->room_number)
                    ->where('date', '>=', $ci->check_in_date)
                    ->where(function($q) use ($ci) {
                        $q->where('guest_name', $ci->check_in_guest_name)
                          ->orWhere('check_in_guest_name', $ci->check_in_guest_name);
                    });
                if ($ci->check_out_date) {
                    $txQuery->where('date', '<=', \Carbon\Carbon::parse($ci->check_out_date)->format('Y-m-d'));
                }
            }
            $txs = $txQuery->get();

            $cash = 0; $upi = 0; $bank = 0; $card = 0; $cheque = 0; $refund = 0;
            $checkoutPay = 0;
            $checkoutPayDetailsArr = [];
            $advReceiptsArr = [];
            $refundVouchersArr = [];
            $validTxs = collect();
            
            foreach ($txs as $t) {
                // Credit Clearance rows are the OTA paying the hotel later, not the stay's own payments
                if (stripos((string) $t->payment_type, 'CREDIT CLEARANCE') !== false) {
                    continue;
                }
                $txRoom = $t->room_number ?? '';
                $isMulti = (stripos($t->payment_type, 'RESERVATION') !== false || empty($txRoom) || $txRoom === 'NA' || strpos($txRoom, ',') !== false);
                
                $divisor = $isMulti ? $effectiveRooms : 1;
                
                if (!$isMulti && $txRoom != $ci->room_number && strpos($txRoom, $ci->room_number) === false) {
                    continue; // Belongs strictly to another room
                }
                
                $tCash = round((float) $t->cash / $divisor, 2);
                $tUpi = round((float) $t->upi / $divisor, 2);
                $tPm = strtoupper(trim((string)($t->old_pay_mode ?: $t->adv_type ?: $t->payment_type ?: '')));
                $isBankMode = in_array($tPm, ['BANK', 'ONLINE']) || str_contains($tPm, 'BANK') || str_contains(strtoupper((string)($t->receipt_no ?? '')), 'BANK');
                $tBank = $isBankMode ? round((float)($t->old_amount > 0 ? $t->old_amount : 0) / $divisor, 2) : 0;
                $tCard = round((float) $t->card / $divisor, 2);
                $tCheque = round((float) $t->cheque / $divisor, 2);
                $tRefund = round((float) $t->refund / $divisor, 2);
                $tCredit = round((float) $t->credit / $divisor, 2);

                $cash += $tCash;
                $upi += $tUpi;
                $bank += $tBank;
                $card += $tCard;
                $cheque += $tCheque;
                $refund += $tRefund;
                
                if ($tRefund > 0 && !empty(trim($t->receipt_no))) {
                    if (!in_array(trim($t->receipt_no), $refundVouchersArr)) {
                        $refundVouchersArr[] = trim($t->receipt_no);
                    }
                }
                
                $tPayTypeUpper = strtoupper((string) $t->payment_type);
                $isCheckoutPayTx = (str_contains($tPayTypeUpper, 'CHECKOUT') || str_contains($tPayTypeUpper, 'CHECK-OUT') || str_contains($tPayTypeUpper, 'CHECK OUT'))
                    && !str_contains($tPayTypeUpper, 'TIME UPDATE') && !str_contains($tPayTypeUpper, 'CHECKOUTTIME')
                    && !str_contains($tPayTypeUpper, 'ROLL');
                $tReceipt = trim((string) $t->receipt_no);
                $tPaidNonCredit = $tCash + $tUpi + $tCard + $tCheque + $tBank;

                // Advance Details: the advance's Day Amount receipt no (e.g. "Rcp-0081-UPI 1000/-")
                if (!$isCheckoutPayTx && $tPaidNonCredit > 0 && $tReceipt !== ''
                    && (str_contains($tPayTypeUpper, 'ADVANCE') || str_contains(strtoupper((string) $t->adv_type), 'ADVANCE'))
                    && !in_array($tReceipt, $advReceiptsArr)) {
                    $advReceiptsArr[] = $tReceipt;
                }

                if ($isCheckoutPayTx) {
                    $checkoutPay += ($tCash + $tUpi + $tCard + $tCheque + $tCredit + $tBank);

                    $fmt = function($amt) {
                        return ($amt == floor($amt)) ? (int)$amt : number_format($amt, 2, '.', '');
                    };
                    // Paid checkout: show its receipt no (e.g. "Rcp-0082-UPI 500/-"); credit has no receipt
                    if ($tPaidNonCredit > 0 && $tReceipt !== '') {
                        $checkoutPayDetailsArr[] = $tReceipt;
                        // also listed under Advance Details (Total Adv includes the checkout payment)
                        if (!in_array($tReceipt, $advReceiptsArr)) {
                            $advReceiptsArr[] = $tReceipt;
                        }
                        $tCash = $tUpi = $tCard = $tCheque = $tBank = 0;
                    }
                    if ($tCash > 0) $checkoutPayDetailsArr[] = "CASH-" . $fmt($tCash);
                    if ($tUpi > 0) $checkoutPayDetailsArr[] = "UPI-" . $fmt($tUpi);
                    if ($tCard > 0) $checkoutPayDetailsArr[] = "CARD-" . $fmt($tCard);
                    if ($tCheque > 0) $checkoutPayDetailsArr[] = "CHEQUE-" . $fmt($tCheque);
                    if ($tCredit > 0) $checkoutPayDetailsArr[] = "CREDIT-" . $fmt($tCredit);
                    if ($tBank > 0) $checkoutPayDetailsArr[] = "BANK-" . $fmt($tBank);
                }
                
                $validTxs->push($t);
            }

            $txsWithReceipt = $validTxs->filter(function($t) { return !empty(trim((string) $t->receipt_no)); });
            $receiptNos = "";
            $txDates = "";
            $txNos = "";
            $checkoutPayDetails = implode(', ', $checkoutPayDetailsArr);
            if (!empty($advReceiptsArr)) {
                $advDetails = implode(', ', $advReceiptsArr);
            }
            // Total Adv = advances + money paid at checkout (also shown separately in Ch-Out Pay)
            $totalAdv = (float) $totalAdv + $checkoutAdvSum;
            $refundVouchers = implode(', ', $refundVouchersArr);

            // 4. Commission Calculation
            // Charges = the tax-exclusive tariff (as on the invoice page). A tax-inclusive room charge (Include Tax)
            // keeps the tax inside room_charges, so use the stored base total_charges (gross - tax) when it adds up
            $ciNights = max(1, (int) $ci->no_of_nights);
            $storedBase = (float) $ci->total_charges;
            $totalCharges = ($storedBase > 0 && abs($storedBase + (float) $ci->total_tax - (float) $ci->total_gross) < 0.05)
                ? $storedBase
                : (float) $ci->room_charges * $ciNights;
            $chargesPerNight = round($totalCharges / $ciNights, 2);
            [$commPer, $commission, $gst18, $tds, $gst, $tcs05, $tcs01, $totalComm] = array_values($this->checkInCommission($ci, $totalCharges));

            $totalInvoice = (float) $ci->total_gross;
            $totalPayments = ($cash + $upi + $bank + $card + $cheque);
            // Credit = the stay's own credit (cash totals also hold additional-service payments like Early Checkin)
            // A credit stay: flagged, or checked out on CREDIT pay mode with a credit amount
            $ciIsCredit = (bool) $ci->is_credit
                || (strtoupper((string) $ci->pay_mode) === 'CREDIT' && (float) $ci->credit > 0);
            $creditAmount = $ciIsCredit ? ((float)$ci->credit > 0 ? (float)$ci->credit : max(0, $totalInvoice - $totalPayments)) : 0;

            // Credit Clearance: money the OTA / company paid for this stay later. It shows in its pay mode
            // column (Bank etc.) with Receipt No / Trans Date / Trans No; once the Ota Payments due is fully
            // received the Credit becomes 0 (a part payment reduces it)
            $clrItems = \App\Models\CreditClearanceItem::with('clearance')->where('check_in_id', $ci->id)->orderBy('id')->get();
            $clrReceived = 0;
            if ($clrItems->isNotEmpty()) {
                $clrRcp = []; $clrDates = []; $clrNos = [];
                foreach ($clrItems as $it) {
                    $amt = round((float) $it->paid_amount, 2);
                    $clrReceived += $amt;
                    switch (strtoupper((string) ($it->clearance?->pay_mode ?: 'BANK'))) {
                        case 'CASH': $cash += $amt; break;
                        case 'UPI': $upi += $amt; break;
                        case 'CARD': $card += $amt; break;
                        case 'CHEQUE': $cheque += $amt; break;
                        default: $bank += $amt;
                    }
                    if ($it->clearance) {
                        $clrRcp[] = $it->receiptNo(); // "Rcp-0138-BANK 1002.52/-"
                        $clrDates[] = $it->clearance->trans_date ? \Carbon\Carbon::parse($it->clearance->trans_date)->format('d-m-Y') : '';
                        $clrNos[] = $it->clearance->trans_no;
                    }
                }
                $otaDue = max(0, round($totalCharges - (float) $totalAdv - $totalComm, 2));
                if ($creditAmount > 0) {
                    $creditAmount = ($otaDue - $clrReceived <= 0.009) ? 0 : max(0, round($creditAmount - $clrReceived, 2));
                }
                $receiptNos = implode(', ', array_filter($clrRcp));
                $txDates = implode(', ', array_filter($clrDates));
                $txNos = implode(', ', array_filter($clrNos));
            }

            // Overpaid stay (tariff lowered after payment, e.g. paid 750 for a 735 bill) with no refund recorded yet:
            // the extra amount is due back to the guest, show it as the refund
            $isCiClosedForRefund = in_array(strtoupper((string) $ci->status), ['CHECKED-OUT', 'CHECKED_OUT']);
            $overpaid = round((float) $ci->advance_amt - $totalInvoice, 2);
            // (paise left over from rounding, e.g. 1326.25 paid on a 1326 bill, is not a refund)
            if ($refund <= 0 && $isCiClosedForRefund && $overpaid >= 1) {
                $refund = $overpaid;
            }

            $grandTotals['total_gross'] += (float) $ci->total_gross;
            $grandTotals['total_tax'] += (float) $ci->total_tax;
            $grandTotals['total_invoice'] += $totalInvoice;
            $grandTotals['total_adv'] += (float) $totalAdv;
            $grandTotals['checkout_pay'] = ($grandTotals['checkout_pay'] ?? 0) + $checkoutPay;
            $grandTotals['cash'] += $cash;
            $grandTotals['upi'] += $upi;
            $grandTotals['card'] += $card;
            $grandTotals['cheque'] += $cheque;
            $grandTotals['bank'] += $bank;
            $grandTotals['credit'] += $creditAmount;
            $grandTotals['refund'] += $refund;
            $grandTotals['commission'] += $commission;
            $grandTotals['gst18'] += $gst18;
            $grandTotals['tds'] += $tds;
            $grandTotals['gst'] += $gst;
            $grandTotals['tcs05'] += $tcs05;
            $grandTotals['tcs01'] += $tcs01;
            $grandTotals['total_commission'] += $totalComm;
            $grandTotals['total_charges'] += $totalCharges;
            // OTA Payments = Gross Amount (with tax) - Advance - Total Commission (never negative);
            // Pay At Hotel = what the OTA / company paid through Credit Clearance
            $otaPayments = max(0, round(($totalInvoice > 0 ? $totalInvoice : $totalCharges) - (float) $totalAdv - $totalComm, 2));
            $payAtHotel = round($clrReceived, 2);
            $grandTotals['ota_payments'] += $otaPayments;
            $grandTotals['pay_at_hotel'] += $payAtHotel;

            // 5. Build Row Data
            $invoiceNo = $ci->print_bill ? $ci->invoice_no : '';
            if ($ci->print_bill && empty($invoiceNo)) {
                \Illuminate\Support\Facades\DB::transaction(function () use (&$invoiceNo, $ci) {
                    $invoiceNo = $this->generateInvoiceNo('HOV');
                    $ci->invoice_no = $invoiceNo;
                    $ci->save();
                });
            }

            $origGross = (float)($ci->original_gross > 0 ? $ci->original_gross : $ci->total_gross);
            $finalGross = (float)$ci->total_gross;
            $hikePrice = (float)($ci->hike_price > 0 ? $ci->hike_price : max(0, round($origGross - $finalGross, 2)));
            $adminUser = $ci->low_price_changed_by ?? $ci->tariff_by ?? 'Admin';
            $dateTimeStr = $ci->created_at ? $ci->created_at->format('d-m-Y H:i A') : ($ci->check_out_date ? date('d-m-Y', strtotime($ci->check_out_date)) . ' ' . ($ci->check_out_time ?? '00:00:00') : '');

            $reportData[] = [
                'invoice_no' => $invoiceNo,
                'guest_name' => $ci->check_in_guest_name,
                'room_no' => $ci->room_number,
                'company_name' => $ci->company_name,
                'booking_id' => $ci->booking_id,
                'phone_no' => $ci->guest_phone_no,
                // actual arrival (original_check_in_*), as shown in the booking bar; booking time only as fallback
                'check_in_date' => ($ci->original_check_in_date ?: $ci->check_in_date)
                    ? \Carbon\Carbon::parse($ci->getRawOriginal('original_check_in_date') ?: $ci->getRawOriginal('check_in_date'))->format('Y-m-d')
                    : null,
                'check_in_time' => ($ci->original_check_in_time ?: $ci->check_in_time)
                    ? date('H:i', strtotime($ci->original_check_in_time ?: $ci->check_in_time))
                    : ($ci->created_at ? $ci->created_at->format('H:i') : ''),
                'booking_check_in_date' => $ci->check_in_date,
                'booking_check_in_time' => $ci->check_in_time ? date('H:i', strtotime($ci->check_in_time)) : '',
                'check_out_date' => $ci->check_out_date,
                'check_out_time' => $ci->check_out_time ? date('H:i', strtotime($ci->check_out_time)) : ($ci->updated_at ? $ci->updated_at->format('H:i') : ''),
                'persons' => $ci->no_of_guests,
                'room_type' => $ci->room_type,
                'booking_type' => $ci->booking_type,
                'food_plan' => $ci->ep_cp_plan,
                'charges' => $chargesPerNight,
                'nights' => (int) $ci->no_of_nights,
                'total_charges' => $totalCharges,
                'original_gross' => $origGross,
                'master_rate' => $lowPriceOnly ? self::masterRate($ci) : null,
                'checkin_by' => $ci->tariff_by, // user who did the check-in ('tariff_by' below is the low price admin)
                'total_gross' => (float) $ci->total_gross,
                'hike_price' => $hikePrice,
                'hike_price_formatted' => number_format($hikePrice, 2),
                'price_difference' => $hikePrice,
                'admin_user_by' => $adminUser,
                'admin_user' => $adminUser,
                'tariff_by' => $adminUser,
                'low_price_changed_by' => $adminUser,
                'date_time' => $dateTimeStr,
                'low_price' => (bool)$ci->low_price,
                'low_price_approved' => (bool)$ci->low_price_approved,
                'low_invest_admin' => (bool)($ci->low_price && $ci->low_price_approved),
                'total_tax' => (float) $ci->total_tax,
                'total_invoice' => $totalInvoice,
                'total_adv' => (float) $totalAdv,
                'balance_amt' => (float) $ci->balance_amt,
                'balance' => (float) $ci->balance_amt,
                'advance_payment_details' => $advDetails,
                'additional_services_details' => $addlDetails,
                'addl_total' => (float) $addlTotal,
                'cash' => (float) $cash,
                'upi' => (float) $upi,
                'card' => (float) $card,
                'cheque' => (float) $cheque,
                'bank' => (float) $bank,
                'credit' => (float) $creditAmount,
                'refund' => (float) $refund,
                'refund_voucher' => $refundVouchers,
                'pay_mode' => $ci->pay_mode,
                // Who the credit is billed to: the chosen credit company, else the booking company (e.g. TREEBO)
                'credit_company' => $creditAmount > 0 ? ($ci->credit_company ?: $ci->company_name) : '',
                'comm_per' => (float) $commPer,
                'commission' => (float) $commission,
                'gst_18' => (float) $gst18,
                'tds' => (float) $tds,
                'gst' => (float) $gst,
                'tcs_05' => (float) $tcs05,
                'tcs_01' => (float) $tcs01,
                'total_commission' => (float) $totalComm,
                'ota_payments' => $otaPayments,
                'pay_at_hotel' => $payAtHotel,
                'checkout_pay' => $checkoutPay,
                'checkout_payment_details' => $checkoutPayDetails,
                'receipt_no' => $receiptNos,
                'transaction_date' => $txDates,
                'transaction_no' => $txNos,
                'guest_gst_company' => $ci->cust_gst_company,
                'guest_gst_no' => $ci->customer_gst_no,
                'reference' => $ci->reference,
                'remark' => $ci->remarks,
                'id_proof_type' => $ci->id_proof_type,
                'id_proof_no' => $ci->id_proof_no,
                'state' => $ci->state,
                'city_name' => $ci->city_name,
                'address' => $ci->address,
                'visiting_purpose' => $ci->visiting_purpose,
                'citizenship' => $ci->citizenship,
                'country_name' => $ci->country_name,
                'check_in_guest_name' => $ci->check_in_guest_name,
                'guest_phone_no' => $ci->guest_phone_no,
                'child' => $ci->child,
                'guest_images' => $ci->guest_images ?? [],
                'master_tax_value' => $masterTaxValue,
                'reservation_id' => $ci->reservation_id,
                'id' => $ci->id,
                'no_show' => false,
                'created_at_val' => $ci->created_at ? $ci->created_at->timestamp : 0,
            ];
        }

        // --- NEW: FETCH NO SHOW RESERVATIONS ---
        $resQuery = \App\Models\Reservation::query()->where('status', 'NO SHOW');
        if ($request->filled('from_date') && $request->filled('to_date')) {
            $fromDate = $request->from_date . ' 00:00:00';
            $toDate = $request->to_date . ' 23:59:59';
            $resQuery->whereBetween('updated_at', [$fromDate, $toDate]);
        }
        if ($companyFilter !== '' && strtoupper($companyFilter) !== 'ALL') {
            $resQuery->where('company_name', $companyFilter);
        }
        if ($request->filled('search') && $searchAll) {
            $like = '%' . addcslashes(trim((string) $request->input('search')), '%_\\') . '%';
            $resQuery->where(function ($q) use ($like) {
                foreach (['booking_id', 'invoice_no', 'room_invoice_nos', 'room_number', 'guest_name', 'phone_no',
                    'company_name', 'booking_type', 'room_type', 'food_plan', 'reference', 'status'] as $col) {
                    $q->orWhere($col, 'LIKE', $like);
                }
            });
        } elseif ($request->filled('search') && $invoiceOnly) {
            $search = $request->input('search');
            $resQuery->where(fn ($q) => $q->where('invoice_no', 'LIKE', "%{$search}%")
                ->orWhere('room_invoice_nos', 'LIKE', "%{$search}%"));
        } elseif ($request->filled('search')) {
            $search = $request->input('search');
            $resQuery->where(function ($q) use ($search) {
                $q->where('guest_name', 'LIKE', "%{$search}%")
                    ->orWhere('phone_no', 'LIKE', "%{$search}%")
                    ->orWhere('booking_id', 'LIKE', "%{$search}%")
                    ->orWhere('room_number', 'LIKE', "%{$search}%")
                    // No Show invoice (HMG-2026-0003 / "0003"), also the per-room invoices of a multi-room No Show
                    ->orWhere('invoice_no', 'LIKE', "%{$search}%")
                    ->orWhere('room_invoice_nos', 'LIKE', "%{$search}%");

                if (str_contains(strtoupper($search), 'RES-') || is_numeric($search)) {
                    $searchNum = (int) str_replace('RES-', '', strtoupper($search));
                    $settings = \App\Models\InvoiceSetting::all();
                    $possibleIds = [$searchNum];
                    foreach ($settings as $setting) {
                        $possibleIds[] = $searchNum + $setting->reservation_offset;
                    }
                    $q->orWhereIn('id', $possibleIds)
                      ->orWhere('booking_id', 'LIKE', "%{$search}%"); // Added booking_id as a fallback or if it's stored there
                }
            });
        }
        // Low Price Data Report: only low price check-ins, a No Show is never a low price booking
        $noShows = $lowPriceOnly ? collect() : $resQuery->orderBy('check_in_date', 'desc')->get();

        foreach ($noShows as $res) {
            $advances = Advance::where('reservation_id', $res->id)->get();
            $totalAdv = $advances->sum(fn($a) => (float) $a->advance_amount);
            $advDetails = $advances->map(function ($adv) {
                $amt = (float) $adv->advance_amount;
                $amtVal = ($amt == floor($amt)) ? (int)$amt : number_format($amt, 2, '.', '');
                return $adv->pay_mode . "-" . $amtVal;
            })->implode(', ');

            $txs = DayAmountTransaction::where('reservation_id', $res->id)->get();
            $cash = $txs->sum(fn($t) => (float) $t->cash);
            $upi = $txs->sum(fn($t) => (float) $t->upi);
            $bank = $txs->sum(function($t) {
                $pm = strtoupper(trim((string)($t->old_pay_mode ?: $t->adv_type ?: $t->payment_type ?: '')));
                if (in_array($pm, ['BANK', 'ONLINE']) || str_contains($pm, 'BANK') || str_contains(strtoupper((string)$t->receipt_no), 'BANK')) {
                    return (float)($t->old_amount > 0 ? $t->old_amount : 0);
                }
                return 0;
            });
            $card = $txs->sum(fn($t) => (float) $t->card);
            $cheque = $txs->sum(fn($t) => (float) $t->cheque);
            $refund = $txs->sum(fn($t) => (float) $t->refund);
            $txsWithReceipt = $txs->filter(function($t) { return !empty(trim((string) $t->receipt_no)); });
            $receiptNos = "";
            $txDates = "";
            $txNos = "";

            $totalInvoice = (float) $res->total_gross_amt;

            // No Show is billed like a stay: gross is tax-inclusive, the unpaid part goes to credit
            // (same as User Shift / Date Wise), and company commission applies on the tariff.
            $resNights = max(1, (int) $res->no_of_nights);
            $resTariff = $masterTaxValue > 0 ? round($totalInvoice / (1 + $masterTaxValue / 100), 2) : $totalInvoice;
            $resTax = round($totalInvoice - $resTariff, 2);
            // balance goes to credit only when an advance was paid
            $resCredit = \App\Models\Reservation::noShowCredit($res, $totalInvoice);
            [$commPer, $commission, $gst18, $tds, $gst, $tcs05, $tcs01, $totalComm] = array_values($this->computeCompanyCommission($res->company_name, $resTariff));
            // OTA Payments = Gross Amount (with tax) - Advance - Total Commission (never negative); Pay At Hotel = 0
            $resOtaPayments = max(0, round($totalInvoice - (float) $totalAdv - $totalComm, 2));
            $resPayAtHotel = 0;

            $invoiceNo = $res->invoice_no;

            $noShowRow = [
                'invoice_no' => $invoiceNo,
                'guest_name' => $res->guest_name,
                'room_no' => $res->room_number,
                'company_name' => $res->company_name,
                'booking_id' => $res->booking_id,
                'phone_no' => $res->phone_no,
                'check_in_date' => $res->check_in_date ? \Carbon\Carbon::parse($res->check_in_date)->format('Y-m-d') : null,
                'check_in_time' => $res->created_at->format('H:i'),
                'check_out_date' => $res->check_out_date ? \Carbon\Carbon::parse($res->check_out_date)->format('Y-m-d') : null,
                'check_out_time' => $res->updated_at->format('H:i'),
                'persons' => $res->no_of_persons,
                'room_type' => $res->room_type,
                'booking_type' => $res->booking_type,
                'food_plan' => $res->food_plan,
                'charges' => round($resTariff / $resNights, 2),
                'nights' => (int) $res->no_of_nights,
                'total_charges' => $resTariff,
                'total_gross' => (float) $res->total_gross_amt,
                'total_tax' => $resTax,
                'total_invoice' => $totalInvoice,
                'total_adv' => (float) $totalAdv,
                'balance_amt' => (float) $res->balance_amt,
                'balance' => (float) $res->balance_amt,
                'advance_payment_details' => $advDetails,
                'additional_services_details' => '',
                'addl_total' => 0,
                'cash' => (float) $cash,
                'upi' => (float) $upi,
                'card' => (float) $card,
                'cheque' => (float) $cheque,
                'bank' => (float) $bank,
                'credit' => $resCredit,
                'refund' => (float) $refund,
                'refund_voucher' => '',
                'pay_mode' => $res->pay_mode ?? null,
                'credit_company' => $resCredit > 0 ? (string) $res->company_name : '',
                'comm_per' => (float) $commPer,
                'commission' => (float) $commission,
                'gst_18' => (float) $gst18,
                'tds' => (float) $tds,
                'gst' => (float) $gst,
                'tcs_05' => (float) $tcs05,
                'tcs_01' => (float) $tcs01,
                'total_commission' => (float) $totalComm,
                'ota_payments' => $resOtaPayments,
                'pay_at_hotel' => $resPayAtHotel,
                'checkout_pay' => 0,
                'receipt_no' => $receiptNos,
                'transaction_date' => $txDates,
                'transaction_no' => $txNos,
                'guest_gst_company' => '',
                'guest_gst_no' => '',
                'reference' => $res->reference,
                'remark' => 'NO SHOW',
                'id_proof_type' => '',
                'id_proof_no' => '',
                'state' => '',
                'city_name' => '',
                'address' => '',
                'visiting_purpose' => '',
                'citizenship' => '',
                'country_name' => '',
                'check_in_guest_name' => $res->guest_name,
                'guest_phone_no' => $res->phone_no,
                'child' => 0,
                'guest_images' => [],
                'master_tax_value' => $masterTaxValue,
                'reservation_id' => $res->id,
                'id' => 'RES-'.$res->id,
                'no_show' => true,
                'created_at_val' => $res->created_at->timestamp,
            ];

            // Multi-room No Show: one row per room, each with its share of the amounts (the last room takes
            // the rounding remainder so the rows add up exactly). Grand totals below stay on the whole booking.
            $noShowRooms = array_values(array_filter(array_map('trim', explode(',', (string) $res->room_number))));
            $roomCount = max(1, count($noShowRooms), 1);
            if ($roomCount > 1) {
                $splitKeys = ['charges', 'total_charges', 'total_gross', 'total_tax', 'total_invoice', 'total_adv',
                    'balance_amt', 'balance', 'cash', 'upi', 'card', 'cheque', 'bank', 'credit', 'refund',
                    'commission', 'gst_18', 'tds', 'gst', 'tcs_05', 'tcs_01', 'total_commission', 'ota_payments', 'pay_at_hotel'];
                $persons = (int) $res->no_of_persons;
                foreach ($noShowRooms as $i => $roomNo) {
                    $isLast = ($i === $roomCount - 1);
                    $row = $noShowRow;
                    $row['room_no'] = $roomNo;
                    // Each room has its own invoice number (assigned when marked No Show)
                    $row['invoice_no'] = ((array) ($res->room_invoice_nos ?? []))[$roomNo] ?? $noShowRow['invoice_no'];
                    foreach ($splitKeys as $k) {
                        $total = (float) ($noShowRow[$k] ?? 0);
                        $share = round($total / $roomCount, 2);
                        $row[$k] = $isLast ? round($total - $share * ($roomCount - 1), 2) : $share;
                    }
                    // Persons spread over the rooms (first rooms take the remainder)
                    $row['persons'] = intdiv($persons, $roomCount) + ($i < $persons % $roomCount ? 1 : 0);
                    $reportData[] = $row;
                }
            } else {
                $reportData[] = $noShowRow;
            }

            // Grand totals
            $grandTotals['total_gross'] += (float) $res->total_gross_amt;
            $grandTotals['total_tax'] += $resTax;
            $grandTotals['total_invoice'] += $totalInvoice;
            $grandTotals['total_adv'] += (float) $totalAdv;
            $grandTotals['cash'] += $cash;
            $grandTotals['upi'] += $upi;
            $grandTotals['card'] += $card;
            $grandTotals['cheque'] += $cheque;
            $grandTotals['bank'] += $bank;
            $grandTotals['credit'] += $resCredit;
            $grandTotals['refund'] += $refund;
            $grandTotals['commission'] += $commission;
            $grandTotals['gst18'] += $gst18;
            $grandTotals['tds'] += $tds;
            $grandTotals['gst'] += $gst;
            $grandTotals['tcs05'] += $tcs05;
            $grandTotals['tcs01'] += $tcs01;
            $grandTotals['total_commission'] += $totalComm;
            $grandTotals['total_charges'] += $resTariff;
            $grandTotals['ota_payments'] += $resOtaPayments;
            $grandTotals['pay_at_hotel'] += $resPayAtHotel;
        }

        // Sort by invoice number descending (latest first)
        usort($reportData, function($a, $b) {
            $invA = $a['invoice_no'] ?? '';
            $invB = $b['invoice_no'] ?? '';
            if ($invA === $invB) {
                return $b['created_at_val'] <=> $a['created_at_val'];
            }
            if (empty($invA)) return 1;
            if (empty($invB)) return -1;
            return strnatcasecmp($invB, $invA);
        });

        return response()->json([
            'data' => $reportData,
            'summary' => $grandTotals,
            'master_tax_value' => $masterTaxValue
        ]);
    }

    /**
     * Update guest details directly from summary report
     */
    public function update(Request $request, $id)
    {
        $checkIn = CheckIn::find($id);
        if (!$checkIn) {
            return response()->json(['error' => 'Record not found'], 404);
        }

        // Map report keys to database columns
        $input = $request->all();
        $mappedData = [];

        $mapping = [
            'guest_name'        => 'check_in_guest_name',
            'room_no'           => 'room_number',
            'room_number'       => 'room_number',
            'phone_no'          => 'guest_phone_no',
            'persons'           => 'no_of_guests',
            'food_plan'         => 'ep_cp_plan',
            'charges'           => 'room_charges',
            'nights'            => 'no_of_nights',
            'guest_gst_no'      => 'customer_gst_no',
            'guest_gst_company'  => 'cust_gst_company',
            'remark'            => 'remarks',
            'total_invoice'     => 'total_invoice_amount',
            'admin_user'        => 'tariff_by',
            'admin_user_by'     => 'tariff_by',
        ];

        foreach ($input as $key => $value) {
            $dbKey = $mapping[$key] ?? $key;
            $mappedData[$dbKey] = $value;
        }

        $validated = \Validator::make($mappedData, [
            'booking_guest_name'  => 'nullable|string',
            'check_in_guest_name' => 'nullable|string',
            'room_number'         => 'nullable|string',
            'company_name'        => 'nullable|string',
            'booking_id'          => 'nullable|string',
            'guest_phone_no'      => 'nullable|string',
            'booking_phone_no'    => 'nullable|string',
            'check_in_date'       => 'nullable|date',
            'check_out_date'      => 'nullable|date',
            'check_in_time'       => 'nullable|string',
            'check_out_time'      => 'nullable|string',
            'invoice_no'          => 'nullable|string',
            'print_bill'          => 'nullable|boolean',
            'room_charges'        => 'nullable|numeric',
            'no_of_nights'        => 'nullable|integer',
            'no_of_guests'        => 'nullable|integer',
            'room_type'           => 'nullable|string',
            'booking_type'        => 'nullable|string',
            'ep_cp_plan'          => 'nullable|string',
            'remarks'             => 'nullable|string',
            'reference'           => 'nullable|string',
            'total_gross'         => 'nullable|numeric',
            'total_tax'           => 'nullable|numeric',
            'is_credit'           => 'nullable|boolean',
            'credit'              => 'nullable|numeric',
            'pay_mode'            => 'nullable|string',
            'credit_company'      => 'nullable|string',
            'visiting_purpose'    => 'nullable|string',
            'id_proof_type'       => 'nullable|string',
            'id_proof_no'         => 'nullable|string',
            'cust_gst_company'    => 'nullable|string',
            'customer_gst_no'     => 'nullable|string',
            'state'               => 'nullable|string',
            'city_name'           => 'nullable|string',
            'address'             => 'nullable|string',
            'citizenship'         => 'nullable|string',
            'country_name'        => 'nullable|string',
            'low_price'           => 'nullable|boolean',
            'low_price_approved'  => 'nullable|boolean',
            'low_invest_admin'    => 'nullable|boolean',
            'low_admin_true'      => 'nullable|boolean',
            'original_gross'      => 'nullable|numeric',
            'hike_price'          => 'nullable|numeric',
            'hike'                => 'nullable|numeric',
            'low_price_changed_by' => 'nullable|string',
            'tariff_by'           => 'nullable|string',
            'charges'             => 'nullable|numeric',
            'total_charges'       => 'nullable|numeric',
        ])->validate();

        $nights = (int)($request->input('no_of_nights') ?? $request->input('nights') ?? $checkIn->no_of_nights ?? 1);
        $nights = max(1, $nights);

        // 1. Original Gross Calculation
        $origGross = 0;
        if ($request->has('original_gross') && (float)$request->input('original_gross') > 0) {
            $origGross = (float)$request->input('original_gross');
        } elseif (!empty($checkIn->original_gross) && (float)$checkIn->original_gross > 0) {
            $origGross = (float)$checkIn->original_gross;
        } else {
            $origGross = (float)($checkIn->total_gross > 0 ? $checkIn->total_gross : 0);
        }

        // 2. Room Charges & Gross Amount Calculation
        $reqCharges = $request->input('room_charges') ?? $request->input('charges') ?? $request->input('total_charges') ?? $request->input('hike_tariff') ?? $request->input('hike_room_charge');
        $hasExplicitCharges = ($reqCharges !== null && $reqCharges !== '');

        // Invoice Modification sends the tax-inclusive gross as gross_amount; room_charges there is the
        // tariff (tax-exclusive for OTA bookings), so it must never be used as the gross when a gross is sent
        $reqGross = (float)($request->input('gross_amount') ?? 0);
        // A gross that fits neither "tariff + tax" nor "tax-inclusive tariff" is a stale page value (the Room
        // Charge was changed but the gross on the page was not): keep the gross the check-in endpoint just
        // derived from that tariff in this same save, when that one is consistent with it.
        if ($reqGross > 0 && $hasExplicitCharges) {
            $taxRateChk = (float) (\App\Models\Tax::first()->tax_value ?? 5);
            $tariffTotalChk = (float) $reqCharges * $nights;
            // tax-inclusive charge (gross = charge x nights) or charge + tax (Check Out page rounds that gross to the rupee)
            $fits = fn ($g) => abs($g - $tariffTotalChk) < 0.05 || abs($g - $tariffTotalChk * (1 + $taxRateChk / 100)) <= 0.5
                || abs($g - $tariffTotalChk - (float) $request->input('gst_amount', 0)) < 0.05;
            $storedGross = (float) $checkIn->total_gross;
            if (!$fits($reqGross)) {
                if ($storedGross > 0 && $fits($storedGross)) {
                    $reqGross = $storedGross;
                    $request->merge(['gst_amount' => round((float) $checkIn->total_tax, 2)]);
                } else {
                    // Derive it from the tariff like the page does: "Include Tax" = tariff is tax-inclusive
                    // Same rules as the Check Out page (CheckInController::calculate)
                    $incTax = filter_var($request->input('include_tax'), FILTER_VALIDATE_BOOLEAN);
                    $reqGross = $incTax ? round($tariffTotalChk, 2) : round($tariffTotalChk * (1 + $taxRateChk / 100));
                    $derivedTax = $incTax ? round($reqGross * $taxRateChk / (100 + $taxRateChk), 2) : round($reqGross - $tariffTotalChk, 2);
                    $request->merge(['gst_amount' => $derivedTax, 'total_charges' => round($reqGross - $derivedTax, 2)]);
                }
            }
        }
        if ($reqGross > 0) {
            $totalGross = round($reqGross, 2);
            $roomCharges = $hasExplicitCharges ? (float)$reqCharges : round($totalGross / $nights, 2);
        } elseif ($hasExplicitCharges) {
            $roomCharges = (float)$reqCharges;
            $totalGross = round($roomCharges * $nights, 2);
        } elseif ($request->has('total_gross') && (float)$request->input('total_gross') > 0 && ((float)$request->input('total_gross') != $origGross || !$checkIn->low_price)) {
            $totalGross = (float)$request->input('total_gross');
            $roomCharges = round($totalGross / $nights, 2);
        } else {
            $totalGross = (float)($checkIn->total_gross ?? 0);
            $roomCharges = (float)($checkIn->room_charges ?? round($totalGross / $nights, 2));
        }

        if ($origGross <= 0) {
            $origGross = $totalGross;
        }

        // 3. Hike Price Calculation
        $calculatedHike = max(0, round($origGross - $totalGross, 2));
        $hikePrice = $calculatedHike;
        if ($request->has('hike_price') && (float)$request->input('hike_price') > 0) {
            $hikePrice = (float)$request->input('hike_price');
        } elseif ($request->has('hike') && (float)$request->input('hike') > 0) {
            $hikePrice = (float)$request->input('hike');
        }

        // 4. Low Price & Low Price Approved
        $isLowPrice = filter_var($request->input('low_price'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('low_price_approved'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('low_invest_admin'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('low_admin_true'), FILTER_VALIDATE_BOOLEAN)
            || ($hikePrice > 0)
            || ($totalGross < $origGross);

        // 5. Admin User & Tariff By
        $currentUser = $request->user()?->name 
            ?? $request->header('X-User-Name') 
            ?? $request->input('low_price_changed_by')
            ?? $request->input('admin_user_by') 
            ?? $request->input('admin_user') 
            ?? $request->input('tariff_by')
            ?? $checkIn->tariff_by
            ?? 'Admin';

        // 6. Tax Calculation
        $taxRecord = \App\Models\Tax::first();
        $taxPer = $taxRecord ? (float) $taxRecord->tax_value : 5;
        $totalTax = $request->input('total_tax') !== null ? (float)$request->input('total_tax') : round(($totalGross * $taxPer) / 100, 2);
        // Invoice page recomputes its own tax (gst_amount) with the gross; trust it when it is consistent
        // with the tariff and gross (tariff + tax = gross, or tax-inclusive tariff = gross)
        $trustedPageTax = false;
        if ($reqGross > 0 && $request->input('gst_amount') !== null && $request->input('gst_amount') !== '') {
            $pageTax = (float)$request->input('gst_amount');
            $tariffTotal = $roomCharges * $nights;
            if (abs($tariffTotal + $pageTax - $totalGross) < 0.05 || abs($tariffTotal - $totalGross) < 0.05) {
                $totalTax = $pageTax;
                $trustedPageTax = true;
            }
        }
        // Gross changed but the form re-sent the old tax (stale, belongs to the old gross):
        // re-derive the tax-inclusive tax for the new gross. The check-in endpoint may already have
        // saved the new gross, so compare the tax against the gross instead of old vs new gross.
        $storedTax = (float)$checkIn->total_tax;
        $inclusiveTax = round($totalGross - ($totalGross / (1 + $taxPer / 100)), 2);
        $exclusiveTax = round(($totalGross * $taxPer) / 100, 2);
        if (!$trustedPageTax && $storedTax > 0 && abs($totalTax - $storedTax) < 0.01
            && abs($storedTax - $inclusiveTax) > 0.05 && abs($storedTax - $exclusiveTax) > 0.05) {
            $totalTax = $inclusiveTax;
        }

        $validated['original_gross'] = round($origGross, 2);
        $validated['total_gross'] = round($totalGross, 2);
        // total_charges = the tax-exclusive base (gross - tax), as the page / Check Out page computes it; when the
        // page's value does not add up with tax to the gross, fall back to tariff x nights
        $reqTotalCharges = (float) $request->input('total_charges', 0);
        if ($reqGross > 0 && $reqTotalCharges > 0 && abs($reqTotalCharges + $totalTax - $totalGross) < 0.05) {
            $validated['total_charges'] = round($reqTotalCharges, 2);
        } else {
            // both rules give base = gross - tax (inclusive: 1200 - 57.14; exclusive: 1260 - 60)
            $validated['total_charges'] = $reqGross > 0 ? round($totalGross - $totalTax, 2) : round($totalGross, 2);
        }
        $validated['room_charges'] = round($roomCharges, 2);
        $validated['hike_price'] = round($hikePrice, 2);
        $validated['low_price'] = $isLowPrice;
        $validated['low_price_approved'] = $isLowPrice;
        $validated['tariff_by'] = $currentUser;
        $validated['low_price_changed_by'] = $currentUser;
        $validated['total_tax'] = round($totalTax, 2);

        $advAmt = (float)($request->input('advance_paid') ?? $request->input('advance_amt') ?? $validated['advance_amt'] ?? $checkIn->advance_amt ?? 0);
        $validated['advance_amt'] = round($advAmt, 2);
        $balance = round($totalGross - $advAmt, 2);
        $validated['balance_amt'] = $balance;

        // Credit stay: the whole unpaid part is credit (the form re-sends the stale old credit value)
        $isCreditStay = filter_var($validated['is_credit'] ?? $checkIn->is_credit, FILTER_VALIDATE_BOOLEAN)
            || strtoupper((string)($validated['pay_mode'] ?? $checkIn->pay_mode)) === 'CREDIT';
        if ($isCreditStay) {
            $validated['credit'] = round(max(0, $balance), 2);
            // an over-paid credit stay keeps its negative balance so the refund is not lost
            $validated['balance_amt'] = min(0, $balance);
        }
        // An amount due after the tariff change goes to credit: set the flag with it (the page re-sends the old
        // is_credit = 0 when a fully paid stay turns into credit, which hid the credit in Total Summary)
        if ($isCreditStay && $balance > 0.005) {
            $validated['is_credit'] = true;
        }

        // Pay mode follows gross - advance: due = CREDIT, over-paid = REFUND, settled = CLEAR
        // (the page re-sends the pay mode it loaded, which is stale once the gross or advance changed)
        $validated['pay_mode'] = $balance > 0.005 ? 'CREDIT' : ($balance < -0.005 ? 'REFUND' : 'CLEAR');

        $checkIn->update($validated);
        $checkIn->touch();
        $checkIn->refresh();

        // ONLY SYNC ALL RELATED TABLES IF STATUS IS CHECKED-OUT
        $isCheckedOutStatus = in_array(strtoupper(trim((string)$checkIn->status)), ['CHECKED-OUT', 'CHECKED OUT']);
        if ($isCheckedOutStatus) {
            // 1. Sync Reservation
            if ($checkIn->reservation_id) {
                $res = \App\Models\Reservation::find($checkIn->reservation_id);
                if ($res) {
                    $resData = [];
                    if (!empty($checkIn->check_in_guest_name)) {
                        $resData['guest_name'] = $checkIn->check_in_guest_name;
                    }
                    if (!empty($checkIn->guest_phone_no)) {
                        $resData['phone_no'] = $checkIn->guest_phone_no;
                    }
                    if (!empty($checkIn->company_name)) {
                        $resData['company_name'] = $checkIn->company_name;
                    }
                    if (!empty($checkIn->booking_id)) {
                        $resData['booking_id'] = $checkIn->booking_id;
                    }
                    if (!empty($checkIn->room_number)) {
                        $resData['room_number'] = $checkIn->room_number;
                    }
                    if (!empty($checkIn->no_of_nights)) {
                        $resData['no_of_nights'] = $checkIn->no_of_nights;
                    }
                    if (isset($checkIn->total_gross)) {
                        $resData['total_gross_amt'] = $checkIn->total_gross;
                    }
                    if (!empty($checkIn->room_type)) {
                        $resData['room_type'] = $checkIn->room_type;
                    }
                    if (!empty($checkIn->booking_type)) {
                        $resData['booking_type'] = $checkIn->booking_type;
                    }
                    if (!empty($checkIn->ep_cp_plan)) {
                        $resData['food_plan'] = $checkIn->ep_cp_plan;
                    }
                    if (!empty($checkIn->check_in_date)) {
                        $resData['check_in_date'] = $checkIn->check_in_date;
                    }
                    if (!empty($checkIn->check_out_date)) {
                        $resData['check_out_date'] = $checkIn->check_out_date;
                    }
                    if (isset($checkIn->low_price)) {
                        $resData['low_price'] = $checkIn->low_price;
                    }
                    if (isset($checkIn->low_price_approved)) {
                        $resData['low_price_approved'] = $checkIn->low_price_approved;
                    }
                    if (!empty($checkIn->tariff_by)) {
                        $resData['tariff_by'] = $checkIn->tariff_by;
                    }
                    if (!empty($resData)) {
                        $res->update($resData);
                    }
                }
            }

            // 2. Sync DayAmountTransaction records
            $dayTxs = \App\Models\DayAmountTransaction::query()->where(function($q) use ($checkIn) {
                if ($checkIn->reservation_id) {
                    $q->where('reservation_id', $checkIn->reservation_id);
                }
                if ($checkIn->booking_id && $checkIn->room_number) {
                    $q->orWhere(function($sub) use ($checkIn) {
                        $sub->where('room_number', (string)$checkIn->room_number)
                            ->where('booking_id', $checkIn->booking_id);
                    });
                }
            })->get();

            foreach ($dayTxs as $tx) {
                $txUpdate = [];
                if (!empty($checkIn->check_in_guest_name)) {
                    $txUpdate['guest_name'] = $checkIn->check_in_guest_name;
                    $txUpdate['check_in_guest_name'] = $checkIn->check_in_guest_name;
                }
                if (!empty($checkIn->guest_phone_no)) {
                    $txUpdate['phone_number'] = $checkIn->guest_phone_no;
                    $txUpdate['guest_phone_no'] = $checkIn->guest_phone_no;
                }
                if (!empty($checkIn->company_name)) {
                    $txUpdate['company_name'] = $checkIn->company_name;
                }
                if (!empty($checkIn->booking_id)) {
                    $txUpdate['booking_id'] = $checkIn->booking_id;
                }
                if (!empty($checkIn->room_number)) {
                    $txUpdate['room_number'] = $checkIn->room_number;
                }
                if (isset($checkIn->total_gross)) {
                    $txUpdate['total_gross'] = $checkIn->total_gross;
                }

                $pType = strtoupper($tx->payment_type ?? '');
                if (in_array($pType, ['CHECK OUT', 'CHECKOUT PAY', 'CHECKOUT', 'CHECK IN (CREDIT)', 'CHECKIN (CREDIT)'])) {
                    // Only credit rows carry the bill amount; a cash/UPI checkout row keeps the amount actually paid
                    if ($checkIn->is_credit && (float)$tx->credit > 0) {
                        $txUpdate['old_amount'] = $checkIn->credit;
                        $txUpdate['credit'] = $checkIn->credit;
                        $txUpdate['old_pay_mode'] = 'CREDIT';
                    }
                }

                if (!empty($txUpdate)) {
                    $tx->update($txUpdate);
                }
            }

            // 3. Sync CreditAccount records
            $creditAccounts = \App\Models\CreditAccount::query()->where(function($q) use ($checkIn) {
                if ($checkIn->reservation_id) {
                    $q->where('reservation_id', $checkIn->reservation_id);
                }
                if ($checkIn->id) {
                    $q->orWhere('check_in_id', $checkIn->id);
                }
                if ($checkIn->booking_id) {
                    $q->orWhere('booking_id', $checkIn->booking_id);
                }
            })->get();

            foreach ($creditAccounts as $ca) {
                $caUpdate = [];
                if (!empty($checkIn->check_in_guest_name)) {
                    $caUpdate['guest_name'] = $checkIn->check_in_guest_name;
                }
                if (!empty($checkIn->company_name)) {
                    $caUpdate['company_name'] = $checkIn->company_name;
                }
                if (!empty($checkIn->booking_id)) {
                    $caUpdate['booking_id'] = $checkIn->booking_id;
                }
                if (!empty($checkIn->room_number)) {
                    $caUpdate['room_number'] = $checkIn->room_number;
                }
                if (isset($checkIn->total_gross)) {
                    $caUpdate['bill_amt'] = $checkIn->total_gross;
                    $caUpdate['total']    = $checkIn->total_gross;
                }
                $caUpdate['balance'] = $checkIn->is_credit ? ($checkIn->credit > 0 ? $checkIn->credit : $checkIn->total_gross) : 0;
                
                $ca->update($caUpdate);
            }

            // 4. Sync RoomWiseLedger records
            $ledgers = \App\Models\RoomWiseLedger::query()->where(function($q) use ($checkIn) {
                if ($checkIn->id) {
                    $q->where('check_in_id', $checkIn->id);
                }
                if ($checkIn->reservation_id) {
                    $q->orWhere('reservation_id', $checkIn->reservation_id);
                }
            })->get();

            foreach ($ledgers as $ledger) {
                $legUpdate = [];
                if (!empty($checkIn->check_in_guest_name)) {
                    $legUpdate['guest_name'] = $checkIn->check_in_guest_name;
                }
                if (!empty($checkIn->company_name)) {
                    $legUpdate['company_name'] = $checkIn->company_name;
                }
                if (!empty($checkIn->booking_id)) {
                    $legUpdate['booking_id'] = $checkIn->booking_id;
                }
                if (!empty($checkIn->room_number)) {
                    $legUpdate['room_number'] = $checkIn->room_number;
                }
                if (isset($checkIn->total_gross)) {
                    $legUpdate['bill_amt'] = $checkIn->total_gross;
                    $legUpdate['total']    = $checkIn->total_gross;
                }
                $legUpdate['is_credit'] = (bool)$checkIn->is_credit;
                $legUpdate['btc']       = $checkIn->is_credit ? ($checkIn->credit > 0 ? $checkIn->credit : $checkIn->total_gross) : 0;
                $legUpdate['balance']   = $checkIn->is_credit ? 0 : $checkIn->balance_amt;

                $ledger->update($legUpdate);
            }

            // 5. Push the recomputed credit to the checkout credit row, credit account and ledger
            $checkIn->syncCreditTotals();
        }

        return response()->json([
            'message' => 'Guest summary updated successfully',
            'data'    => $checkIn
        ]);
    }

    /**
     * Delete a guest summary record (either check-in or NO SHOW reservation)
     */
    public function destroy($id)
    {
        if (str_starts_with($id, 'RES-')) {
            $resId = (int) str_replace('RES-', '', $id);
            $reservation = \App\Models\Reservation::find($resId);
            if (!$reservation) {
                return response()->json(['error' => 'Reservation record not found', 'message' => 'Reservation record not found'], 404);
            }
            if (!in_array(strtoupper(trim((string) $reservation->status)), ['NO SHOW', 'NOSHOW'])) {
                return response()->json(['message' => 'Only a No Show booking can be deleted here.'], 422);
            }
            // Rooms of this booking that were checked in keep it as their parent: do not orphan them
            if (CheckIn::where('reservation_id', $reservation->id)->exists()) {
                return response()->json(['message' => 'This booking has checked-in rooms; the No Show cannot be deleted.'], 422);
            }

            \Illuminate\Support\Facades\DB::transaction(function () use ($reservation) {
                // Free its grid slots and remove everything recorded against it
                \App\Models\RoomMaster::where('reservation_id', $reservation->id)->update([
                    'status' => 'AVAILABLE',
                    'guest_name' => '',
                    'reservation_id' => null
                ]);
                // refund vouchers one by one, so their Expenses entries go with them
                \App\Models\RefundReport::where('reservation_id', $reservation->id)->get()->each->delete();
                foreach (['advances', 'day_amount_transactions', 'room_wise_ledgers', 'refund_reports', 'credit_accounts', 'pending_amounts'] as $t) {
                    if (\Illuminate\Support\Facades\Schema::hasTable($t) && \Illuminate\Support\Facades\Schema::hasColumn($t, 'reservation_id')) {
                        \Illuminate\Support\Facades\DB::table($t)->where('reservation_id', $reservation->id)->delete();
                    }
                }
                $reservation->delete();
            });

            return response()->json([
                'message' => 'No Show booking deleted successfully'
            ]);
        } else {
            $checkIn = CheckIn::find($id);
            if (!$checkIn) {
                return response()->json(['error' => 'Check-in record not found'], 404);
            }

            $reservationId = $checkIn->reservation_id;
            if ($reservationId) {
                $reservation = \App\Models\Reservation::find($reservationId);
                if ($reservation) {
                    $reservation->update(['status' => 'Confirmed']);
                    \App\Models\RoomMaster::where('reservation_id', $reservationId)
                        ->where('room_id', $checkIn->room_id)
                        ->update([
                            'status' => 'RESERVED ROOM',
                            'guest_name' => $reservation->guest_name
                        ]);
                }
            } else {
                $startDate = $checkIn->check_in_date;
                $endDate = $checkIn->check_out_date;

                \App\Models\RoomMaster::where('room_id', $checkIn->room_id)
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

            $checkIn->delete();

            return response()->json([
                'message' => 'Check-in record deleted successfully'
            ]);
        }
    }

    /**
     * Amount Month Wise Payment Report
     */
    public function amountMonthWisePaymentReport(Request $request)
    {
        $year = $request->input('year', date('Y'));
        
        $months = [
            1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 
            5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
            9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'
        ];

        $excludedTypes = [
            'STAY EXTENSION', 'CONTINUE CHECK IN', 'CONTINUE', 
            'CHECKIN UPDATE', 'CHECK IN UPDATE', 'CHECK-IN UPDATE', 'CHECK IN CONTINUE',
            'CHECK IN REMOVE', 'CHECKIN REMOVE', 'CHECK-IN REMOVE',
            'RESERVATION SWITCH', 'PRINT BILL YES', 'PRINT BILL NO',
            'ROLLBACK CHECKOUT', 'ROLLBACK EXTEND', 'ROLLBACK-EXTEND', 'ROLLBACK',
            'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)',
            'CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)'
        ];

        $reportData = [];

        foreach ($months as $monthNum => $monthName) {
            $txs = \App\Models\DayAmountTransaction::whereYear('date', $year)
                ->whereMonth('date', $monthNum)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), $excludedTypes)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(adv_type)'), $excludedTypes)
                ->get();
            
            $cash = $txs->sum(fn($t) => (float) $t->cash);
            $upi = $txs->sum(fn($t) => (float) $t->upi);
            // Credit is realised only at checkout (same as User Shift / Date Wise). Check-in and audit rows
            // such as "Tariff(change)" also carry the credit amount and must not be counted.
            $credit = $txs->sum(function ($t) {
                $type = strtoupper((string) ($t->payment_type ?? '') . ' ' . (string) ($t->adv_type ?? ''));
                $isCheckout = str_contains($type, 'CHECKOUT') || str_contains($type, 'CHECK OUT') || str_contains($type, 'CHECK-OUT');
                return $isCheckout ? (float) $t->credit : 0;
            });
            $card = $txs->sum(fn($t) => (float) $t->card);
            $bank = $txs->sum(function($t) {
                $pm = strtoupper(trim((string)($t->old_pay_mode ?: $t->adv_type ?: $t->payment_type ?: '')));
                if (in_array($pm, ['BANK', 'ONLINE']) || str_contains($pm, 'BANK') || str_contains(strtoupper((string)$t->receipt_no), 'BANK')) {
                    return (float)($t->old_amount > 0 ? $t->old_amount : 0);
                }
                return 0;
            });
            $cheque = $txs->sum(fn($t) => (float) $t->cheque);

            // Beverages (stock sales): cash in Cash, UPI in UPI, card in Card
            $bevSales = \App\Models\StockSale::whereYear('sale_date', $year)->whereMonth('sale_date', $monthNum)->where('amount', '>', 0)->get();
            $cash += (float) $bevSales->filter(fn ($s) => strtoupper((string) $s->pay_mode) === 'CASH')->sum('amount');
            $upi += (float) $bevSales->filter(fn ($s) => strtoupper((string) $s->pay_mode) === 'UPI')->sum('amount');
            $card += (float) $bevSales->filter(fn ($s) => strtoupper((string) $s->pay_mode) === 'CARD')->sum('amount');

            $refunds = \App\Models\RefundReport::whereYear('date', $year)
                ->whereMonth('date', $monthNum)
                ->sum('refund_amount');

            // Total is sum of all payments minus refunds
            $total = $cash + $upi + $credit + $card + $bank + $cheque - $refunds;

            // Optional: Skip future months if it's the current year
            if ($year == date('Y') && $monthNum > date('n')) {
                continue;
            }

            // UPI per account, same split as the Amount Date Wise report; OTHER = UPI of no listed account
            $dateWise = $this->amountDateWiseUpiPaymentReport(new Request(['year' => $year, 'month' => $monthNum]))->getData(true);
            $upiAccounts = [];
            foreach ($dateWise['account_names'] as $account) {
                $upiAccounts[$account] = round(array_sum(array_map('floatval', array_column($dateWise['data'], $account))), 2);
            }
            $otherUpi = round($upi - array_sum($upiAccounts), 2);
            if (abs($otherUpi) >= 0.01) {
                $upiAccounts['OTHER'] = $otherUpi;
            }

            $reportData[] = [
                'date' => "{$monthName} {$year}",
                'cash' => $cash ?: 0,
                'upi' => $upi ?: 0,
                'upi_accounts' => $upiAccounts,
                'credit' => $credit ?: 0,
                'card' => $card ?: 0,
                'bank' => $bank ?: 0,
                'cheque' => $cheque ?: 0,
                'refund' => $refunds ?: 0,
                'total' => $total ?: 0,
            ];
        }

        return response()->json($reportData);
    }

    /**
     * Amount Date Wise UPI Payment Report
     */
    public function amountDateWiseUpiPaymentReport(Request $request)
    {
        $year = $request->input('year', date('Y'));
        $month = $request->input('month', date('m'));
        
        // Fetch dynamic account names (for UPI split)
        $accounts = \App\Models\AccountName::all();
        $accountNames = array_filter(array_unique(array_map('trim', $accounts->pluck('account_name')->toArray())), fn($v) => $v !== '');
        
        if (empty($accountNames)) {
            // Default fallbacks if no dynamic accounts are configured
            $accountNames = ['OCEAN VIEW', 'RAMESH'];
        }

        // Handle case where month might be passed as string '05' or integer 5
        $month = (int) $month;
        $daysInMonth = Carbon::createFromDate($year, $month, 1)->daysInMonth;
        
        $reportData = [];

        // Optimize query by fetching all transactions for the month at once
        $txs = \App\Models\DayAmountTransaction::whereYear('date', $year)
            ->whereMonth('date', $month)
            ->get();

        $additionalServices = \App\Models\GuestAdditionalService::whereYear('transaction_date', $year)
            ->whereMonth('transaction_date', $month)
            ->get();

        $companies = \App\Models\Company::all();

        // Beverages (stock sales) of the month; UPI goes to the account chosen in Masters -> Beverages at the time of the sale
        $bevSales = \App\Models\StockSale::whereYear('sale_date', $year)->whereMonth('sale_date', $month)->where('amount', '>', 0)->get();
        $bevUpiAccount = \App\Models\BeverageUpiAccount::current() ?: ($accountNames ? reset($accountNames) : null);

        // Credit per day, with the same filters as the Day Amount Transactions page
        // (CHECK IN (CREDIT), audit, settlement, mistake and cleared-credit rows left out)
        $raw = fn ($col) => \Illuminate\Support\Facades\DB::raw("UPPER(COALESCE($col, ''))");
        $skipTypes = [
            'STAY EXTENSION', 'CONTINUE CHECK IN', 'CONTINUE',
            'CHECKIN UPDATE', 'CHECK IN UPDATE', 'CHECK-IN UPDATE',
            'CHECK IN REMOVE', 'CHECKIN REMOVE', 'CHECK-IN REMOVE',
            'RESERVATION SWITCH', 'PRINT BILL YES', 'PRINT BILL NO',
            'ROLLBACK CHECKOUT', 'ROLLBACK EXTEND', 'ROLLBACK-EXTEND', 'ROLLBACK',
            'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)',
            'TARIFF(CHANGE)', 'TARIFF (CHANGE)', 'TARIFF CHANGE',
            'CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)',
            'CHECKIN(MISTAKE BOOKING)', 'CHECK IN (MISTAKE BOOKING)',
            'CHECKIN (MISTAKE BOOKING)', 'MISTAKE BOOKING',
            'RESERVATION (EDIT)', 'RESERVATION EDIT', 'RESERVATION(EDIT)',
            'RESERVATION UPDATE', 'RESERVATION (UPDATE)',
        ];
        $creditQ = \App\Models\DayAmountTransaction::query()
            ->whereYear('date', $year)->whereMonth('date', $month)
            ->whereNotIn($raw('payment_type'), $skipTypes)
            ->whereNotIn($raw('adv_type'), $skipTypes);
        foreach (['%SETTLEMENT%', '%MISTAKE%', '%REMOVE%'] as $like) {
            $creditQ->where($raw('payment_type'), 'NOT LIKE', $like)->where($raw('adv_type'), 'NOT LIKE', $like);
        }
        foreach (['%(EDIT)%', '% EDIT%', '%TIME UPDATE%', '%PRICE APPROVAL%', '%CHECKOUTTIME%', 'GUEST (%'] as $like) {
            $creditQ->where($raw('payment_type'), 'NOT LIKE', $like);
        }
        $creditByDay = $creditQ
            ->where(function ($q) use ($raw) {
                $q->whereNotNull('guest_additional_service_id')->orWhere($raw('payment_type'), 'NOT LIKE', 'BREAKFAST%');
            })
            ->withoutClearedCredit()
            ->where($raw('payment_type'), 'NOT LIKE', '%RESERVATION%EDIT%')
            ->where($raw('adv_type'), 'NOT LIKE', '%RESERVATION%EDIT%')
            ->get(['date', 'credit'])
            ->groupBy(fn ($t) => ($t->date instanceof \Carbon\Carbon) ? $t->date->toDateString() : substr((string) $t->date, 0, 10))
            ->map(fn ($g) => $g->sum(fn ($t) => (float) $t->credit));

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $dateString = Carbon::createFromDate($year, $month, $day)->format('Y-m-d');
            $displayDate = Carbon::createFromDate($year, $month, $day)->format('d-m-Y');

            $dailyTxs = $txs->filter(function($t) use ($dateString) {
                $tDate = ($t->date instanceof \Carbon\Carbon) ? $t->date->toDateString() : (string)$t->date;
                return $tDate === $dateString;
            });
            
            $rowData = [
                'date' => $displayDate,
            ];

            $totalUpiForDay = 0;
            $usedUpiIds = [];

            $getEffectiveAccount = function($t) use ($accounts, $additionalServices, $companies) {
                // 1. Direct Bank Column (manual override takes precedence)
                if (trim((string)$t->bank) !== '' && trim((string)$t->bank) !== '0') {
                    $hasOtherPayment = ((float)$t->cash > 0 || (float)$t->upi > 0 || (float)$t->card > 0 || (float)$t->credit > 0 || (float)$t->cheque > 0);
                    if ($hasOtherPayment || !is_numeric(trim((string)$t->bank))) {
                        if (is_numeric(trim((string)$t->bank))) {
                            $acc = $accounts->firstWhere('id', (int)trim((string)$t->bank));
                            if ($acc) return trim($acc->account_name);
                        } else {
                            return trim((string)$t->bank);
                        }
                    }
                }
                
                // 2. Extra Services
                if (strtoupper(trim($t->adv_type)) === 'EXTRA') {
                    $service = $additionalServices->first(function($s) use ($t) {
                        return ($s->room_number == $t->room_number) && 
                               (strtoupper(trim($s->service_name)) === strtoupper(trim($t->payment_type))) &&
                               (date('Y-m-d', strtotime($s->transaction_date)) === date('Y-m-d', strtotime($t->date)));
                    });
                    if ($service && trim((string) $service->account_name) !== '') {
                        return trim($service->account_name);
                    }
                }
                
                // 3. Company Master Override
                if (trim((string)$t->company_name) !== '') {
                    $tCompany = strtoupper(trim((string)$t->company_name));
                    // Replace hyphen with space to match OTA-WALKIN vs OTA WALKIN discrepancies
                    $tCompanyNormalized = str_replace('-', ' ', $tCompany);
                    
                    $company = $companies->first(function($c) use ($tCompanyNormalized) {
                        $cCompany = strtoupper(trim((string)$c->company_name));
                        $cCompanyNormalized = str_replace('-', ' ', $cCompany);
                        return $cCompanyNormalized === $tCompanyNormalized;
                    });
                    
                    // the company's account when this transaction was made, not the one it has now
                    $companyAccount = $company ? $company->accountNameAt($t->getRawOriginal('created_at')) : '';
                    if ($companyAccount !== '') {
                        return $companyAccount;
                    }
                }
                
                return null;
            };

            foreach ($accountNames as $rawAccount) {
                $account = trim($rawAccount);
                $accountUpi = 0;
                
                foreach ($dailyTxs as $t) {
                    if (in_array($t->id, $usedUpiIds)) continue;
                    
                    $effAccount = $getEffectiveAccount($t);
                    if ($effAccount && strcasecmp($effAccount, $account) === 0) {
                        $accountUpi += (float)$t->upi;
                        $usedUpiIds[] = $t->id;
                    }
                }
                
                $rowData[$rawAccount] = $accountUpi ?: '';
                $totalUpiForDay += $accountUpi;
            }

            // Beverages of the day
            $dayBev = $bevSales->filter(fn ($s) => $s->sale_date && $s->sale_date->format('Y-m-d') === $dateString);
            foreach ($dayBev->filter(fn ($s) => strtoupper((string) $s->pay_mode) === 'UPI') as $s) {
                $bevUpi = (float) $s->amount;
                $acc = trim((string) ($s->account_name ?: $bevUpiAccount));
                if ($bevUpi <= 0 || $acc === '') {
                    continue;
                }
                // use the report's own column key for that account (same name, any case)
                $key = collect($accountNames)->first(fn ($a) => strcasecmp(trim($a), $acc) === 0) ?? $acc;
                $rowData[$key] = ((float) (($rowData[$key] ?? '') ?: 0) + $bevUpi) ?: '';
                $totalUpiForDay += $bevUpi;
            }

            // Catch any remaining UPI amounts
            $otherUpi = 0;
            foreach ($dailyTxs as $t) {
                if (!in_array($t->id, $usedUpiIds)) {
                    $otherUpi += (float)$t->upi;
                }
            }
            
            $totalUpiForDay += (float)$otherUpi;

            $card = $dailyTxs->sum(fn($t) => (float) $t->card)
                + (float) $dayBev->filter(fn ($s) => strtoupper((string) $s->pay_mode) === 'CARD')->sum('amount');
            $rowData['card'] = $card ?: '';

            $cash = $dailyTxs->sum(fn($t) => (float) $t->cash)
                + (float) $dayBev->filter(fn ($s) => strtoupper((string) $s->pay_mode) === 'CASH')->sum('amount');
            $rowData['cash'] = $cash ?: '';

            $total = $totalUpiForDay + $card + $cash;
            
            $rowData['total'] = $total ?: '';

            // Credit (same rows as the Credit column of Day Amount Transactions) and Gross = Total + Credit
            $credit = (float) ($creditByDay[$dateString] ?? 0)
                + (float) $dayBev->filter(fn ($s) => strtoupper((string) $s->pay_mode) === 'CREDIT')->sum('amount');
            $rowData['credit'] = round($credit, 2) ?: '';
            $rowData['gross'] = round($total + $credit, 2) ?: '';

            $reportData[] = $rowData;
        }

        return response()->json([
            'year' => $year,
            'month' => $month,
            'account_names' => $accountNames,
            'data' => $reportData
        ]);
    }

    /**
     * Maintenance Data Report
     */
    public function maintenanceReport(Request $request)
    {
        $query = \App\Models\Maintenance::query();

        $isValid = function($val) {
            return $val !== null && $val !== '' && strcasecmp($val, 'all') !== 0 && $val !== 'null' && $val !== 'undefined';
        };

        if ($request->has('room_id') && $isValid($request->room_id)) {
            $query->where('room_id', $request->room_id);
        }

        if ($request->has('room_number') && $isValid($request->room_number)) {
            $query->where('room_number', $request->room_number);
        }

        if ($request->has('department_name') && $isValid($request->department_name)) {
            // ignore spaces / case so "ELECTRICAL & ELECTRONICS" matches "ELECTRICAL& ELECTRONICS" etc.
            $dept = strtoupper(preg_replace('/\s+/', '', $request->department_name));
            $query->whereRaw("UPPER(REPLACE(department_name, ' ', '')) = ?", [$dept]);
        }

        if ($request->has('status') && $isValid($request->status)) {
            $query->where('status', $request->status);
        }

        // month = "YYYY-MM" for one month, or "YYYY" for the complete year
        if ($request->has('month') && $isValid($request->month)) {
            $query->where('date', 'like', $request->month . '%');
        }

        if ($request->has('date') && $isValid($request->date)) {
            if (strtolower($request->date) === 'today') {
                $query->where('date', date('Y-m-d'));
            } else {
                $query->where('date', $request->date);
            }
        }

        if ($request->has('search') && $request->search !== '') {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('room_number', 'like', "%{$search}%")
                  ->orWhere('department_name', 'like', "%{$search}%")
                  ->orWhere('category', 'like', "%{$search}%")
                  ->orWhere('issue_type', 'like', "%{$search}%")
                  ->orWhere('user_name', 'like', "%{$search}%")
                  ->orWhere('shift_to', 'like', "%{$search}%");
            });
        }

        return response()->json($query->orderBy('id', 'desc')->get());
    }

    /**
     * Occupancy Report - Today & Yesterday
     * Returns check-in count, check-out count, continue count for each date
     */
    public function occupancyReport(Request $request)
    {
        $today     = Carbon::today()->toDateString();
        $yesterday = Carbon::yesterday()->toDateString();

        // Single date mode: ?date=2026-05-30
        $singleDate = $request->input('date');

        if ($singleDate) {
            $fromDate = $singleDate;
            $toDate   = $singleDate;
        } else {
            $fromDate = $request->input('from_date', $yesterday);
            $toDate   = $request->input('to_date', $today);
        }

        $bookingType = $request->input('booking_type');
        $roomType    = $request->input('room_type');

        $dates = [];
        $current = Carbon::parse($fromDate);
        $end     = Carbon::parse($toDate);

        while ($current->lte($end)) {
            $dates[] = $current->toDateString();
            $current->addDay();
        }

        $totalRooms = \App\Models\Room::count();

        $result = [];

        $mapData = function($ci) {
            return [
                'room_no' => $ci->room_number,
                'company_name' => $ci->company_name ?: 'WALKIN',
                'guest_name' => $ci->check_in_guest_name,
                'booking_id' => $ci->booking_id,
                'booking_type' => $ci->booking_type,
                'room_type' => $ci->room_type,
                'food_plan' => $ci->ep_cp_plan,
                'reference' => $ci->reference,
                'check_in_date' => $ci->check_in_date ? Carbon::parse($ci->check_in_date)->format('d-m-Y') : null,
                'check_out_date' => $ci->check_out_date ? Carbon::parse($ci->check_out_date)->format('d-m-Y') : null,
                'n_nights' => (int)$ci->no_of_nights,
                'gross_amount' => number_format((float)$ci->total_gross, 2, '.', ''),
                'advance' => number_format((float)$ci->advance_amt, 2, '.', ''),
                'balance' => number_format((float)$ci->balance_amt, 2, '.', ''),
                'is_credit' => (bool)$ci->is_credit,
                'credit' => number_format((float)$ci->credit, 2, '.', ''),
                'guest_images' => $ci->guest_images ?? [],
            ];
        };

        foreach ($dates as $date) {
            // NEW check-ins (check-in date is $date)
            $checkInQuery = CheckIn::whereDate('check_in_date', $date)
                ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'CHECKED-OUT', 'Checked-Out', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out', 'IN PROGRESS']);
            if ($bookingType) {
                $checkInQuery->where('booking_type', $bookingType);
            }
            if ($roomType) {
                $checkInQuery->where('room_type', $roomType);
            }
            
            $checkInCount = $checkInQuery->count();
            $checkInData = $checkInQuery->orderBy('room_number', 'asc')->get()->map($mapData);

            // CHECKOUTS: guests who actually checked out on this day (status is Checked-Out)
            $checkOutQuery = CheckIn::whereDate('check_out_date', $date)
                ->whereIn('status', ['CHECKED-OUT', 'Checked-Out']);
            if ($bookingType) {
                $checkOutQuery->where('booking_type', $bookingType);
            }
            if ($roomType) {
                $checkOutQuery->where('room_type', $roomType);
            }
                
            $allCheckOuts = $checkOutQuery->orderBy('room_number', 'asc')->get();

            $dayUseCheckOuts = $allCheckOuts->filter(function($ci) {
                // If same-day check-in and check-out, classify as day use
                $checkInDate = $ci->check_in_date ? Carbon::parse($ci->check_in_date)->toDateString() : null;
                $checkOutDate = $ci->check_out_date ? Carbon::parse($ci->check_out_date)->toDateString() : null;
                if ($checkInDate && $checkOutDate && $checkInDate === $checkOutDate) {
                    return true;
                }

                $rt = strtoupper(trim($ci->room_type));
                return str_contains($rt, '3 HOUR') || str_contains($rt, 'DAYUSE') || str_contains($rt, 'DAY USE');
            });

            $regularCheckOuts = $allCheckOuts->reject(function($ci) {
                // If same-day check-in and check-out, classify as day use (exclude from standard checkout)
                $checkInDate = $ci->check_in_date ? Carbon::parse($ci->check_in_date)->toDateString() : null;
                $checkOutDate = $ci->check_out_date ? Carbon::parse($ci->check_out_date)->toDateString() : null;
                if ($checkInDate && $checkOutDate && $checkInDate === $checkOutDate) {
                    return true;
                }

                $rt = strtoupper(trim($ci->room_type));
                return str_contains($rt, '3 HOUR') || str_contains($rt, 'DAYUSE') || str_contains($rt, 'DAY USE');
            });

            $checkOutCount = $regularCheckOuts->count();
            $checkOutData  = $regularCheckOuts->map($mapData)->values();

            $dayUseCount   = $dayUseCheckOuts->count();
            $dayUseData    = $dayUseCheckOuts->map($mapData)->values();

            // CONTINUE stays: checked in before today, checking out after today
            $continueQuery = CheckIn::where('check_in_date', '<', $date)
                ->where('check_out_date', '>', $date)
                ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'IN PROGRESS', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out']);
            if ($bookingType) {
                $continueQuery->where('booking_type', $bookingType);
            }
            if ($roomType) {
                $continueQuery->where('room_type', $roomType);
            }
                
            $continueCount = $continueQuery->count();
            $continueData = $continueQuery->orderBy('room_number', 'asc')->get()->map($mapData);

            $totalOccupied = $checkInCount + $continueCount;
            $occupancyPct  = $totalRooms > 0 ? round(($totalOccupied / $totalRooms) * 100, 2) : 0;

            $txs     = \App\Models\DayAmountTransaction::whereDate('date', $date)->get();
            $revenue = $txs->sum(function($t) {
                $pm = strtoupper(trim((string)($t->old_pay_mode ?: $t->adv_type ?: $t->payment_type ?: '')));
                if (in_array($pm, ['BANK', 'ONLINE']) || str_contains($pm, 'BANK') || str_contains(strtoupper((string)$t->receipt_no), 'BANK')) {
                    $bankAmt = (float)($t->old_amount > 0 ? $t->old_amount : 0);
                } else {
                    $bankAmt = 0;
                }
                return (float)$t->cash + (float)$t->upi + (float)$t->card + (float)$t->cheque + $bankAmt;
            });

            $result[] = [
                'date'            => $date,
                'day'             => Carbon::parse($date)->format('l'),
                'check_in_count'  => $checkInCount,
                'check_out_count' => $checkOutCount,
                'continue_count'  => $continueCount,
                'dayuse_count'    => $dayUseCount,
                'total_occupied'  => $totalOccupied,
                'total_rooms'     => $totalRooms,
                'occupancy_pct'   => $occupancyPct,
                'revenue'         => round($revenue, 2),
                'check_in_data'   => $checkInData,
                'check_out_data'  => $checkOutData,
                'continue_data'   => $continueData,
                'dayuse_data'     => $dayUseData,
            ];
        }

        // Single date: return flat object directly (no array wrapper)
        if ($singleDate) {
            return response()->json($result[0] ?? []);
        }

        return response()->json([
            'from_date' => $fromDate,
            'to_date'   => $toDate,
            'data'      => $result,
        ]);
    }

    /**
     * Guest Occupancy Data — grouped list for Occupancy Report.
     * Groups: Continue, Check In, Check Out for a selected date.
     */
    public function guestOccupancyData(Request $request)
    {
        $date = $request->input('date', Carbon::today()->toDateString());
        $bookingType = $request->input('booking_type');
        $roomType    = $request->input('room_type');

        // CONTINUE stays: checked in before this date, checking out after this date
        $continueQuery = CheckIn::where('check_in_date', '<', $date)
            ->where('check_out_date', '>', $date)
            ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'IN PROGRESS', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out']);
        if ($bookingType) {
            $continueQuery->where('booking_type', $bookingType);
        }
        if ($roomType) {
            $continueQuery->where('room_type', $roomType);
        }

        // NEW check-ins: check_in_date == $date
        $checkInQuery = CheckIn::whereDate('check_in_date', $date)
            ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'CHECKED-OUT', 'Checked-Out', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out', 'IN PROGRESS']);
        if ($bookingType) {
            $checkInQuery->where('booking_type', $bookingType);
        }
        if ($roomType) {
            $checkInQuery->where('room_type', $roomType);
        }

        // CHECKOUTS: check_out_date == $date (only actual checkouts)
        $checkOutQuery = CheckIn::whereDate('check_out_date', $date)
            ->whereIn('status', ['CHECKED-OUT', 'Checked-Out']);
        if ($bookingType) {
            $checkOutQuery->where('booking_type', $bookingType);
        }
        if ($roomType) {
            $checkOutQuery->where('room_type', $roomType);
        }

        if ($date === Carbon::today()->toDateString()) {
            // Live view: every room whose guest is still checked in right now, whatever the
            // scheduled checkout date (guests past their checkout time but not yet checked out included)
            $liveQuery = CheckIn::whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-IN', 'IN PROGRESS', 'PARTIALLY CHECKED-OUT']);
            if ($bookingType) {
                $liveQuery->where('booking_type', $bookingType);
            }
            if ($roomType) {
                $liveQuery->where('room_type', $roomType);
            }
            $allCheckIns = $liveQuery->get()->sortBy('room_number')->values();
        } else {
            // Combine all relevant check-ins for the day
            $allCheckIns = $continueQuery->get()
                ->merge($checkInQuery->get())
                ->merge($checkOutQuery->get())
                ->unique('id')
                ->sortBy('room_number')
                ->values();
        }

        $s_no = 1;
        $mappedData = $allCheckIns->map(function($ci) use (&$s_no) {
            return [
                's_no' => $s_no++,
                'id' => $ci->id,
                'room_number' => $ci->room_number,
                'booking_type' => $ci->booking_type,
                'room_type' => $ci->room_type,
                'food_plan' => $ci->ep_cp_plan,
                'reference' => $ci->reference,
                'guest_name' => $ci->check_in_guest_name,
                'phone_no' => $ci->guest_phone_no,
                'district' => $ci->district_name,
                'state' => $ci->state,
                'address' => $ci->address,
                'id_proof_type' => $ci->id_proof_type,
                'id_proof_no' => $ci->id_proof_no,
                'check_in_date' => $ci->check_in_date,
                'check_in_time' => $ci->check_in_time,
                'check_out_date' => $ci->check_out_date,
                'check_out_time' => $ci->check_out_time,
                'no_of_guests' => $ci->no_of_guests,
                'no_of_nights' => $ci->no_of_nights,
                'status' => $ci->status,
                'company_name' => $ci->company_name,
                'booking_id' => $this->resolveBookingId($ci->booking_id ?? null, $ci->id, $ci->reservation_id, $ci->room_number, $ci->check_in_guest_name, $ci->guest_phone_no),
                'booking_guest_name' => $ci->booking_guest_name,
                'booking_phone_no' => $ci->booking_phone_no,
                'reservation_id' => $ci->reservation_id,
                'is_credit' => (bool)$ci->is_credit,
                'credit' => number_format((float)$ci->credit, 2, '.', ''),
            ];
        });

        return response()->json($mappedData);
    }

    /**
     * EP/CP Data Report
     * Returns a list of active guests (Check In, Continue) and checked out guests today,
     * calculating their EP/CP status and total eligible meals.
     */
    public function epCpReport(Request $request)
    {
        $date = $request->input('date', Carbon::today()->toDateString());
        
        $reportData = [];
        
        // Helper function to map CheckIn data
        $mapCheckIn = function($ci, $mappedStatus) {
            $plan = strtoupper(trim($ci->ep_cp_plan ?: ''));
            $isEP = str_contains($plan, 'EP') ? 'EP' : '';
            $isCP = str_contains($plan, 'CP') || str_contains($plan, 'AP') || str_contains($plan, 'MAP') ? 'CP' : '';
            
            $persons = (int) $ci->no_of_guests;
            $childs = (int) $ci->child;
            
            // "check out ayipo autoatic ga count taggali" -> if checked out, total is empty (0)
            if (in_array(strtoupper($mappedStatus), ['CHECK OUT', 'CHECKED-OUT', 'CHECKED OUT'])) {
                $total = '';
            } else {
                if ($isCP) {
                    $total = $persons + $childs;
                } else {
                    $total = 0; // EP or no plan = no calculation
                }
            }
                
            if ($ci->breakfast_shifted_to_today) {
                $tomorrow = 1;
            } else {
                $tomorrow = 0;
            }

            return [
                'check_out_date' => $ci->check_out_date ? Carbon::parse($ci->check_out_date)->format('d-m-Y') : '',
                'company_name' => $ci->company_name ?: '',
                'guest_name' => $ci->check_in_guest_name ?: '',
                'booking_id' => $ci->booking_id ?: '',
                'ep' => $isEP,
                'cp' => $isCP,
                'persons' => $persons ?: '',
                'childs' => $childs ?: '',
                'breakfast_shifted' => (bool)$ci->breakfast_shifted_to_today,
                'tomorrow' => $tomorrow ?? 0,
                'total' => $total,
                'room_no' => $ci->room_number ?: '',
                'room_status' => $mappedStatus,
            ];
        };

        // 1. Check Ins today
        $checkIns = \App\Models\CheckIn::whereDate('check_in_date', $date)
            ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'IN PROGRESS', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out'])
            ->where('breakfast_shifted_to_today', true)
            ->orderBy('room_number', 'asc')
            ->get();
            
        foreach ($checkIns as $ci) {
            $reportData[] = $mapCheckIn($ci, 'Check In');
        }

        // 2. Continue today (checked in before today, checking out after today)
        $continues = \App\Models\CheckIn::where('check_in_date', '<', $date)
            ->where('check_out_date', '>', $date)
            ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'IN PROGRESS', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out'])
            ->orderBy('room_number', 'asc')
            ->get();
            
        foreach ($continues as $ci) {
            $reportData[] = $mapCheckIn($ci, 'Continue');
        }

        // 3. Checking Out Today (Still in room)
        $checkingOutToday = \App\Models\CheckIn::where('check_in_date', '<', $date)
            ->whereDate('check_out_date', $date)
            ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'IN PROGRESS', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out'])
            ->orderBy('room_number', 'asc')
            ->get();
            
        foreach ($checkingOutToday as $ci) {
            $reportData[] = $mapCheckIn($ci, 'Checking Out');
        }

        // 4. Check Outs today (only actual checkouts today)
        $checkOuts = \App\Models\CheckIn::whereDate('check_out_date', $date)
            ->whereIn('status', ['CHECKED-OUT', 'Checked-Out'])
            ->orderBy('room_number', 'asc')
            ->get();
            
        foreach ($checkOuts as $ci) {
            $reportData[] = $mapCheckIn($ci, 'Check Out');
        }

        // Calculate Grand Totals for Footer
        $grandPersons = 0;
        $grandChilds = 0;
        $grandTomour = 0;
        $grandTotal = 0;

        foreach ($reportData as $row) {
            $grandPersons += (int) $row['persons'];
            $grandChilds += (int) $row['childs'];
            $grandTomour += (int) $row['tomorrow'];
            $grandTotal += (int) $row['total'];
        }

        return response()->json([
            'date' => Carbon::parse($date)->format('d-m-Y'),
            'data' => $reportData,
            'footer_totals' => [
                'persons' => $grandPersons,
                'childs' => $grandChilds,
                'tomorrow' => $grandTomour,
                'total' => $grandTotal
            ]
        ]);
    }

    /**
     * Complimentary Breakfast report: CP (breakfast included) only, with no. of nights.
     * In-house CP guests of the date are counted like the Breakfast & Food report (epCpReport); CP reservations
     * arriving within the next 7 days are listed too (status "Reservation"), not counted in the breakfast total.
     * GET /api/reports/complimentary-breakfast?date=YYYY-MM-DD
     */
    public function complimentaryBreakfastReport(Request $request)
    {
        $date = $request->input('date', Carbon::today()->toDateString());
        $isCpPlan = function ($plan) {
            $plan = strtoupper(trim((string) $plan));
            return str_contains($plan, 'CP') || str_contains($plan, 'MAP') || $plan === 'AP';
        };
        $inHouse = ['CHECKED-IN', 'Checked-In', 'Checked-in', 'IN PROGRESS', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out'];
        $rows = [];
        // Checked out before breakfast time (7:30 AM) on the date: breakfast is automatically NO
        foreach (CheckIn::whereDate('check_out_date', $date)->whereIn('status', ['CHECKED-OUT', 'Checked-Out'])->get() as $ci) {
            if ($isCpPlan($ci->ep_cp_plan)) {
                $this->autoMarkBreakfastNo($ci, $date);
            }
        }
        // YES / NO marks of this date: how many of each stay ate / did not eat
        $marks = \App\Models\ComplimentaryBreakfast::whereDate('date', $date)->get()->keyBy('check_in_id');

        $addStay = function ($ci, $status) use (&$rows, $isCpPlan, $marks) {
            if (!$isCpPlan($ci->ep_cp_plan)) {
                return;
            }
            $persons = (int) $ci->no_of_guests;
            $childs = (int) $ci->child;
            // every CP guest of the date counts, also those checking out today (breakfast is in the morning),
            // same as the Breakfast & Food report page's Total
            $counted = true;
            $mark = $marks->get($ci->id);
            $rows[] = [
                'type' => 'stay',
                'check_in_id' => $ci->id,
                'marked' => (bool) $mark,
                'ate' => $mark ? (int) $mark->ate : null,
                'not_ate' => $mark ? (int) $mark->not_ate : null,
                'marked_by' => $mark->user_name ?? null,
                'check_in_date' => $ci->check_in_date ? Carbon::parse($ci->check_in_date)->format('d-m-Y') : '',
                'check_out_date' => $ci->check_out_date ? Carbon::parse($ci->check_out_date)->format('d-m-Y') : '',
                'company_name' => $ci->company_name ?: '',
                'booking_id' => $ci->booking_id ?: '',
                'guest_name' => strtoupper((string) ($ci->check_in_guest_name ?: $ci->booking_guest_name)),
                'plan' => 'CP',
                'nights' => (int) ($ci->no_of_nights ?: 1),
                'persons' => $persons,
                'childs' => $childs,
                'total' => $counted ? $persons + $childs : 0,
                'room_no' => (string) ($ci->room_number ?: ''),
                'room_status' => $status,
            ];
        };

        // same in-house groups as epCpReport
        foreach (CheckIn::whereDate('check_in_date', $date)->whereIn('status', $inHouse)->where('breakfast_shifted_to_today', true)->orderBy('room_number')->get() as $ci) {
            $addStay($ci, 'Check In');
        }
        foreach (CheckIn::where('check_in_date', '<', $date)->where('check_out_date', '>', $date)->whereIn('status', $inHouse)->orderBy('room_number')->get() as $ci) {
            $addStay($ci, 'Continue');
        }
        foreach (CheckIn::where('check_in_date', '<', $date)->whereDate('check_out_date', $date)->whereIn('status', $inHouse)->orderBy('room_number')->get() as $ci) {
            $addStay($ci, 'Checking Out');
        }
        foreach (CheckIn::whereDate('check_out_date', $date)->whereIn('status', ['CHECKED-OUT', 'Checked-Out'])->orderBy('room_number')->get() as $ci) {
            // arrived that day after breakfast time and left the same day: no breakfast of the date
            if (!$this->stayHadBreakfastOn($ci, $date)) {
                continue;
            }
            $addStay($ci, 'Check Out');
        }

        // CP reservations not checked in yet, arriving from the date up to 7 days ahead
        $until = Carbon::parse($date)->addDays(7)->toDateString();
        $reservations = \App\Models\Reservation::whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CONFIRMED', 'RESERVED', 'PENDING'])
            ->whereDate('check_in_date', '>=', $date)
            ->whereDate('check_in_date', '<=', $until)
            ->orderBy('check_in_date')->orderBy('id')
            ->get()
            ->filter(fn ($r) => $isCpPlan($r->food_plan));
        foreach ($reservations as $res) {
            $rows[] = [
                'type' => 'reservation',
                'check_in_date' => $res->check_in_date ? Carbon::parse($res->check_in_date)->format('d-m-Y') : '',
                'check_out_date' => $res->check_out_date ? Carbon::parse($res->check_out_date)->format('d-m-Y') : '',
                'company_name' => $res->company_name ?: '',
                'booking_id' => $res->booking_id ?: '',
                'guest_name' => strtoupper((string) $res->guest_name),
                'plan' => 'CP',
                'nights' => (int) ($res->no_of_nights ?: 1),
                'persons' => (int) $res->no_of_persons,
                'childs' => 0,
                'total' => 0, // not in the house yet
                'rooms' => (int) ($res->no_of_rooms ?: 1),
                'room_no' => (string) ($res->room_number ?: ''),
                'room_status' => 'Reservation',
            ];
        }

        $stays = array_filter($rows, fn ($r) => $r['type'] === 'stay');
        $resRows = array_filter($rows, fn ($r) => $r['type'] === 'reservation');
        return response()->json([
            'date' => Carbon::parse($date)->format('d-m-Y'),
            'data' => array_values($rows),
            'footer_totals' => [
                'persons' => array_sum(array_column($stays, 'persons')),
                'childs' => array_sum(array_column($stays, 'childs')),
                'total' => array_sum(array_column($stays, 'total')),
                'ate' => array_sum(array_map(fn ($r) => (int) ($r['ate'] ?? 0), $stays)),
                'not_ate' => array_sum(array_map(fn ($r) => (int) ($r['not_ate'] ?? 0), $stays)),
                'not_marked' => count(array_filter($stays, fn ($r) => !$r['marked'])),
                'reservation_persons' => array_sum(array_column($resRows, 'persons')),
                'reservations' => count($resRows),
            ],
        ]);
    }

    /**
     * Bulk Room Payments & Check Outs: every room still checked in under a booking id (or reservation),
     * with its money. Read-only; the page uses the normal per-room endpoints for Advance / Credit / Check Out,
     * so each room gets its own rows in every report.
     * GET /api/bulk-rooms?booking_id=...
     */
    public function bulkRoomsByBooking(Request $request)
    {
        $q = trim((string) $request->input('booking_id', ''));
        if ($q === '') {
            return response()->json(['data' => []]);
        }
        $stays = CheckIn::where(function ($w) use ($q) {
                $w->where('booking_id', $q)->orWhere('booking_id', 'LIKE', "%{$q}%");
            })
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED'])
            ->orderBy('room_number')
            ->get();

        $rows = $stays->map(function (CheckIn $ci) {
            $serviceBal = (float) \App\Models\GuestAdditionalService::where('check_in_id', $ci->id)->sum('remaining_balance');
            $isCredit = (bool) $ci->is_credit || strtoupper((string) $ci->pay_mode) === 'CREDIT';
            return [
                'check_in_id' => $ci->id,
                'reservation_id' => $ci->reservation_id,
                'room_no' => (string) $ci->room_number,
                'guest_name' => strtoupper((string) ($ci->check_in_guest_name ?: $ci->booking_guest_name)),
                'company_name' => (string) ($ci->company_name ?? ''),
                'booking_id' => (string) ($ci->booking_id ?? ''),
                'persons' => (int) $ci->no_of_guests + (int) $ci->child,
                'check_in_date' => $ci->check_in_date ? Carbon::parse($ci->check_in_date)->format('d-m-Y') : '',
                'check_out_date' => $ci->check_out_date ? Carbon::parse($ci->check_out_date)->format('d-m-Y') : '',
                'check_out_time' => $ci->check_out_time,
                'nights' => (int) ($ci->no_of_nights ?: 1),
                'room_charges' => (float) $ci->room_charges,
                'total_tax' => (float) $ci->total_tax,
                'gross' => round((float) $ci->total_gross, 2),
                'advance' => round((float) $ci->advance_amt, 2),
                'balance' => round(max(0, (float) $ci->balance_amt), 2),
                'refund_due' => round(max(0, -(float) $ci->balance_amt), 2),
                'credit' => round((float) $ci->credit, 2),
                'is_credit' => $isCredit,
                'credit_company' => (string) ($ci->credit_company ?? ''),
                'cust_gst_company' => (string) ($ci->cust_gst_company ?? ''),
                'customer_gst_no' => (string) ($ci->customer_gst_no ?? ''),
                'service_balance' => round($serviceBal, 2),
                'print_bill' => (bool) $ci->print_bill,
                // the Check-In Update page's fields (company credit form of the bulk page edits them)
                'stay' => [
                    'booking_guest_name' => (string) ($ci->booking_guest_name ?? ''),
                    'booking_phone_no' => (string) ($ci->booking_phone_no ?? ''),
                    'check_in_guest_name' => (string) ($ci->check_in_guest_name ?? ''),
                    'guest_phone_no' => (string) ($ci->guest_phone_no ?? ''),
                    'company_name' => (string) ($ci->company_name ?? ''),
                    'booking_id' => (string) ($ci->booking_id ?? ''),
                    'room_type' => (string) ($ci->room_type ?? ''),       // shown as "Booking Type"
                    'booking_type' => (string) ($ci->booking_type ?? ''), // shown as "Room Type"
                    'ep_cp_plan' => (string) ($ci->ep_cp_plan ?? ''),
                    'breakfast_shifted_to_today' => (bool) $ci->breakfast_shifted_to_today,
                    'citizenship' => (string) ($ci->citizenship ?? ''),
                    'country_name' => (string) ($ci->country_name ?? ''),
                    'check_in_date' => $ci->check_in_date ? Carbon::parse($ci->check_in_date)->format('Y-m-d') : '',
                    'check_in_time' => $ci->check_in_time ? Carbon::parse($ci->check_in_time)->format('H:i:s') : '',
                    'check_out_date' => $ci->check_out_date ? Carbon::parse($ci->check_out_date)->format('Y-m-d') : '',
                    'check_out_time' => $ci->check_out_time ? Carbon::parse($ci->check_out_time)->format('H:i:s') : '',
                    'cust_gst_company' => (string) ($ci->cust_gst_company ?? ''),
                    'customer_gst_no' => (string) ($ci->customer_gst_no ?? ''),
                    'credit_company' => (string) ($ci->credit_company ?? ''),
                    'reference' => (string) ($ci->reference ?? ''),
                    'remarks' => (string) ($ci->remarks ?? ''),
                ],
            ];
        })->values();

        return response()->json([
            'data' => $rows,
            'totals' => [
                'gross' => round($rows->sum('gross'), 2),
                'advance' => round($rows->sum('advance'), 2),
                'balance' => round($rows->sum('balance'), 2),
                'credit' => round($rows->sum('credit'), 2),
            ],
        ]);
    }

    /**
     * Breakfast mark of one stay on a date (the checkout page asks before checking a CP guest out).
     * GET /api/reports/complimentary-breakfast/status?check_in_id=..&date=YYYY-MM-DD
     */
    public function complimentaryBreakfastStatus(Request $request)
    {
        $ci = CheckIn::findOrFail($request->input('check_in_id'));
        $date = Carbon::parse($request->input('date', Carbon::today()->toDateString()))->toDateString();
        $plan = strtoupper(trim((string) $ci->ep_cp_plan));
        $isCp = str_contains($plan, 'CP') || str_contains($plan, 'MAP') || $plan === 'AP';
        $mark = \App\Models\ComplimentaryBreakfast::whereDate('date', $date)->where('check_in_id', $ci->id)->first();
        return response()->json([
            // checking out today before 7:30 AM: no breakfast to ask about (it is marked NO automatically)
            'before_breakfast_time' => $date === Carbon::today()->toDateString() && Carbon::now()->format('H:i:s') < self::BREAKFAST_TIME,
            // the guest was not in the hotel at breakfast time of the date (arrived later that day): nothing to ask
            'breakfast_due' => $this->stayHadBreakfastOn($ci, $date),
            'is_cp' => $isCp,
            'date' => Carbon::parse($date)->format('d-m-Y'),
            'room_no' => (string) $ci->room_number,
            'persons' => (int) $ci->no_of_guests + (int) $ci->child,
            'marked' => (bool) $mark,
            'ate' => $mark ? (int) $mark->ate : null,
            'not_ate' => $mark ? (int) $mark->not_ate : null,
        ]);
    }

    /** Breakfast starts at this time: a guest who checks out earlier did not have the complimentary breakfast. */
    private const BREAKFAST_TIME = '07:30:00';

    /**
     * Was the stay in the hotel for the breakfast of $date? Yes when it arrived before that date, arrived that
     * day before 7:30 AM, or its breakfast was shifted to the arrival day. (A guest arriving at 5 PM has no
     * breakfast that morning.)
     */
    private function stayHadBreakfastOn(CheckIn $ci, string $date): bool
    {
        if ($ci->breakfast_shifted_to_today) {
            return true;
        }
        $inDate = $ci->getRawOriginal('original_check_in_date') ?: $ci->getRawOriginal('check_in_date');
        if (!$inDate) {
            return true;
        }
        $inDate = Carbon::parse($inDate)->toDateString();
        if ($inDate < $date) {
            return true;
        }
        if ($inDate > $date) {
            return false;
        }
        $inTime = $ci->original_check_in_time ?: $ci->check_in_time;
        return $inTime ? date('H:i:s', strtotime($inTime)) < self::BREAKFAST_TIME : false;
    }

    /**
     * A CP stay checked out on $date before 7:30 AM: breakfast of that date = NO for all its guests.
     * A mark saved after the checkout (a manual correction) is left as it is.
     */
    private function autoMarkBreakfastNo(CheckIn $ci, string $date): void
    {
        $outDate = $ci->getRawOriginal('check_out_date');
        $outTime = $ci->check_out_time ? date('H:i:s', strtotime($ci->check_out_time)) : null;
        if (!$outDate || !$outTime || Carbon::parse($outDate)->toDateString() !== $date || $outTime >= self::BREAKFAST_TIME) {
            return;
        }
        $persons = (int) $ci->no_of_guests + (int) $ci->child;
        $checkedOutAt = Carbon::parse($date . ' ' . $outTime);
        $mark = \App\Models\ComplimentaryBreakfast::whereDate('date', $date)->where('check_in_id', $ci->id)->first();
        if ($mark && ($mark->updated_at && $mark->updated_at->gt($checkedOutAt->copy()->addMinutes(2)))) {
            return; // marked after the checkout by staff: keep it
        }
        if ($mark && (int) $mark->ate === 0 && (int) $mark->not_ate === $persons) {
            return; // already NO
        }
        \App\Models\ComplimentaryBreakfast::updateOrCreate(
            ['date' => $date, 'check_in_id' => $ci->id],
            [
                'booking_id' => $ci->booking_id,
                'room_number' => (string) $ci->room_number,
                'persons' => $persons,
                'ate' => 0,
                'not_ate' => $persons,
                'user_name' => 'AUTO (CHECK OUT ' . substr($outTime, 0, 5) . ')',
            ]
        );
    }

    /**
     * Complimentary Breakfast YES / NO: save how many of a stay's guests ate and did not eat on a date.
     * POST /api/reports/complimentary-breakfast/mark  { date, check_in_id, ate, not_ate }
     */
    public function markComplimentaryBreakfast(Request $request)
    {
        $validated = $request->validate([
            'date' => 'required|date',
            'check_in_id' => 'required|integer|exists:check_ins,id',
            'ate' => 'required|integer|min:0',
            'not_ate' => 'required|integer|min:0',
        ]);
        $ci = CheckIn::findOrFail($validated['check_in_id']);
        $persons = (int) $ci->no_of_guests + (int) $ci->child;
        if ($persons > 0 && $validated['ate'] + $validated['not_ate'] > $persons) {
            return response()->json(['message' => "Room {$ci->room_number} has only {$persons} guest(s)."], 422);
        }
        $user = $request->user()?->name ?? $request->input('user_name');

        $mark = \App\Models\ComplimentaryBreakfast::updateOrCreate(
            ['date' => Carbon::parse($validated['date'])->toDateString(), 'check_in_id' => $ci->id],
            [
                'booking_id' => $ci->booking_id,
                'room_number' => (string) $ci->room_number,
                'persons' => $persons,
                'ate' => $validated['ate'],
                'not_ate' => $validated['not_ate'],
                'user_name' => $user,
            ]
        );
        return response()->json(['message' => 'Breakfast saved', 'data' => $mark]);
    }

    /**
     * Search Guest History by Name or Phone
     */
    public function guestHistory(Request $request)
    {
        $query = $request->input('search');

        if (empty($query)) {
            return response()->json([]);
        }

        // Search for check-ins matching name or phone
        $checkIns = CheckIn::where('check_in_guest_name', 'LIKE', "%{$query}%")
            ->orWhere('guest_phone_no', 'LIKE', "%{$query}%")
            ->orderBy('check_in_date', 'desc')
            ->get();

        $grouped = $checkIns->groupBy('guest_phone_no');

        $result = [];

        foreach ($grouped as $phone => $records) {
            $latestName = $records->first()->check_in_guest_name;
            
            $history = $records->map(function ($ci) {
                return [
                    'r_no' => $ci->room_number,
                    'company_name' => $ci->company_name ?: 'WALKIN',
                    'chk_in' => $ci->check_in_date ? \Carbon\Carbon::parse($ci->check_in_date)->format('Y-m-d') : null,
                    'chk_out' => $ci->check_out_date ? \Carbon\Carbon::parse($ci->check_out_date)->format('Y-m-d') : null,
                    'room_type' => $ci->room_type,
                    'booking_type' => $ci->booking_type,
                    'room_charges' => number_format((float)$ci->room_charges, 2, '.', ''),
                    'nights' => (int)$ci->no_of_nights,
                    'gross' => number_format((float)$ci->total_gross, 2, '.', ''),
                ];
            })->values()->all();

            $result[] = [
                'search_label' => strtoupper("{$latestName} - {$phone}"),
                'guest_name' => $latestName,
                'phone_no' => $phone,
                'history' => $history,
            ];
        }

        return response()->json($result);
    }

    /**
     * Import Guest History from Excel/CSV file
     * Saves data into check_ins table with status 'Checked-Out'
     */
    public function importGuestHistory(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());

        try {
            if ($extension === 'csv' || $extension === 'txt') {
                $reader = new \PhpOffice\PhpSpreadsheet\Reader\Csv();
            } elseif ($extension === 'xls') {
                $reader = new \PhpOffice\PhpSpreadsheet\Reader\Xls();
            } else {
                $reader = new \PhpOffice\PhpSpreadsheet\Reader\Xlsx();
            }

            $spreadsheet = $reader->load($file->getPathname());
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, true, true, true);

            if (count($rows) < 2) {
                return response()->json(['error' => 'Excel file is empty or has only headers'], 422);
            }

            // First row is header
            $headerRow = array_shift($rows);
            $headers = array_map(function ($h) {
                return strtolower(trim(str_replace([' ', '-', '/'], '_', $h ?? '')));
            }, $headerRow);

            // Column mapping: Excel header => check_ins DB column
            $columnMap = [
                'guest_name'        => 'check_in_guest_name',
                'name'              => 'check_in_guest_name',
                'check_in_guest_name' => 'check_in_guest_name',
                'phone'             => 'guest_phone_no',
                'phone_no'          => 'guest_phone_no',
                'guest_phone_no'    => 'guest_phone_no',
                'mobile'            => 'guest_phone_no',
                'mobile_no'         => 'guest_phone_no',
                'room_no'           => 'room_number',
                'room_number'       => 'room_number',
                'r_no'              => 'room_number',
                'room'              => 'room_number',
                'company_name'      => 'company_name',
                'company'           => 'company_name',
                'booking_id'        => 'booking_id',
                'check_in_date'     => 'check_in_date',
                'chk_in'            => 'check_in_date',
                'checkin_date'      => 'check_in_date',
                'check_in'          => 'check_in_date',
                'check_out_date'    => 'check_out_date',
                'chk_out'           => 'check_out_date',
                'checkout_date'     => 'check_out_date',
                'check_out'         => 'check_out_date',
                'room_type'         => 'room_type',
                'booking_type'      => 'booking_type',
                'room_charges'      => 'room_charges',
                'charges'           => 'room_charges',
                'tariff'            => 'room_charges',
                'rate'              => 'room_charges',
                'nights'            => 'no_of_nights',
                'no_of_nights'      => 'no_of_nights',
                'total_gross'       => 'total_gross',
                'gross'             => 'total_gross',
                'total'             => 'total_gross',
                'persons'           => 'no_of_guests',
                'no_of_guests'      => 'no_of_guests',
                'pax'               => 'no_of_guests',
                'food_plan'         => 'ep_cp_plan',
                'ep_cp_plan'        => 'ep_cp_plan',
                'ep_cp'             => 'ep_cp_plan',
                'id_proof_type'     => 'id_proof_type',
                'id_proof_no'       => 'id_proof_no',
                'id_no'             => 'id_proof_no',
                'remarks'           => 'remarks',
                'remark'            => 'remarks',
                'reference'         => 'reference',
                'state'             => 'state',
                'address'           => 'address',
                'visiting_purpose'  => 'visiting_purpose',
            ];

            // Map header index to DB column
            $mappedColumns = [];
            foreach ($headers as $colLetter => $headerName) {
                if (isset($columnMap[$headerName])) {
                    $mappedColumns[$colLetter] = $columnMap[$headerName];
                }
            }

            if (empty($mappedColumns)) {
                return response()->json([
                    'error' => 'No matching columns found in Excel. Expected headers like: guest_name, phone_no, room_no, check_in_date, check_out_date, room_type, booking_type, room_charges, nights, total_gross'
                ], 422);
            }

            $imported = 0;
            $skipped = 0;
            $errors = [];

            foreach ($rows as $rowIndex => $row) {
                $data = [];
                foreach ($mappedColumns as $colLetter => $dbColumn) {
                    $value = $row[$colLetter] ?? null;
                    if ($value !== null && $value !== '') {
                        $data[$dbColumn] = trim($value);
                    }
                }

                // Skip completely empty rows
                if (empty($data) || !isset($data['check_in_guest_name']) || empty($data['check_in_guest_name'])) {
                    $skipped++;
                    continue;
                }

                try {
                    // Parse dates if they exist
                    foreach (['check_in_date', 'check_out_date'] as $dateField) {
                        if (isset($data[$dateField]) && !empty($data[$dateField])) {
                            // Handle Excel numeric date format
                            if (is_numeric($data[$dateField])) {
                                $data[$dateField] = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($data[$dateField])->format('Y-m-d');
                            } else {
                                $data[$dateField] = Carbon::parse($data[$dateField])->format('Y-m-d');
                            }
                        }
                    }

                    // Numeric fields
                    if (isset($data['room_charges'])) $data['room_charges'] = (float) $data['room_charges'];
                    if (isset($data['no_of_nights'])) $data['no_of_nights'] = (int) $data['no_of_nights'];
                    if (isset($data['total_gross'])) $data['total_gross'] = (float) $data['total_gross'];
                    if (isset($data['no_of_guests'])) $data['no_of_guests'] = (int) $data['no_of_guests'];

                    // Auto-calculate missing fields
                    if (!isset($data['no_of_nights']) && isset($data['check_in_date']) && isset($data['check_out_date'])) {
                        $data['no_of_nights'] = Carbon::parse($data['check_in_date'])->diffInDays(Carbon::parse($data['check_out_date']));
                    }
                    if (!isset($data['total_gross']) && isset($data['room_charges']) && isset($data['no_of_nights'])) {
                        $data['total_gross'] = $data['room_charges'] * $data['no_of_nights'];
                    }

                    // Set default values
                    $data['status'] = 'Checked-Out';
                    $data['booking_guest_name'] = $data['check_in_guest_name'];
                    if (isset($data['guest_phone_no'])) {
                        $data['booking_phone_no'] = $data['guest_phone_no'];
                    }

                    CheckIn::create($data);
                    $imported++;
                } catch (\Exception $e) {
                    $skipped++;
                    $errors[] = 'Row ' . ($rowIndex + 2) . ': ' . $e->getMessage();
                }
            }

            return response()->json([
                'message' => "Import completed! {$imported} records imported, {$skipped} skipped.",
                'imported' => $imported,
                'skipped' => $skipped,
                'errors' => array_slice($errors, 0, 10), // Only show first 10 errors
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to read Excel file: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Guest Additional Services Report
     */
    public function guestAdditionalServicesReport(Request $request)
    {
        $query = \App\Models\GuestAdditionalService::query();

        if ($request->filled('this_month') && ($request->this_month == 'true' || $request->this_month == 1)) {
            $fromDate = \Carbon\Carbon::now()->startOfMonth()->format('Y-m-d');
            $toDate = \Carbon\Carbon::now()->endOfMonth()->format('Y-m-d');
            $query->whereBetween('transaction_date', [$fromDate, $toDate]);
        } elseif ($request->filled('today') && ($request->today == 'true' || $request->today == 1)) {
            $query->whereDate('transaction_date', \Carbon\Carbon::today()->toDateString());
        } elseif ($request->filled('from_date') && $request->filled('to_date')) {
            $query->whereDate('transaction_date', '>=', $request->from_date)
                  ->whereDate('transaction_date', '<=', $request->to_date);
        } elseif ($request->filled('date')) {
            $query->whereDate('transaction_date', $request->date);
        } else {
            $query->whereDate('transaction_date', \Carbon\Carbon::today()->toDateString());
        }

        $data = $query->orderBy('id', 'desc')->get();

        $todayPaid = \App\Models\GuestAdditionalService::whereDate('transaction_date', \Carbon\Carbon::today()->toDateString())->sum('present_paid');
        
        $monthStart = \Carbon\Carbon::now()->startOfMonth()->format('Y-m-d');
        $monthEnd = \Carbon\Carbon::now()->endOfMonth()->format('Y-m-d');
        $thisMonthPaid = \App\Models\GuestAdditionalService::whereBetween('transaction_date', [$monthStart, $monthEnd])->sum('present_paid');

        $totals = [
            'total_charges'     => round($data->sum('total_charges'), 2),
            'present_paid'      => round($data->sum('present_paid'), 2),
            'remaining_balance' => round($data->sum('remaining_balance'), 2),
            'today_paid'        => round($todayPaid, 2),
            'this_month_paid'   => round($thisMonthPaid, 2),
        ];

        return response()->json([
            'data'    => $data,
            'summary' => $totals
        ]);
    }

    /**
     * Pending Check-ins and Check-outs Report
     */
    public function pendingActionsReport(Request $request)
    {
        $date = $request->input('date', Carbon::yesterday()->toDateString());
        $startDate = Carbon::parse($date)->subDays(7)->toDateString();

        $shift = \App\Models\Shift::where('status', 'Open')->latest()->first();

        if (!$shift) {
            return response()->json([
                'date' => $date,
                'start_date' => $startDate,
                'pending_checkins' => [],
                'pending_checkouts' => [],
                'pending_balances' => [],
            ]);
        }

        // 1. Pending Check-ins (Missed / Current Reservations waiting for Check-in)
        // Listed only once its last date (check-out date) has come: a stay of several nights that is not
        // checked in yet is not pending (and does not lock the screen) before its check-out date.
        $lastDay = $request->input('date') ?: Carbon::today()->toDateString();
        $pendingCheckins = \App\Models\Reservation::whereDate('check_in_date', '<=', $date)
            ->whereDate('check_out_date', '<=', $lastDay)
            ->whereIn('status', ['CONFIRMED', 'Confirmed', 'RESERVED', 'Reserved', 'PENDING', 'Pending'])
            ->orderBy('check_in_date', 'desc')
            ->get()
            ->filter(function($res) {
                $checkedInCount = \App\Models\CheckIn::where('reservation_id', $res->id)->whereNotIn('status', ['CANCELLED', 'Cancelled'])->count();
                $noOfRooms = $res->no_of_rooms ?: (is_array($res->rooms_summary) ? count($res->rooms_summary) : 1);
                return ($noOfRooms - $checkedInCount) > 0;
            })
            ->map(function($res) {
                $checkedInCount = \App\Models\CheckIn::where('reservation_id', $res->id)->whereNotIn('status', ['CANCELLED', 'Cancelled'])->count();
                $noOfRooms = $res->no_of_rooms ?: (is_array($res->rooms_summary) ? count($res->rooms_summary) : 1);
                return [
                    'id' => $res->id,
                    'booking_id' => $res->booking_id,
                    'company_name' => $res->company_name ?: 'WALKIN',
                    'guest_name' => $res->guest_name ?: $res->booking_guest_name ?: $res->check_in_guest_name ?: '',
                    'check_in_guest_name' => $res->guest_name ?: $res->booking_guest_name ?: $res->check_in_guest_name ?: '',
                    'check_in_date' => $res->check_in_date ? Carbon::parse($res->check_in_date)->format('Y-m-d') : null,
                    'check_out_date' => $res->check_out_date ? Carbon::parse($res->check_out_date)->format('Y-m-d') : null,
                    'no_of_rooms' => $noOfRooms,
                    'checked_in_rooms_count' => $checkedInCount,
                    'total_gross_amt' => (float)($res->total_gross_amt ?: $res->total_gross ?: 0),
                    'advance_amt' => (float)($res->advance_amt ?: $res->advance ?: 0),
                    'balance_amt' => (float)($res->balance_amt ?: $res->balance ?: 0),
                    'status' => $res->status,
                    'room_number' => $res->room_number,
                ];
            })
            ->values();

        // 2. Pending / Overdue Check-outs (Guests supposed to checkout but still CHECKED-IN)
        $pendingCheckouts = \App\Models\CheckIn::whereDate('check_out_date', '<=', $date)
            ->whereIn('status', ['CHECKED-IN', 'Checked-In', 'Checked-in', 'IN PROGRESS', 'PARTIALLY CHECKED-OUT', 'Partially Checked-Out'])
            ->orderBy('room_number', 'asc')
            ->get()
            ->map(function ($ci) {
                $gross = (float)($ci->total_gross ?: $ci->room_charges ?: 0);
                $advance = (float)($ci->advance_amt ?: $ci->advance ?: 0);
                $balance = (float)($ci->balance_amt ?: max(0, $gross - $advance));
                return [
                    'id' => $ci->id,
                    'room_number' => $ci->room_number,
                    'company_name' => $ci->company_name ?: 'WALKIN',
                    'booking_id' => $ci->booking_id ?: ($ci->reservation_id ? 'RES-' . $ci->reservation_id : ''),
                    'reservation_id' => $ci->reservation_id,
                    'guest_name' => $ci->check_in_guest_name ?: $ci->booking_guest_name ?: '',
                    'check_in_guest_name' => $ci->check_in_guest_name ?: $ci->booking_guest_name ?: '',
                    'check_out_date' => $ci->check_out_date ? Carbon::parse($ci->check_out_date)->format('Y-m-d') : null,
                    'total_gross_amt' => $gross,
                    'advance_amt' => $advance,
                    'balance_amt' => $balance,
                    'status' => $ci->status,
                ];
            })
            ->values();

        // 3. Pending Balances & Pending Amounts
        $shiftController = new \App\Http\Controllers\ShiftController();
        $dayAmountTransactions = $shiftController->getShiftTransactionsAndServices($shift);
        $unifiedTransactions = $shiftController->getUnifiedShiftActivity($shift, $dayAmountTransactions);

        // All pending-amount records: marked in this shift -> "Pending Amounts", older ones are carried forward
        // into "Pending Balances". (Reading only this shift's records once one existed made every carried-forward
        // room vanish as soon as another room was marked Pending.)
        $pendingAmountsDb = \App\Models\PendingAmount::all();
        // beverages marked pending ("STK-<sale id>") are listed from the sale itself (see 5. below)
        $bevMarks = $pendingAmountsDb->filter(fn ($pa) => str_starts_with((string) $pa->original_id, 'STK-'))->keyBy('original_id');
        $pendingAmountsDb = $pendingAmountsDb->reject(fn ($pa) => str_starts_with((string) $pa->original_id, 'STK-'))->values();

        $shiftStartTime = $shift->start_time;

        $markedPendingAmounts = $pendingAmountsDb->filter(function($pa) use ($shiftStartTime) {
            if (strtoupper($pa->status ?? '') !== 'PENDING AMOUNT') {
                return false;
            }
            if (!$shiftStartTime || !$pa->updated_at) {
                return false;
            }
            return \Carbon\Carbon::parse($pa->updated_at)->gte(\Carbon\Carbon::parse($shiftStartTime));
        });

        $unmarkedPendingAmounts = $pendingAmountsDb->filter(function($pa) use ($markedPendingAmounts) {
            return !$markedPendingAmounts->contains('id', $pa->id);
        });

        // The live (not checked-out) stay a pending record belongs to. Found by booking first: the room saved on
        // the record goes stale when the guest is shifted (marked in 301, now in 303). A multi-room booking
        // picks its room by the saved room number.
        $openStatuses = ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED'];
        $liveCiFor = function ($pa) use ($openStatuses) {
            $ci = null;
            if (!empty($pa->booking_id)) {
                $cands = \App\Models\CheckIn::where('booking_id', $pa->booking_id)
                    ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), $openStatuses)
                    ->orderByDesc('id')->get();
                $ci = $cands->count() === 1 ? $cands->first() : ($cands->firstWhere('room_number', (string) $pa->room_number) ?? $cands->first());
            }
            // only a record without a booking is matched by room: a checked-out booking must not pick the next
            // guest in that room (and show their balance under this record)
            if (!$ci && empty($pa->booking_id) && !empty($pa->room_number)) {
                $ci = \App\Models\CheckIn::where('room_number', $pa->room_number)
                    ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), $openStatuses)
                    ->latest('id')->first();
            }
            return $ci;
        };

        // A marked record stands for ONE room of ONE booking. Match on room (+ booking when known) only: matching
        // on a bare row id (check-in ids and transaction ids overlap) or on the booking alone (all rooms of a
        // multi-room booking) moved other rooms too. The room is the stay's current room.
        $markedKeys = $markedPendingAmounts->map(function ($pa) use ($liveCiFor) {
            $ci = $liveCiFor($pa);
            return [(string) ($ci->room_number ?? $pa->room_number), strtoupper(trim((string) $pa->booking_id))];
        })->values()->all();
        $isMarked = function ($room, $booking) use ($markedKeys) {
            $room = (string) $room;
            $booking = strtoupper(trim((string) $booking));
            foreach ($markedKeys as [$mRoom, $mBooking]) {
                if ($mRoom !== '' && $mRoom === $room && ($mBooking === '' || $booking === '' || $mBooking === $booking)) {
                    return true;
                }
            }
            return false;
        };

        // 3a. Current shift pending balances
        $shiftPendingBalances = $unifiedTransactions->filter(function($tx) use ($isMarked) {
            if (($tx->record_type ?? '') === 'PENDING_AMOUNT') {
                return false;
            }
            // beverages are listed on their own (5. below), not as the room's balance
            if (str_contains((string) ($tx->id ?? ''), 'STK-')) {
                return false;
            }
            $balance = (float)($tx->balance ?? $tx->balance_amt ?? 0);
            if ($balance <= 0) {
                return false;
            }
            $txId = (string)($tx->id ?? '');
            $txRoom = (string)($tx->room_number ?? '');
            $txBooking = (string)($tx->booking_id ?? '');

            if ($isMarked($txRoom, $txBooking)) {
                return false;
            }

            // Only stays that are still checked in are pending. The shift row shows the balance at check-in
            // time, so a guest who has since paid and checked out must not appear here.
            $liveCi = \App\Models\CheckIn::where('room_number', $txRoom)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED'])
                ->when(!empty($tx->reservation_id), fn ($q) => $q->where('reservation_id', $tx->reservation_id))
                ->latest('id')->first();
            if (!$liveCi) {
                return false;
            }
            $isServiceRow = str_starts_with($txId, 'SRV-') || strtoupper((string)($tx->adv_type ?? '')) === 'EXTRA';
            if (!$isServiceRow) {
                // use the live room balance (all advances counted), not the shift-time figure
                $liveBal = (float) $liveCi->balance_amt;
                if ($liveBal <= 0) {
                    return false;
                }
                $tx->setAttribute('balance', number_format($liveBal, 2, '.', ''));
                $tx->setAttribute('balance_amt', number_format($liveBal, 2, '.', ''));
            }
            return true;
        })->map(function ($tx) {
            return [
                'id' => $tx->id,
                'room_number' => (string)$tx->room_number,
                'company_name' => $tx->company_name,
                'booking_id' => $tx->booking_id ?? '',
                'guest_name' => $tx->guest_name ?? $tx->check_in_guest_name ?? '',
                'status' => strtoupper($tx->payment_type ?? $tx->status ?? 'SERVICE'),
                'bill_amt' => number_format((float)($tx->gross_amount ?? $tx->total_gross ?? 0), 2, '.', ''),
                'pay' => number_format((float)($tx->cash ?? 0) + (float)($tx->upi ?? 0) + (float)($tx->bank ?? 0) + (float)($tx->card ?? 0) + (float)($tx->credit ?? 0) + (float)($tx->cheque ?? 0), 2, '.', ''),
                'total_balance' => number_format((float)($tx->balance ?? $tx->balance_amt ?? 0), 2, '.', ''),
                'type' => 'balance',
                'is_balance' => true,
            ];
        });

        // 3b. Unmarked / Carried-forward PendingAmount records mapped into pending_balances
        $unmarkedBalances = $unmarkedPendingAmounts->map(function ($pa) use ($liveCiFor) {
            $ci = $liveCiFor($pa);

            // Real-time balance validation: If room balance is <= 0 or check-in is not active, filter out
            $currentBal = $ci ? (float)$ci->balance_amt : 0;
            if ($currentBal <= 0) {
                return null;
            }

            return [
                'id' => $pa->id,
                'original_id' => $pa->original_id,
                'room_number' => (string)($ci->room_number ?? $pa->room_number), // current room (after a shift)
                'company_name' => $pa->company_name ?: 'WALKIN',
                'booking_id' => $pa->booking_id ?? '',
                'guest_name' => $pa->guest_name ?? '',
                'status' => strtoupper($pa->status ?? 'CHECKED-IN'),
                'bill_amt' => number_format((float)($ci ? $ci->total_gross : $pa->bill_amt), 2, '.', ''),
                'pay' => number_format((float)($ci ? $ci->advance_amt : $pa->pay), 2, '.', ''),
                'total_balance' => number_format($currentBal, 2, '.', ''),
                'type' => 'balance',
                'is_balance' => true,
            ];
        })->filter()->values();

        // 3c. Every other stay still checked in with an unpaid (non-credit) balance: a stay with no balance row in
        // this shift and no saved pending record (e.g. room 206 staying on from earlier days) must still be listed.
        // Same stays the room chart shows with a balance and User Shift / User Date Wise carry forward.
        $listedRooms = $shiftPendingBalances->pluck('room_number')->concat($unmarkedBalances->pluck('room_number'))
            ->map(fn ($r) => (string) $r)->flip();
        $openStayBalances = \App\Models\CheckIn::whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), $openStatuses)
            ->where('balance_amt', '>', 0)
            ->where(function ($q) {
                $q->whereNull('is_credit')->orWhere('is_credit', 0);
            })
            ->orderBy('room_number')->get()
            ->reject(fn ($ci) => strtoupper((string) $ci->pay_mode) === 'CREDIT' || (float) $ci->credit > 0
                || isset($listedRooms[(string) $ci->room_number]))
            ->map(fn ($ci) => [
                'id' => 'CI-' . $ci->id,
                'check_in_id' => $ci->id,
                'room_number' => (string) $ci->room_number,
                'company_name' => $ci->company_name ?: 'WALKIN',
                'booking_id' => $ci->booking_id ?? '',
                'guest_name' => $ci->check_in_guest_name ?: $ci->booking_guest_name ?: '',
                'status' => 'CHECKED-IN',
                'bill_amt' => number_format((float) $ci->total_gross, 2, '.', ''),
                'pay' => number_format((float) $ci->advance_amt, 2, '.', ''),
                'total_balance' => number_format((float) $ci->balance_amt, 2, '.', ''),
                'type' => 'balance',
                'is_balance' => true,
            ])->values();

        $pendingBalances = $shiftPendingBalances
            ->concat($unmarkedBalances)
            ->concat($openStayBalances)
            ->reject(function($item) use ($isMarked) {
                $rNo = is_array($item) ? ($item['room_number'] ?? '') : ($item->room_number ?? '');
                $bId = is_array($item) ? ($item['booking_id'] ?? '') : ($item->booking_id ?? '');
                return $isMarked($rNo, $bId);
            })
            ->unique('room_number')
            ->values();

        // 4. Pending Amounts (Items explicitly marked with status PENDING AMOUNT)
        $pendingAmounts = $markedPendingAmounts->map(function ($pa) use ($liveCiFor) {
            $ci = $liveCiFor($pa);
            $currentBal = $ci ? (float)$ci->balance_amt : (float)$pa->total_balance;
            if ($ci && $currentBal <= 0) {
                return null;
            }
            return [
                'id' => $pa->id,
                'original_id' => $pa->original_id,
                // the stay's current room and amounts (the saved ones go stale after a room shift / payment)
                'room_number' => (string)($ci->room_number ?? $pa->room_number),
                'company_name' => $pa->company_name ?: 'WALKIN',
                'booking_id' => $pa->booking_id ?? '',
                'guest_name' => $pa->guest_name ?? '',
                'status' => 'PENDING AMOUNT',
                'bill_amt' => number_format((float)($ci ? $ci->total_gross : $pa->bill_amt), 2, '.', ''),
                'pay' => number_format((float)($ci ? $ci->advance_amt : $pa->pay), 2, '.', ''),
                'total_balance' => number_format($currentBal, 2, '.', ''),
                'type' => $pa->type ?: 'balance',
                'is_balance' => true,
            ];
        })->filter()->unique(fn ($r) => $r['room_number'] . '|' . $r['booking_id'])->values();

        // 5. PENDING beverages (not paid yet): in Pending Balances until marked Pending in this shift, then in
        // Pending Amounts. Paid (pay mode CASH / UPI) -> gone from both.
        foreach (\App\Models\StockSale::where('pay_mode', 'PENDING')->orderBy('created_at')->get() as $s) {
            $stay = $s->stayInfo();
            $mark = $bevMarks->get('STK-' . $s->id);
            $markedNow = $mark && strtoupper((string) $mark->status) === 'PENDING AMOUNT' && $shiftStartTime && $mark->updated_at
                && Carbon::parse($mark->updated_at)->gte(Carbon::parse($shiftStartTime));
            $row = [
                'id' => $markedNow ? $mark->id : 'STK-' . $s->id,
                'original_id' => 'STK-' . $s->id,
                'room_number' => (string) ($s->room_number ?? ''),
                'company_name' => $stay['company_name'] ?: 'WALKIN',
                'booking_id' => $stay['booking_id'],
                'guest_name' => $s->guest_name ?? '',
                'status' => $markedNow ? 'PENDING AMOUNT' : 'BEVERAGES (' . strtoupper($s->item_name) . ' x' . (int) $s->qty . ')',
                'item' => strtoupper($s->item_name) . ' x' . (int) $s->qty,
                'bill_amt' => number_format((float) $s->amount, 2, '.', ''),
                'pay' => '0.00',
                'total_balance' => number_format((float) $s->amount, 2, '.', ''),
                'type' => 'beverages',
                'is_balance' => true,
                'is_beverage' => true,
            ];
            if ($markedNow) {
                $pendingAmounts->push($row);
            } else {
                $pendingBalances->push($row);
            }
        }

        return response()->json([
            'date' => $date,
            'start_date' => $startDate,
            'pending_checkins' => $pendingCheckins,
            'pending_checkouts' => $pendingCheckouts,
            'pending_balances' => $pendingBalances,
            'pending_amounts' => $pendingAmounts,
        ]);
    }

    public function markPendingAmount(\Illuminate\Http\Request $request)
    {
        // only admin / super admin may move a balance to Pending Amounts
        $role = str_replace([' ', '_'], '', strtolower(trim((string) ($request->user()->role ?? ''))));
        if (!in_array($role, ['admin', 'superadmin'])) {
            return response()->json(['message' => 'Only admin can mark a pending amount.'], 403);
        }
        $validated = $request->validate([
            'original_id' => 'required',
            'room_number' => 'nullable|string',
            'company_name' => 'nullable|string',
            'booking_id' => 'nullable|string',
            'guest_name' => 'nullable|string',
            'status' => 'nullable|string',
            'bill_amt' => 'nullable|numeric',
            'pay' => 'nullable|numeric',
            'total_balance' => 'nullable|numeric',
            'type' => 'nullable|string',
        ]);

        $validated['shift_id'] = \App\Models\Shift::where('status', 'Open')->latest()->value('id');
        $validated['status'] = 'PENDING AMOUNT';

        // One record per room + booking (row ids of check-ins and transactions overlap, so keying on the id
        // could overwrite another room's record). A pending beverage ("STK-<sale id>") has its own record.
        $isBeverage = str_starts_with((string) $validated['original_id'], 'STK-');
        if ($isBeverage) {
            $validated['type'] = 'beverages';
        }
        $key = $isBeverage ? ['original_id' => $validated['original_id']] : (!empty($validated['room_number'])
            ? ['room_number' => $validated['room_number'], 'booking_id' => $validated['booking_id'] ?? null]
            : ['original_id' => $validated['original_id']]);
        // the latest marking wins: marking it pending again saves that user and that date / time
        // (created_at is the "marked at" time the reports show, so it is reset on every marking)
        $user = $request->user();
        $name = $user ? ($user->username ?: $user->name) : null;
        $validated['user_name'] = $name ? strtoupper(trim($name)) : null;
        $pa = \App\Models\PendingAmount::updateOrCreate($key, $validated);
        $pa->created_at = now();
        $pa->save();
        return response()->json(['message' => 'Moved to pending amounts successfully', 'data' => $pa]);
    }

    public function clearPendingAmount($id)
    {
        $pa = \App\Models\PendingAmount::find($id);
        if ($pa) {
            $pa->status = 'CHECKED-IN';
            $pa->save();
            return response()->json(['message' => 'Pending amount cleared successfully']);
        }
        return response()->json(['message' => 'Record not found'], 404);
    }

    /**
     * User Activity Report - Tracks all actions performed by any user / admin / super admin
     */
    public function userReport(Request $request)
    {
        // 1. Date Range Shortcuts handling
        if ($request->filled('this_month') && ($request->this_month == 'true' || $request->this_month == 1) ||
            $request->filled('this_month_view') && ($request->this_month_view == 'true' || $request->this_month_view == 1)) {
            $fromDate = Carbon::now()->startOfMonth()->toDateString();
            $toDate = Carbon::now()->endOfMonth()->toDateString();
        } else if ($request->filled('yesterday') && ($request->yesterday == 'true' || $request->yesterday == 1)) {
            $fromDate = Carbon::yesterday()->toDateString();
            $toDate = Carbon::yesterday()->toDateString();
        } else if ($request->filled('today') && ($request->today == 'true' || $request->today == 1)) {
            $fromDate = Carbon::today()->toDateString();
            $toDate = Carbon::today()->toDateString();
        } else {
            $rawFrom = $request->input('from_date', $request->input('date', Carbon::today()->toDateString()));
            $rawTo = $request->input('to_date', $rawFrom);
            try {
                $fromDate = Carbon::parse($rawFrom)->format('Y-m-d');
            } catch (\Exception $e) {
                $fromDate = Carbon::today()->toDateString();
            }
            try {
                $toDate = Carbon::parse($rawTo)->format('Y-m-d');
            } catch (\Exception $e) {
                $toDate = $fromDate;
            }
        }

        $startDateTime = $fromDate . ' 00:00:00';
        $endDateTime = $toDate . ' 23:59:59';

        $targetUser = $request->filled('user_name') && strtoupper(trim($request->user_name)) !== 'ALL' ? trim($request->user_name) : null;
        $search = $request->input('search', $request->input('query', $request->input('booking_id', $request->input('phone_no', $request->input('phone_number')))));
        $cleanSearch = $search ? preg_replace('/[^a-z0-9]/i', '', strtolower($search)) : null;

        $items = collect();

        // 1. DayAmountTransactions
        $txsQuery = DayAmountTransaction::query();
        if ($search) {
            $txsQuery->where(function($q) use ($search, $cleanSearch) {
                $q->where('booking_id', 'LIKE', '%' . $search . '%')
                  ->orWhere('guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('check_in_guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('phone_number', 'LIKE', '%' . $search . '%')
                  ->orWhere('guest_phone_no', 'LIKE', '%' . $search . '%')
                  ->orWhere('room_number', 'LIKE', '%' . $search . '%')
                  ->orWhere('user_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('company_name', 'LIKE', '%' . $search . '%');
                if (!empty($cleanSearch)) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(booking_id), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%'])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(phone_number), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%'])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(guest_name), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%']);
                }
            });
        } else {
            $txsQuery->where(function($q) use ($startDateTime, $endDateTime, $fromDate, $toDate) {
                $q->whereBetween('created_at', [$startDateTime, $endDateTime])
                  ->orWhereBetween('date', [$fromDate, $toDate]);
            });
        }
        $txs = $txsQuery->get();
        foreach ($txs as $t) {
            $uName = $this->sanitizeUserName($t->user_name ?: $t->tariff_by, null, $t->reservation_id, $t->room_number);
            if ($targetUser && strtoupper($uName) !== strtoupper($targetUser)) {
                continue;
            }

            $pType = strtoupper($t->payment_type ?? '');
            $aType = strtoupper($t->adv_type ?? '');

            if (in_array($pType, ['CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT (EARLY)', 'CHECKOUT (EARLY)']) 
                || in_array($aType, ['CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT (EARLY)', 'CHECKOUT (EARLY)'])
                || !empty($t->guest_additional_service_id)) {
                continue;
            }

            $roomShift = '';
            if (!empty($t->shifted_from)) {
                $roomShift = (string)$t->shifted_from;
            }

            $payModeUpperCheck = strtoupper(trim((string)($t->old_pay_mode ?: $t->adv_type ?: $t->payment_type ?: '')));
            $isBankModeCheck = in_array($payModeUpperCheck, ['BANK', 'ONLINE']) || str_contains($payModeUpperCheck, 'BANK') || str_contains(strtoupper((string)$t->receipt_no), 'BANK');
            $calcBankAmt = $isBankModeCheck ? (float)($t->old_amount > 0 ? $t->old_amount : 0) : 0;
            $calcTotal = (float)($t->cash ?? 0) + (float)($t->upi ?? 0) + (float)($t->card ?? 0) + (float)($t->cheque ?? 0) + (float)($t->credit ?? 0) + $calcBankAmt;
            $gross = (float)($t->total_gross > 0 ? $t->total_gross : ($t->old_amount > 0 ? $t->old_amount : ($calcTotal > 0 ? $calcTotal : 0)));
            if ($pType === 'REFUND' || $aType === 'REFUND' || ($t->refund ?? 0) > 0) {
                $gross = (float)($t->refund > 0 ? $t->refund : ($t->old_amount > 0 ? $t->old_amount : $calcTotal));
            }

            $phoneNo = $t->guest_phone_no ?? $t->phone_number ?? '';

            $entryDetailStr = $t->payment_type ?? $t->adv_type ?? 'Transaction';
            $pUpperCheck = strtoupper(trim((string)$entryDetailStr));
            if (in_array($pUpperCheck, ['CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)', 'CHECK IN', 'CHECKIN', 'CHECK-IN', 'CHECK IN UPDATE', 'CHECKIN UPDATE', 'CHECK IN CONTINUE'])) {
                $ciForTx = null;
                if (!empty($t->reservation_id)) {
                    $ciForTx = CheckIn::where('reservation_id', $t->reservation_id)->first();
                } elseif (!empty($t->booking_id)) {
                    $ciForTx = CheckIn::where('booking_id', $t->booking_id)->first();
                } elseif (!empty($t->room_number)) {
                    $ciForTx = CheckIn::where('room_number', (string)$t->room_number)
                        ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'checked-out', 'CHECKED-OUT'])
                        ->latest('id')
                        ->first();
                }
                if ($ciForTx && !empty($ciForTx->credit_company)) {
                    continue;
                }
            }

            if (in_array($pUpperCheck, ['PRINT BILL YES', 'PRINT-BILL YES', 'PRINTBILL YES'])) {
                $entryDetailStr = 'Print Bill (Yes)';
            } elseif (in_array($pUpperCheck, ['PRINT BILL NO', 'PRINT-BILL NO', 'PRINTBILL NO'])) {
                $entryDetailStr = 'Print Bill (No)';
            } elseif (!empty($t->credit_company) || in_array(strtoupper($entryDetailStr), ['CHECK IN (COMPANY CREDIT)', 'CHECKIN (COMPANY CREDIT)', 'CHECK-IN (COMPANY CREDIT)'])) {
                $entryDetailStr = 'CHECK IN (COMPANY CREDIT)';
            } elseif (in_array(strtoupper($entryDetailStr), ['CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)', 'TARIFF(CHANGE)', 'TARIFF (CHANGE)'])) {
                $entryDetailStr = 'Tariff(change)';
            } elseif ((bool)($t->is_credit ?? false) || strtoupper($t->pay_mode ?? '') === 'CREDIT' || in_array(strtoupper($entryDetailStr), ['CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)'])) {
                $entryDetailStr = !empty($t->credit_company) ? 'CHECK IN (COMPANY CREDIT)' : 'Check In (Credit)';
            } elseif (in_array(strtoupper($entryDetailStr), ['CHECK IN (NAME EDIT)', 'CHECKIN (NAME EDIT)', 'CHECK-IN (NAME EDIT)', 'CHECK IN NAME EDIT'])) {
                $entryDetailStr = 'CHECK IN (NAME EDIT)';
            } elseif (in_array(strtoupper($entryDetailStr), ['CHECK IN (PHONE EDIT)', 'CHECKIN (PHONE EDIT)', 'CHECK-IN (PHONE EDIT)', 'CHECK IN PHONE EDIT'])) {
                $entryDetailStr = 'CHECK IN (PHONE EDIT)';
            } elseif (in_array(strtoupper($entryDetailStr), ['CHECK IN (EDIT)', 'CHECKIN (EDIT)', 'CHECK-IN (EDIT)', 'CHECK IN EDIT'])) {
                $entryDetailStr = 'CHECK IN (EDIT)';
            } elseif (in_array(strtoupper($entryDetailStr), ['GUEST (GST NO & COMPANY NAME)', 'GUEST (GST NO & COMPANYNAME)', 'GUEST (COMPANY NAME)', 'GUEST (GST NO)'])) {
                $entryDetailStr = 'Guest (GST No & Company Name)';
            } elseif (in_array(strtoupper($entryDetailStr), ['BREAKFAST (TODAY)', 'BREAKFAST(TODAY)', 'CHECKIN UPDATE (CP TODAY)', 'CHECK-IN UPDATE (CP TODAY)', 'CHECK IN UPDATE (CP TODAY)'])) {
                $entryDetailStr = 'BREAKFAST (TODAY)';
            } elseif (in_array(strtoupper($entryDetailStr), ['CH-OUT (TIME UPDATE)', 'CH-OUT(TIME UPDATE)', 'CH OUT (TIME UPDATE)', 'CHECKOUT (TIME UPDATE)', 'CHECKOUT (TTIME UPDATE)', 'CHECKOUTTIME(UPDATE)', 'CHECKOUTTIME (UPDATE)', 'CHECKOUT TIME UPDATE', 'CHECKOUT TIME (UPDATE)', 'CHECK OUT (TIME UPDATE)', 'CHECK-OUT (TIME UPDATE)', 'CHECK OUT TIME UPDATE'])) {
                $entryDetailStr = 'CH-OUT (TIME UPDATE)';
            } elseif (in_array(strtoupper($entryDetailStr), ['CHECKIN UPDATE', 'CHECK-IN UPDATE', 'CHECK IN UPDATE'])) {
                $entryDetailStr = 'Check In Update';
            } elseif (strtoupper($entryDetailStr) === 'CHECK IN CONTINUE') {
                // Stay extended (later check-out): an update audit row, shown as "Check In Continue"
                $entryDetailStr = 'Check In Continue';
            } elseif (in_array(strtoupper($entryDetailStr), ['SETTLEMENT', 'SETTLEMENT PAY', 'CHECKOUT SETTLEMENT', 'CHECK OUT SETTLEMENT'])) {
                $entryDetailStr = 'Settlement';
            } elseif (in_array(strtoupper($entryDetailStr), ['CONTINUE CHECK IN', 'EXTEND STAY', 'STAY EXTENSION', 'CONTINUE'])) {
                $entryDetailStr = 'Continue';
            } elseif (in_array(strtoupper($entryDetailStr), ['ROLLBACK CHECKOUT', 'ROLLBACK EXTEND', 'ROLLBACK-EXTEND', 'CHECK OUT (ROLL BACK)', 'CHECKOUT (ROLLBACK)'])) {
                $entryDetailStr = 'Check Out (Roll Back)';
            } elseif (in_array(strtoupper($entryDetailStr), ['CHECK IN REMOVE', 'CHECKIN REMOVE', 'CHECK-IN REMOVE', 'CHECK IN REMOVED', 'CHECKIN REMOVED', 'CHECK-IN REMOVED', 'CH-IN (REMOVE)', 'CHECK IN (REMOVE)'])) {
                $entryDetailStr = 'Ch-In (Remove)';
            } elseif (in_array(strtoupper($entryDetailStr), ['RESERVATION SWITCH', 'RESERVATION_SWITCH', 'RESERVATIONSWITCH', 'SWITCH RESERVATION', 'CHECKIN(MISTAKE BOOKING)', 'CHECK IN (MISTAKE BOOKING)', 'MISTAKE BOOKING', 'CHECKIN (MISTAKE BOOKING)', 'MISTAKE GUEST SHIFT', 'MISTAKE GUEST', 'MISTAKE GUEST(BOOKING)', 'MISTAKE GUEST (BOOKING)']) || str_contains(strtoupper($entryDetailStr), 'RESERVATION SWITCH') || str_contains(strtoupper($entryDetailStr), 'MISTAKE BOOKING')) {
                $entryDetailStr = 'Checkin(Mistake Booking)';
            } elseif (in_array(strtoupper($entryDetailStr), ['LATE CHECKOUT', 'LATE CHECK OUT', 'LATE CHECK-OUT', 'LATE-CHECKOUT'])) {
                $entryDetailStr = 'Late Checkout';
            } elseif (in_array(strtoupper($entryDetailStr), ['EXTRA PERSON', 'EXTRA', 'EXTRA_PERSON'])) {
                $entryDetailStr = 'Extra Person';
            } elseif (str_contains(strtoupper($entryDetailStr), 'EARLY CHECK')) {
                $entryDetailStr = 'Early Checkin';
            }

            // "LATE CHECK OUT (SETTLEMENT)": the zero row logged when a Late Checkout charge is settled. It is not a
            // checkout (it read as "Check Out (Late Time)"); the service row shows "Late Checkout (Settlement)" instead
            $pSettleNorm = str_replace(['-', '  '], ' ', strtoupper((string) ($t->payment_type ?? '') . ' ' . ($t->adv_type ?? '')));
            if (str_contains($pSettleNorm, 'SETTLEMENT') && str_contains($pSettleNorm, 'LATE')
                && (str_contains($pSettleNorm, 'CHECK OUT') || str_contains($pSettleNorm, 'CHECKOUT'))) {
                continue;
            }

            // Checkout rollback is shown once as an audit row (no amounts); stay extensions stay hidden
            $isRollbackRow = $entryDetailStr === 'Check Out (Roll Back)'
                || (str_contains(strtoupper($entryDetailStr), 'ROLLBACK') && str_contains(strtoupper($entryDetailStr), 'CHECKOUT'));
            if (!$isRollbackRow && (in_array($entryDetailStr, ['Continue', 'Stay Extension']) || str_contains(strtoupper($entryDetailStr), 'ROLLBACK'))) {
                continue;
            }
            if ($isRollbackRow) {
                $entryDetailStr = 'Check Out (Roll Back)';
            }

            $isReservationTx = strtoupper($entryDetailStr) === 'RESERVATION' || $pType === 'RESERVATION' || $aType === 'RESERVATION';
            $roomNoVal = $isReservationTx ? '' : (string)($t->room_number ?? '');

            $txDateStr = !empty($t->date) ? $t->date : (!empty($t->receipt_date) ? $t->receipt_date : null);
            $txTimeStr = !empty($t->time) ? $t->time : null;

            if ($txDateStr) {
                $dateOnly = explode(' ', trim($txDateStr))[0];
                $timeOnly = !empty($txTimeStr) ? trim(explode(' ', trim($txTimeStr))[0]) : '';
                if (empty($timeOnly) || $timeOnly === '00:00:00' || $timeOnly === '00:00') {
                    if (!empty($t->created_at)) {
                        $timeOnly = Carbon::parse($t->created_at)->setTimezone('Asia/Kolkata')->format('H:i:s');
                    } else {
                        $timeOnly = '00:00:00';
                    }
                }

                try {
                    $cObj = Carbon::parse($dateOnly . ' ' . $timeOnly);
                    $entryDtFormatted = $cObj->format('d-m-Y h:i A');
                    $actionTimeStr = $cObj->toDateTimeString();
                } catch (\Exception $e) {
                    $cObj = Carbon::parse($t->created_at)->setTimezone('Asia/Kolkata');
                    $entryDtFormatted = $cObj->format('d-m-Y h:i A');
                    $actionTimeStr = $cObj->toDateTimeString();
                }
            } else {
                $cObj = Carbon::parse($t->created_at)->setTimezone('Asia/Kolkata');
                $entryDtFormatted = $cObj->format('d-m-Y h:i A');
                $actionTimeStr = $cObj->toDateTimeString();
            }

            // Ensure ROOM ADVANCE taken at check-in time has action_time slightly after CHECK IN
            $pTypeCheck = strtoupper($t->payment_type ?? '');
            $aTypeCheck = strtoupper($t->adv_type ?? '');
            if (in_array($pTypeCheck, ['ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE', 'CHECK IN ADVANCE']) || in_array($aTypeCheck, ['ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE', 'CHECK IN ADVANCE'])) {
                if (!empty($t->reservation_id)) {
                    $ciTime = \App\Models\CheckIn::where('reservation_id', $t->reservation_id)->value('created_at');
                    if ($ciTime) {
                        $ciCarbon = Carbon::parse($ciTime)->setTimezone('Asia/Kolkata');
                        // Only align an advance saved together with the check-in (within a minute)
                        // only when saved together with the check-in; an advance moved to another time keeps it
                        if (abs($cObj->diffInSeconds($ciCarbon)) <= 60) {
                            $cObj = (clone $ciCarbon)->addSeconds(2);
                            $entryDtFormatted = $cObj->format('d-m-Y h:i A');
                            $actionTimeStr = $cObj->toDateTimeString();
                        }
                    }
                }
            } elseif (str_contains($pTypeCheck, 'EARLY') || str_contains($aTypeCheck, 'EARLY')) {
                $ciTime = null;
                if (!empty($t->reservation_id)) $ciTime = \App\Models\CheckIn::where('reservation_id', $t->reservation_id)->value('created_at');
                if (!$ciTime && !empty($t->booking_id)) $ciTime = \App\Models\CheckIn::where('booking_id', $t->booking_id)->value('created_at');
                if (!$ciTime && !empty($t->room_number)) $ciTime = \App\Models\CheckIn::where('room_number', (string)$t->room_number)->latest('id')->value('created_at');
                if ($ciTime) {
                    $ciCarbon = Carbon::parse($ciTime)->setTimezone('Asia/Kolkata');
                    if (abs($cObj->diffInSeconds($ciCarbon)) <= 300) {
                        $cObj = $ciCarbon;
                        $entryDtFormatted = $cObj->format('d-m-Y h:i A');
                        $actionTimeStr = $cObj->toDateTimeString();
                    }
                }
            }

            $hasOtherPayMode = ((float)($t->cash ?? 0) > 0) 
                            || ((float)($t->upi ?? 0) > 0) 
                            || ((float)($t->card ?? 0) > 0) 
                            || ((float)($t->cheque ?? 0) > 0) 
                            || ((float)($t->credit ?? 0) > 0);

            $payModeUpper = strtoupper(trim((string)($t->old_pay_mode ?: $t->adv_type ?: $t->payment_type ?: '')));
            $isBankMode = !$hasOtherPayMode && (in_array($payModeUpper, ['BANK', 'ONLINE']) || str_contains($payModeUpper, 'BANK'));
            $txBankAmt = 0;
            if ($isBankMode) {
                $txBankAmt = (float)($t->old_amount > 0 ? $t->old_amount : 0);
            }

            $rawGuest = $this->stayGuestName($t->guest_name ?? '', $t->check_in_guest_name ?? '', $t->reservation_id);
            $fmt = $this->formatGuestNameAndDetails($rawGuest, $entryDetailStr, '', $pType);

            $isAuditTx = in_array(strtoupper($fmt['entry_details']), ['GUEST (COMPANY NAME)', 'GUEST (GST NO)', 'BREAKFAST (TODAY)', 'BREAKFAST(TODAY)', 'CHECKOUT (TIME UPDATE)', 'CHECKOUT (TTIME UPDATE)', 'CHECKOUTTIME(UPDATE)', 'CH-OUT (TIME UPDATE)', 'CH-OUT(TIME UPDATE)', 'CHECK IN (EDIT)', 'CHECKIN (EDIT)', 'CHECK-IN (EDIT)', 'CHECK IN EDIT', 'CHECK IN (NAME EDIT)', 'CHECKIN (NAME EDIT)', 'CHECK-IN (NAME EDIT)', 'CHECK IN NAME EDIT', 'CHECK IN (PHONE EDIT)', 'CHECKIN (PHONE EDIT)', 'CHECK-IN (PHONE EDIT)', 'CHECK IN PHONE EDIT', 'CHECK IN (TARIFF)', 'CHECK IN UPDATE', 'CHECK IN (COMPANY CREDIT)', 'CHECKIN (COMPANY CREDIT)', 'CHECK-IN (COMPANY CREDIT)', 'PRINT BILL YES', 'PRINT BILL NO', 'CONTINUE', 'CHECK OUT (ROLL BACK)', 'ROLLBACK CHECKOUT', 'CH-IN (REMOVE)', 'CHECK IN REMOVE'])
                // whole word: "CREDIT" (e.g. CREDIT CLEARANCE) contains "EDIT" but is not an edit
                || preg_match('/\bEDIT\b/', strtoupper($fmt['entry_details']))
                || str_contains(strtoupper($fmt['entry_details']), 'GUEST')
                || str_contains(strtoupper($fmt['entry_details']), 'BREAKFAST')
                || str_contains(strtoupper($fmt['entry_details']), 'TIME UPDATE')
                || str_contains(strtoupper($fmt['entry_details']), 'CHECKOUTTIME')
                || str_contains(strtoupper($fmt['entry_details']), 'ROLLBACK')
                || str_contains(strtoupper($fmt['entry_details']), 'CHECK IN CONTINUE')
                || str_contains(strtoupper($fmt['entry_details']), 'PRINT BILL')
                || str_contains(strtoupper($fmt['entry_details']), 'REMOVE');
            $txCash = $isAuditTx ? 0 : (float)($t->cash ?? 0);
            $txUpi = $isAuditTx ? 0 : (float)($t->upi ?? 0);
            $txCard = $isAuditTx ? 0 : (float)($t->card ?? 0);
            $txBank = $isAuditTx ? 0 : $txBankAmt;
            $txCheque = $isAuditTx ? 0 : (float)($t->cheque ?? 0);

            $txPaidThisTx = (float)($txCash + $txUpi + $txCard + $txBank + $txCheque);

            $entryDetailUpper = strtoupper($fmt['entry_details']);
            if (str_contains($entryDetailUpper, 'EARLY CHECK') || str_contains(strtoupper($entryDetailStr), 'EARLY CHECK')) {
                $hasGasEarly = false;
                $roomNum = (string)($t->room_number ?? '');
                if (!empty($t->booking_id) || !empty($t->reservation_id) || !empty($roomNum)) {
                    $hasGasEarly = \App\Models\GuestAdditionalService::where(function($q) use ($t, $roomNum) {
                        // guest_additional_services has no booking_id; resolve it via check_ins
                        $q->whereRaw('1 = 0');
                        if (!empty($t->booking_id)) $q->orWhereIn('check_in_id', \App\Models\CheckIn::where('booking_id', $t->booking_id)->select('id'));
                        if (!empty($t->reservation_id)) $q->orWhere('reservation_id', $t->reservation_id);
                        if (!empty($roomNum)) $q->orWhere('room_number', $roomNum);
                    })->whereRaw("UPPER(service_name) LIKE '%EARLY CHECK%'")->exists();
                }
                if ($hasGasEarly || $txPaidThisTx <= 0) {
                    continue;
                }
            }

            $isExtraTx = str_contains($entryDetailUpper, 'EXTRA') || str_contains($pTypeCheck, 'EXTRA') || str_contains($aTypeCheck, 'EXTRA');

            $isTxCredit = ((float)($t->credit ?? 0) > 0) || strtoupper($t->old_pay_mode ?? '') === 'CREDIT' || strtoupper($t->pay_mode ?? '') === 'CREDIT' || strtoupper($fmt['entry_details']) === 'CHECK IN (CREDIT)' || strtoupper($entryDetailStr) === 'CHECK IN (CREDIT)';
            if (!$isTxCredit && $txPaidThisTx <= 0 && !$isExtraTx) {
                $ciCheck = null;
                if ($t->reservation_id) {
                    $ciCheck = \App\Models\CheckIn::where('reservation_id', $t->reservation_id)->first();
                } elseif ($t->booking_id) {
                    $ciCheck = \App\Models\CheckIn::where('booking_id', $t->booking_id)->first();
                } elseif ($t->room_number) {
                    $ciCheck = \App\Models\CheckIn::where('room_number', $t->room_number)->latest('id')->first();
                }
                if ($ciCheck) {
                    $isTxCredit = (bool)($ciCheck->is_credit) || strtoupper($ciCheck->pay_mode ?? '') === 'CREDIT' || ((float)($ciCheck->credit ?? 0)) > 0;
                }
            }
            $isCkoTx = in_array(strtoupper(trim($fmt['entry_details'])), ['CHECK OUT', 'CHECKOUT', 'CHECKOUT PAY', 'LATE CHECKOUT', 'CHECKOUT (DAY AFTER)']);
            $txCredit = ($isTxCredit && $isCkoTx) ? (float)($t->credit > 0 ? $t->credit : ($t->old_amount > 0 ? $t->old_amount : $gross)) : 0;

            $noOfNights = 1;
            $txAdvAmt = 0;
            $ciObj = null;
            $resObj = null;
            $cumAdvAmt = 0;
            if (!$isExtraTx && !$isAuditTx) {
                if (!empty($t->reservation_id)) {
                    $ciObj = \App\Models\CheckIn::where('reservation_id', $t->reservation_id)->first();
                    if ($ciObj) {
                        $noOfNights = $ciObj->no_of_nights ?: 1;
                        $cumAdvAmt = $ciObj->advance_amt ?: 0;
                    } else {
                        $resObj = \App\Models\Reservation::find($t->reservation_id);
                        if ($resObj) {
                            $noOfNights = $resObj->no_of_nights ?: 1;
                            $cumAdvAmt = $resObj->advance_amt ?: 0;
                        }
                    }
                } elseif (!empty($t->booking_id)) {
                    $ciObj = \App\Models\CheckIn::where('booking_id', $t->booking_id)->first();
                    if ($ciObj) {
                        $noOfNights = $ciObj->no_of_nights ?: 1;
                        $cumAdvAmt = $ciObj->advance_amt ?: 0;
                    } else {
                        $resObj = \App\Models\Reservation::where('booking_id', $t->booking_id)->first();
                        if ($resObj) {
                            $noOfNights = $resObj->no_of_nights ?: 1;
                            $cumAdvAmt = $resObj->advance_amt ?: 0;
                        }
                    }
                } elseif (!empty($t->room_number)) {
                    $ciObj = \App\Models\CheckIn::where('room_number', $t->room_number)->latest('id')->first();
                    if ($ciObj) {
                        $noOfNights = $ciObj->no_of_nights ?: 1;
                        $cumAdvAmt = $ciObj->advance_amt ?: 0;
                    } else {
                        $resObj = \App\Models\Reservation::where('room_number', $t->room_number)->latest('id')->first();
                    }
                }
            }

            $isAdvTx = str_contains($entryDetailUpper, 'ADVANCE') || str_contains($pTypeCheck, 'ADVANCE') || str_contains($aTypeCheck, 'ADVANCE');
            if ($isAdvTx || ($t->total_gross <= 0 && !$isExtraTx && !$isAuditTx && $pType !== 'REFUND' && $aType !== 'REFUND')) {
                if ($ciObj && (float)($ciObj->total_gross ?? 0) > 0) {
                    $gross = (float)$ciObj->total_gross;
                } elseif ($resObj && (float)($resObj->total_gross_amt ?? 0) > 0) {
                    $gross = (float)$resObj->total_gross_amt;
                }
            }

            if ($isAuditTx) {
                $txAdvAmt = 0;
            } elseif ($isExtraTx) {
                $txAdvAmt = $txPaidThisTx > 0 ? $txPaidThisTx : (float)($t->advance_amt ?? 0);
            } elseif ($isAdvTx) {
                $txAdvAmt = (float)($t->old_amount > 0 ? $t->old_amount : ($txPaidThisTx > 0 ? $txPaidThisTx : ($t->advance_amount ?? 0)));
            } else {
                $txAdvAmt = $cumAdvAmt;
            }

            $isCheckInTx = in_array(strtoupper(trim($fmt['entry_details'])), ['CHECK IN', 'CHECKIN', 'CHECK-IN', 'CHECK IN (DAY BEFORE)']);

            if ($isCheckInTx) {
                $totAdvForBooking = (float)\App\Models\DayAmountTransaction::where(function($query) use ($t) {
                    $hasRef = false;
                    if (!empty($t->booking_id)) { $query->orWhere('booking_id', $t->booking_id); $hasRef = true; }
                    if (!empty($t->reservation_id)) { $query->orWhere('reservation_id', $t->reservation_id); $hasRef = true; }
                    if (!$hasRef) { $query->whereRaw('1 = 0'); }
                })->where(function($q) {
                    $q->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), ['CHECKIN ADVANCE', 'ADVANCE', 'ROOM ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'RESERVATION', 'ADV'])
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw('UPPER(adv_type)'), ['CHECKIN ADVANCE', 'ADVANCE', 'ROOM ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'RESERVATION', 'ADV']);
                })->sum('old_amount');

                if ($totAdvForBooking <= 0 && !empty($t->reservation_id)) {
                    $resObj = \App\Models\Reservation::find($t->reservation_id);
                    if ($resObj && (float)($resObj->advance_amt ?? 0) > 0) {
                        $totAdvForBooking = (float)$resObj->advance_amt;
                    }
                }

                $txPaidAmt = $totAdvForBooking;
                $reportAdvAmt = 0;
                $txPayMode = '';
                $txCalcBalance = max(0, $gross - $totAdvForBooking);
            } elseif ($isAdvTx) {
                $txPaidAmt = (float)($t->old_amount > 0 ? $t->old_amount : ($txPaidThisTx > 0 ? $txPaidThisTx : ($t->advance_amount ?? 0)));
                $reportAdvAmt = $txPaidAmt;
                $txPayMode = !empty($t->old_pay_mode) ? strtoupper($t->old_pay_mode) : (!empty($t->pay_mode) ? strtoupper($t->pay_mode) : (!empty($t->adv_type) ? strtoupper($t->adv_type) : 'CASH'));
                if (in_array($txPayMode, ['ROOM ADVANCE', 'RESERVATION ADVANCE', 'ADVANCE', 'RESERVATION'])) {
                    $txPayMode = str_contains(strtoupper($t->adv_type ?? ''), 'UPI') ? 'UPI' : 'CASH';
                }
                $txCalcBalance = 0;
            } else {
                $txPaidAmt = (float)($txPaidThisTx > 0 ? $txPaidThisTx : ($t->old_amount ?? 0));
                $reportAdvAmt = 0;
                $txPayMode = !empty($t->old_pay_mode) ? strtoupper($t->old_pay_mode) : (!empty($t->pay_mode) ? strtoupper($t->pay_mode) : '');
                $txCalcBalance = max(0, $gross - $cumAdvAmt);
            }

            // Credit Clearance: money received for a credit stay. Its gross is the amount cleared for THIS
            // room (the booking-id lookup above can pick another room of the same booking) and nothing is pending.
            // The amount shows in the Advance column (not Payment), like a Room Advance receipt
            if (in_array($pType, ['CREDIT CLEARANCE']) || in_array($aType, ['CREDIT CLEARANCE'])) {
                $clearedAmt = $txPaidThisTx > 0 ? $txPaidThisTx : (float) ($t->old_amount ?? 0);
                $gross = $clearedAmt;
                $txPaidAmt = 0;
                $txCalcBalance = 0;
                $reportAdvAmt = $clearedAmt;
            }

            // Service settlement (e.g. "BREAKFAST (SETTLEMENT)"): the row itself carries no money; show the
            // settled service's amount paid and its pay mode (as User Shift does). Display only: the totals
            // come from the cash / upi columns, which stay 0 here, so nothing is counted twice
            $settleUpper = $pType !== '' ? $pType : $aType;
            $settleDisplay = null;
            if (str_contains($settleUpper, '(SETTLEMENT)') && $txPaidThisTx <= 0) {
                $baseName = trim(str_replace('(SETTLEMENT)', '', $settleUpper));
                $srvQ = \App\Models\GuestAdditionalService::query()
                    ->where(function ($q) use ($t) {
                        $q->whereRaw('1 = 0');
                        if (!empty($t->reservation_id)) $q->orWhere('reservation_id', $t->reservation_id);
                    })
                    ->when(!empty($t->room_number), fn ($q) => $q->where('room_number', (string) $t->room_number))
                    ->where('created_at', '<=', $t->created_at)
                    ->where('present_paid', '>', 0);
                if ($baseName === 'EARLY CHECKIN') {
                    $srvQ->whereRaw("UPPER(service_name) LIKE '%EARLY CHECK%'");
                } else {
                    $srvQ->whereRaw('UPPER(service_name) = ?', [$baseName]);
                }
                $settledSrv = $baseName !== '' ? $srvQ->latest('id')->first() : null;
                if ($settledSrv) {
                    $settleDisplay = [
                        'amt' => (float) $settledSrv->present_paid,
                        'mode' => strtoupper((string) ($settledSrv->payment_mode ?: 'CASH')),
                    ];
                }
            }

            // Refund rows: show the refund mode, e.g. "Refund (Cash)" / "Refund (UPI)".
            // RefundReportController stores the mode in `bank`; fall back to the VOC receipt number.
            if ($pType === 'REFUND' || $aType === 'REFUND') {
                $refundMode = strtoupper(trim((string)($t->bank ?: $t->old_pay_mode ?: '')));
                if (!in_array($refundMode, ['CASH', 'UPI', 'CARD', 'BANK', 'CHEQUE', 'ONLINE'])
                    && preg_match('/^VOC-\d+-([A-Z]+)/i', (string)($t->receipt_no ?? ''), $rm)) {
                    $refundMode = strtoupper($rm[1]);
                }
                $refundMode = $refundMode ?: 'CASH';
                $fmt['entry_details'] = 'Refund (' . ($refundMode === 'UPI' ? 'UPI' : ucfirst(strtolower($refundMode))) . ')';
                $txPayMode = $refundMode;
            }

            // Tariff(change) is an audit entry of a rate edit, not a payment: no payment / balance / mode,
            // otherwise every edit repeats the stay balance and inflates the BALANCE total
            $entryUpperForMode = strtoupper($fmt['entry_details']);
            // Check In Update / checkout time update are edit audits: no payment, no balance
            // (the stored amount is the gross, not a pending balance)
            if (str_contains($entryUpperForMode, 'CHECK IN UPDATE') || str_contains($entryUpperForMode, 'CHECKIN UPDATE')
                || str_contains($entryUpperForMode, 'CHECK IN CONTINUE')
                || str_contains($entryUpperForMode, 'TIME UPDATE') || str_contains($entryUpperForMode, 'CHECKOUTTIME')) {
                $txPaidAmt = 0;
                $txCalcBalance = 0;
            }
            // Edit / time-update / rollback audits (incl. Check In (Edit), Reservation (Edit)) never carry money:
            // the stored amount is the stay gross or the old credit, not a payment or pending balance
            if (str_contains(str_replace(' ', '', $entryUpperForMode), 'TARIFF(CHANGE)') || str_contains($entryUpperForMode, 'ROLL BACK')
                || str_contains($entryUpperForMode, 'PRICE APPROVAL') || $isAuditTx) {
                $txPayMode = '';
                $txPaidAmt = 0;
                $txCalcBalance = 0;
                $reportAdvAmt = 0;
                $txCredit = 0;
            }

            // Check In (Credit) / (Company Credit): nothing is paid, credit is not a pay mode,
            // and the balance has moved to credit so nothing is pending anymore
            if ((str_contains($entryUpperForMode, 'CHECK IN') || str_contains($entryUpperForMode, 'CHECKIN') || str_contains($entryUpperForMode, 'CHECK-IN'))
                && str_contains($entryUpperForMode, 'CREDIT')) {
                $txPayMode = '';
                $txPaidAmt = 0;
                $txCalcBalance = 0;
            }

            // Settled service row: show its paid amount / pay mode (applied after the audit reset above,
            // which clears BREAKFAST rows)
            if ($settleDisplay) {
                $gross = $settleDisplay['amt'];
                $reportAdvAmt = $settleDisplay['amt'];
                $txPaidAmt = 0;
                $txCalcBalance = 0;
                $txCredit = 0;
                $txPayMode = $settleDisplay['mode'];
            }

            $displayGuestName = $this->cleanGuestNameForDisplay($fmt['guest_name'], $fmt['entry_details'], $roomNoVal, $actionTimeStr, $t->reservation_id);

            $items->push([
                'id' => 'TX-' . $t->id,
                'room_shift' => $roomShift,
                'room_shhft' => $roomShift,
                'room_no' => $roomNoVal,
                'room_number' => $roomNoVal,
                'guest_name' => $displayGuestName,
                'phone_no' => (string)$phoneNo,
                'phone_number' => (string)$phoneNo,
                'guest_phone_no' => (string)$phoneNo,
                'company_name' => $t->company_name ?? '',
                'booking_id' => $this->resolveBookingId($t->booking_id ?? null, null, $t->reservation_id ?? null, $t->room_number ?? null, $t->guest_name ?? $t->check_in_guest_name ?? null, $t->phone_number ?? $t->guest_phone_no ?? null),
                'entry_details' => $fmt['entry_details'],
                'entrey_details' => $fmt['entry_details'],
                'no_of_nights' => (int)($noOfNights ?: 1),
                'nights' => (int)($noOfNights ?: 1),
                'gross_amt' => number_format($gross, 2, '.', ''),
                'gross_amount' => number_format($gross, 2, '.', ''),
                'payment' => number_format($txPaidAmt, 2, '.', ''),
                'payment_amt' => number_format($txPaidAmt, 2, '.', ''),
                'advance_amt' => number_format($reportAdvAmt, 2, '.', ''),
                'advance' => number_format($reportAdvAmt, 2, '.', ''),
                'total_adv' => number_format($reportAdvAmt, 2, '.', ''),
                'pay_mode' => $txPayMode,
                'payment_mode' => $txPayMode,
                'balance_amt' => number_format((float)$txCalcBalance, 2, '.', ''),
                'balance' => number_format((float)$txCalcBalance, 2, '.', ''),
                'cash' => number_format($txCash, 2, '.', ''),
                'upi' => number_format($txUpi, 2, '.', ''),
                'card' => number_format($txCard, 2, '.', ''),
                'bank' => number_format($txBank, 2, '.', ''),
                'cheque' => number_format($txCheque, 2, '.', ''),
                'credit' => number_format($txCredit, 2, '.', ''),
                'refund' => number_format((float)($t->refund ?? 0), 2, '.', ''),
                'user_name' => $uName,
                'entry_date_time' => $entryDtFormatted,
                'entrey_date_time' => $entryDtFormatted,
                'action_time' => $actionTimeStr,
            ]);
        }

        // 2. Created CheckIns
        $createdCheckInsQuery = CheckIn::query();
        if ($search) {
            $createdCheckInsQuery->where(function($q) use ($search, $cleanSearch) {
                $q->where('booking_id', 'LIKE', '%' . $search . '%')
                  ->orWhere('booking_guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('check_in_guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('guest_phone_no', 'LIKE', '%' . $search . '%')
                  ->orWhere('booking_phone_no', 'LIKE', '%' . $search . '%')
                  ->orWhere('room_number', 'LIKE', '%' . $search . '%')
                  ->orWhere('company_name', 'LIKE', '%' . $search . '%');
                if (!empty($cleanSearch)) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(booking_id), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%'])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(guest_phone_no), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%']);
                }
            });
        } else {
            $createdCheckInsQuery->whereBetween('created_at', [$startDateTime, $endDateTime]);
        }
        $createdCheckIns = $createdCheckInsQuery->get();

        foreach ($createdCheckIns as $ci) {
            $uName = $this->sanitizeUserName($ci->tariff_by ?: $ci->user_name, $ci->id, $ci->reservation_id, $ci->room_number);
            if ($targetUser && strtoupper($uName) !== strtoupper($targetUser)) {
                continue;
            }

            $gross = (float)$ci->total_gross;
            $advAmt = (float)($ci->advance_amt ?? 0);
            // check_ins.advance_amt keeps growing (room advance / checkout pay), so show only what was
            // paid up to check-in time (reservation + check-in advances), like User Shift.
            if (!empty($ci->reservation_id)) {
                // Use the advance transactions (the rows this report shows, whose times can be edited)
                // rather than the advances table copy, which keeps the original time
                $advTxBase = DayAmountTransaction::where('reservation_id', $ci->reservation_id)
                    ->where(function ($q) {
                        $q->whereRaw("UPPER(COALESCE(payment_type, '')) LIKE '%ADVANCE%'")
                          ->orWhereRaw("UPPER(COALESCE(payment_type, '')) LIKE 'RESERVATION ADV%'");
                    })
                    ->whereRaw("UPPER(COALESCE(payment_type, '')) NOT LIKE '%CHECKOUT%'");
                if ((clone $advTxBase)->exists()) {
                    // the report shows a transaction at its date+time (editable), so compare on that
                    $advAmt = (float)(clone $advTxBase)
                        ->whereRaw('COALESCE(TIMESTAMP(`date`, `time`), created_at) <= ?', [Carbon::parse($ci->created_at)->addSeconds(300)->format('Y-m-d H:i:s')])
                        ->sum('old_amount'); // 0 when all advances came after check-in
                } elseif (\App\Models\Advance::where('reservation_id', $ci->reservation_id)->exists()) {
                    $advAmt = (float)\App\Models\Advance::where('reservation_id', $ci->reservation_id)
                        ->where('created_at', '<=', Carbon::parse($ci->created_at)->addSeconds(300))
                        ->whereRaw("UPPER(COALESCE(advance_type, '')) NOT LIKE '%CHECKOUT%'")
                        ->sum('advance_amount');
                }
            }
            if ($advAmt <= 0 && !empty($ci->reservation_id) && !\App\Models\Advance::where('reservation_id', $ci->reservation_id)->exists()) {
                $resForAdv = \App\Models\Reservation::find($ci->reservation_id);
                if ($resForAdv && (float)($resForAdv->advance_amt ?? 0) > 0) {
                    $advAmt = (float)$resForAdv->advance_amt;
                } else {
                    $advSum = (float)\App\Models\Advance::where('reservation_id', $ci->reservation_id)->sum('advance_amount');
                    if ($advSum > 0) {
                        $advAmt = $advSum;
                    }
                }
            }
            $payMode = strtoupper($ci->pay_mode ?? '');

            $isCredit = (bool)($ci->is_credit) || $payMode === 'CREDIT' || ((float)($ci->credit ?? 0)) > 0;

            // check_ins.pay_mode is overwritten at checkout (CASH/CLEAR), so show the mode of the
            // advance actually taken at check-in time; blank when nothing was paid at check-in.
            $ciPayMode = '';
            if (!empty($ci->reservation_id)) {
                $ciCreated = Carbon::parse($ci->created_at);
                $ciAdvTx = DayAmountTransaction::where('reservation_id', $ci->reservation_id)
                    ->where(function ($q) {
                        $q->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), ['CHECKIN ADVANCE', 'CHECK IN ADVANCE'])
                          ->orWhereIn(\Illuminate\Support\Facades\DB::raw('UPPER(adv_type)'), ['CHECKIN ADVANCE', 'CHECK IN ADVANCE']);
                    })
                    ->whereBetween('created_at', [(clone $ciCreated)->subSeconds(300), (clone $ciCreated)->addSeconds(300)])
                    ->oldest('id')
                    ->first();
                if ($ciAdvTx) {
                    $ciPayMode = strtoupper((string)($ciAdvTx->old_pay_mode ?? ''));
                }
            }

            // Money is counted on the separate advance/checkout rows; keep this row out of the totals.
            $cash = 0;
            $upi = 0;
            $card = 0;
            $bank = 0;
            $cheque = 0;
            $credit = 0;
            $phoneNo = $ci->guest_phone_no ?? $ci->booking_phone_no ?? '';

            $isDayBefore = false;
            $createdDateStr = Carbon::parse($ci->created_at)->setTimezone('Asia/Kolkata')->format('Y-m-d');
            $scheduledCheckInDate = null;
            if (!empty($ci->reservation_id)) {
                $res = \App\Models\Reservation::find($ci->reservation_id);
                if ($res && !empty($res->check_in_date)) {
                    $scheduledCheckInDate = Carbon::parse($res->check_in_date)->format('Y-m-d');
                }
            }
            if (!$scheduledCheckInDate && !empty($ci->check_in_date)) {
                $scheduledCheckInDate = Carbon::parse($ci->check_in_date)->format('Y-m-d');
            }
            $ciGuestUpper = strtoupper(($ci->check_in_guest_name ?? '') . ' ' . ($ci->remarks ?? ''));

            if (($scheduledCheckInDate && $scheduledCheckInDate < $createdDateStr) || str_contains($ciGuestUpper, 'DAY BEFORE') || str_contains($ciGuestUpper, 'DAYBEFORE')) {
                $isDayBefore = true;
            }

            $isCreditCompany = !empty($ci->credit_company);
            $baseStatus = 'Check In';
            $ciEntryDetailStr = $isDayBefore ? "{$baseStatus} (Day Before)" : $baseStatus;
            if ((bool)($ci->low_price_approved ?? false)) {
                $ciEntryDetailStr = "{$baseStatus} (Low Price)";
            }
            $rawGuest = $this->stayGuestName($ci->booking_guest_name ?? $ci->guest_name ?? '', $ci->check_in_guest_name ?? '', $ci->reservation_id);
            $fmt = $this->formatGuestNameAndDetails($rawGuest, $ciEntryDetailStr, $ci->remarks ?? '');
            $hasCiTx = false;
            if (!empty($ci->reservation_id)) {
                $hasCiTx = DayAmountTransaction::where('reservation_id', $ci->reservation_id)->exists();
            }
            if (!$hasCiTx && !empty($ci->booking_id)) {
                $hasCiTx = DayAmountTransaction::where('booking_id', $ci->booking_id)->exists();
            }
            // Balance = what is still pending NOW (later room advances / checkout counted), not at check-in time
            $isCiClosed = in_array(strtoupper((string)$ci->status), ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED']);
            $ciBalanceAmt = ($isCredit || $isCiClosed) ? 0 : max(0, (float)$ci->balance_amt);

            $displayGuestName = $this->cleanGuestNameForDisplay($fmt['guest_name'], $fmt['entry_details'], $ci->room_number, $ci->created_at, $ci->reservation_id);

            $items->push([
                'id' => 'CI-' . $ci->id,
                'room_shift' => '',
                'room_shhft' => '',
                'room_no' => (string)$ci->room_number,
                'room_number' => (string)$ci->room_number,
                'guest_name' => $displayGuestName,
                'phone_no' => (string)$phoneNo,
                'phone_number' => (string)$phoneNo,
                'guest_phone_no' => (string)$phoneNo,
                'company_name' => $ci->company_name ?? '',
                'booking_id' => $this->resolveBookingId($ci->booking_id ?? null, $ci->id, $ci->reservation_id, $ci->room_number, $ci->check_in_guest_name, $ci->guest_phone_no),
                'entry_details' => $fmt['entry_details'],
                'entrey_details' => $fmt['entry_details'],
                'no_of_nights' => (int)($ci->no_of_nights ?: 1),
                'nights' => (int)($ci->no_of_nights ?: 1),
                'gross_amt' => number_format($gross, 2, '.', ''),
                'gross_amount' => number_format($gross, 2, '.', ''),
                'payment' => number_format($isCredit ? 0 : $advAmt, 2, '.', ''),
                'payment_amt' => number_format($isCredit ? 0 : $advAmt, 2, '.', ''),
                'advance_amt' => number_format($advAmt, 2, '.', ''),
                'advance' => number_format($advAmt, 2, '.', ''),
                'total_adv' => number_format($advAmt, 2, '.', ''),
                'pay_mode' => ($isCredit || $ciPayMode === 'CREDIT') ? '' : $ciPayMode,
                'payment_mode' => ($isCredit || $ciPayMode === 'CREDIT') ? '' : $ciPayMode,
                'balance_amt' => number_format($ciBalanceAmt, 2, '.', ''),
                'balance' => number_format($ciBalanceAmt, 2, '.', ''),
                'cash' => number_format($cash, 2, '.', ''),
                'upi' => number_format($upi, 2, '.', ''),
                'card' => number_format($card, 2, '.', ''),
                'bank' => number_format($bank, 2, '.', ''),
                'cheque' => number_format($cheque, 2, '.', ''),
                'credit' => number_format($credit, 2, '.', ''),
                'refund' => '0.00',
                'user_name' => $uName,
                'entry_date_time' => Carbon::parse($ci->created_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'entrey_date_time' => Carbon::parse($ci->created_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'action_time' => Carbon::parse($ci->created_at)->setTimezone('Asia/Kolkata')->toDateTimeString(),
            ]);
        }

        // 3. Checked-Out CheckIns
        $checkedOutsQuery = CheckIn::whereIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT']);
        if ($search) {
            $checkedOutsQuery->where(function($q) use ($search, $cleanSearch) {
                $q->where('booking_id', 'LIKE', '%' . $search . '%')
                  ->orWhere('booking_guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('check_in_guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('guest_phone_no', 'LIKE', '%' . $search . '%')
                  ->orWhere('booking_phone_no', 'LIKE', '%' . $search . '%')
                  ->orWhere('room_number', 'LIKE', '%' . $search . '%')
                  ->orWhere('company_name', 'LIKE', '%' . $search . '%');
                if (!empty($cleanSearch)) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(booking_id), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%'])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(guest_phone_no), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%']);
                }
            });
        } else {
            $checkedOutsQuery->whereBetween('updated_at', [$startDateTime, $endDateTime]);
        }
        $checkedOuts = $checkedOutsQuery->get();

        foreach ($checkedOuts as $co) {
            $ckoTx = DayAmountTransaction::where('reservation_id', $co->reservation_id)
                ->whereIn('payment_type', ['CHECKOUT PAY', 'CHECKOUT', 'LATE CHECKOUT', 'Late Checkout', 'CHECK OUT (EARLY)', 'CHECKOUT (EARLY)', 'Check Out (Early)'])
                ->latest()
                ->first();

            $uName = $this->sanitizeUserName(($ckoTx && $ckoTx->user_name) ? $ckoTx->user_name : $co->tariff_by, $co->id, $co->reservation_id, $co->room_number);
            if ($targetUser && strtoupper($uName) !== strtoupper($targetUser)) {
                continue;
            }

            $gross = (float)($co->total_gross > 0 ? $co->total_gross : ($co->total_charges ?? 0));
            // A credit flag alone is not credit: when the advances already cover the gross (e.g. checked in on
            // credit, then paid fully by UPI) nothing is due, so the checkout is not a CREDIT checkout
            $ckoDue = (float)($co->credit ?? 0) > 0
                ? (float)$co->credit
                : max(0, round($gross - (float)($co->advance_amt ?? 0), 2));
            $isCredit = ($co->is_credit || strtoupper($co->pay_mode ?? '') === 'CREDIT' || ($co->credit ?? 0) > 0)
                && $ckoDue > 0.009;

            $cash = 0; $upi = 0; $card = 0; $bank = 0; $cheque = 0; $credit = 0; $ckoPm = '';
            if ($isCredit) {
                $credit = $ckoDue;
            } else {
                if ($ckoTx) {
                    $cash = (float)($ckoTx->cash ?? 0);
                    $upi = (float)($ckoTx->upi ?? 0);
                    $card = (float)($ckoTx->card ?? 0);
                    $ckoPm = strtoupper(trim((string)($ckoTx->old_pay_mode ?: $ckoTx->adv_type ?: $ckoTx->payment_type ?: '')));
                    $isCkoBank = in_array($ckoPm, ['BANK', 'ONLINE']) || str_contains($ckoPm, 'BANK') || str_contains(strtoupper((string)($ckoTx->receipt_no ?? '')), 'BANK');
                    $bank = $isCkoBank ? (float)($ckoTx->old_amount > 0 ? $ckoTx->old_amount : 0) : 0;
                    $cheque = (float)($ckoTx->cheque ?? 0);
                } else {
                    $pm = strtoupper($co->pay_mode ?? '');
                    if ($pm === 'CASH') $cash = $gross;
                    elseif ($pm === 'UPI') $upi = $gross;
                    elseif ($pm === 'CARD') $card = $gross;
                    elseif ($pm === 'CHEQUE') $cheque = $gross;
                    elseif (in_array($pm, ['BANK', 'ONLINE'])) $bank = $gross;
                }
            }
            $phoneNo = $co->guest_phone_no ?? $co->booking_phone_no ?? '';

            $isLateCheckout = false;
            $isEarlyCheckout = false;
            $remarksUpper = strtoupper($co->remarks ?? '');
            $txTypeUpper = $ckoTx ? strtoupper(($ckoTx->payment_type ?? '') . ' ' . ($ckoTx->adv_type ?? '') . ' ' . ($ckoTx->receipt_no ?? '')) : '';
            $guestUpper = strtoupper($co->check_in_guest_name ?? '');
            $combinedStr = strtoupper($guestUpper . ' ' . $remarksUpper . ' ' . $txTypeUpper);

            if (str_contains($combinedStr, 'LATE CHECKOUT') || str_contains($combinedStr, 'LATE CHECK OUT') || str_contains($combinedStr, 'LATE CHECK-OUT') || !empty($co->is_late_checkout)) {
                $isLateCheckout = true;
            }
            if (str_contains($combinedStr, 'EARLY CHECKOUT') || str_contains($combinedStr, 'EARLY CHECK OUT') || str_contains($combinedStr, 'EARLY CHECK-OUT') || !empty($co->is_early_checkout)) {
                $isEarlyCheckout = true;
            }

            $actualCkoDate = Carbon::parse($co->updated_at)->format('Y-m-d');
            $schedCkoDate = null;
            // Use check_in_date + no_of_nights as the primary indicator (not altered during checkout)
            if (!empty($co->check_in_date) && !empty($co->no_of_nights) && (int)$co->no_of_nights > 0) {
                // nights count from the reservation date when it is earlier than the check-in date
                $startForNights = $co instanceof \App\Models\CheckIn ? $co->stayStartDate() : $co->check_in_date;
                $schedCkoDate = Carbon::parse($startForNights)->addDays((int)$co->no_of_nights)->format('Y-m-d');
            } elseif (!empty($co->original_check_out_date)) {
                $candDate = Carbon::parse($co->original_check_out_date)->format('Y-m-d');
                if ($candDate !== $actualCkoDate) {
                    $schedCkoDate = $candDate;
                }
            }

            if ($schedCkoDate && $actualCkoDate < $schedCkoDate) {
                $isEarlyCheckout = true;
            }
            // Check-out time was updated (guest agreed a later time): a Late Checkout, never Early
            if ($co instanceof \App\Models\CheckIn && $co->hasCheckoutTimeUpdate()) {
                $isEarlyCheckout = false;
                $isLateCheckout = true;
            }

            // Day Use / hourly stays (3 / 6 / 12 Hours) are booked as 1 night, so a same-day checkout is not
            // "Early": show the booking type instead, e.g. "Check Out (3 Hours)". Multiple day stays keep
            // Early / Late. check_ins stores the booking type in room_type (the two columns are swapped).
            $stayType = '';
            foreach ([$co->room_type ?? '', $co->booking_type ?? ''] as $typeVal) {
                $typeUpper = strtoupper(trim((string) $typeVal));
                if (str_contains($typeUpper, 'HOUR') || str_contains($typeUpper, 'DAY USE') || str_contains($typeUpper, 'DAYUSE')) {
                    $stayType = ucwords(strtolower(str_replace('DAYUSE', 'DAY USE', $typeUpper)));
                    break;
                }
            }

            $ckoEntryDetailStr = 'Check Out';
            if ($stayType !== '') {
                $ckoEntryDetailStr = 'Check Out (' . $stayType . ')';
            } elseif ($isEarlyCheckout) {
                $ckoEntryDetailStr = 'Check Out (Early)';
            } elseif ($isLateCheckout) {
                $ckoEntryDetailStr = 'Late Checkout';
            }

            $rawGuest = $this->stayGuestName($co->booking_guest_name ?? $co->guest_name ?? '', $co->check_in_guest_name ?? '', $co->reservation_id);
            $fmt = $this->formatGuestNameAndDetails($rawGuest, $ckoEntryDetailStr, $co->remarks ?? '');
            $ckoPaidAmt = (float)($cash + $upi + $card + $bank + $cheque);
            $ckoPayMode = $isCredit ? 'CREDIT' : ($ckoPm ?: strtoupper((string)($co->pay_mode ?? '')));

            $displayGuestName = $this->cleanGuestNameForDisplay($fmt['guest_name'], $fmt['entry_details'], $co->room_number, $co->updated_at, $co->reservation_id);

            $items->push([
                'id' => 'CO-' . $co->id,
                'room_shift' => '',
                'room_shhft' => '',
                'room_no' => (string)$co->room_number,
                'room_number' => (string)$co->room_number,
                'guest_name' => $displayGuestName,
                'phone_no' => (string)$phoneNo,
                'phone_number' => (string)$phoneNo,
                'guest_phone_no' => (string)$phoneNo,
                'company_name' => $co->company_name ?? '',
                'booking_id' => $this->resolveBookingId($co->booking_id ?? null, $co->id, $co->reservation_id, $co->room_number, $co->check_in_guest_name, $co->guest_phone_no),
                'entry_details' => $fmt['entry_details'],
                'entrey_details' => $fmt['entry_details'],
                'no_of_nights' => (int)($co->no_of_nights ?: 1),
                'nights' => (int)($co->no_of_nights ?: 1),
                'gross_amt' => number_format($gross, 2, '.', ''),
                'gross_amount' => number_format($gross, 2, '.', ''),
                // Same as User Shift: Payment = total paid for the stay, Advance = amount collected at checkout
                'payment' => number_format((float)($co->advance_amt ?? 0), 2, '.', ''),
                'payment_amt' => number_format((float)($co->advance_amt ?? 0), 2, '.', ''),
                'advance_amt' => number_format($ckoPaidAmt, 2, '.', ''),
                'advance' => number_format($ckoPaidAmt, 2, '.', ''),
                'total_adv' => number_format($ckoPaidAmt, 2, '.', ''),
                'pay_mode' => $ckoPayMode,
                'payment_mode' => $ckoPayMode,
                // Checked out = settled (paid or moved to credit); stale/rounding leftovers are not a balance
                'balance_amt' => '0.00',
                'balance' => '0.00',
                'cash' => number_format($cash, 2, '.', ''),
                'upi' => number_format($upi, 2, '.', ''),
                'card' => number_format($card, 2, '.', ''),
                'bank' => number_format($bank, 2, '.', ''),
                'cheque' => number_format($cheque, 2, '.', ''),
                'credit' => number_format($credit, 2, '.', ''),
                'refund' => '0.00',
                'user_name' => $uName,
                'entry_date_time' => Carbon::parse($co->updated_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'entrey_date_time' => Carbon::parse($co->updated_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'action_time' => Carbon::parse($co->updated_at)->setTimezone('Asia/Kolkata')->addSecond()->toDateTimeString(),
            ]);
        }

        // 4. RoomShifts
        $roomShifts = \App\Models\RoomShift::whereBetween('created_at', [$startDateTime, $endDateTime])->get();
        foreach ($roomShifts as $rs) {
            $uName = $rs->user_name ?: $rs->tariff_by ?: 'N/A';
            if ($targetUser && strtoupper($uName) !== strtoupper($targetUser)) {
                continue;
            }

            $upperDept = strtoupper($rs->department_name ?? '');
            $upperCat = strtoupper($rs->category ?? '');
            $upperIssue = strtoupper($rs->issue_type ?? '');
            $upperRem = strtoupper($rs->remarks ?? '');
            $isMistakeShift = str_contains($upperDept, 'MISTAKE') || str_contains($upperCat, 'MISTAKE') || str_contains($upperIssue, 'MISTAKE') || str_contains($upperRem, 'MISTAKE');
            $shiftLabel = $isMistakeShift ? 'Mistake Shift' : 'Room Shift';
            $roomShiftStr = (string)($rs->old_room_number ?? '');

            // amounts of the stay, for display only: cash / upi / balance stay 0 so the totals do not count them twice
            $rsStay = !empty($rs->reservation_id)
                ? \App\Models\CheckIn::where('reservation_id', $rs->reservation_id)
                    ->orderByRaw('room_number = ? DESC', [(string) $rs->new_room_number])->latest('id')->first()
                : null;
            $rsGross = (float) ($rsStay->total_gross ?? 0);
            $rsPaid = (float) ($rsStay->advance_amt ?? 0);

            $rawGuest = $this->resolveCombinedGuestName($rs->guest_name ?? '', $rs->check_in_guest_name ?? '', $rs->reservation_id);
            $fmt = $this->formatGuestNameAndDetails($rawGuest, $shiftLabel);
            if ($isMistakeShift) {
                // wrong room corrected (everything of the stay moved to the right room), not a real room shift
                $fmt['entry_details'] = "Mistake Shift ({$rs->old_room_number} -> {$rs->new_room_number})";
            }
            $displayGuestName = $isMistakeShift
                // the same guest, only the room was corrected (not a "OLD GUEST TO NEW GUEST" mistake guest change)
                ? strtoupper(trim((string) $rs->guest_name))
                : $this->cleanGuestNameForDisplay($fmt['guest_name'], $fmt['entry_details'], $rs->new_room_number ?: $rs->old_room_number, $rs->created_at, $rs->reservation_id);

            $items->push([
                'id' => 'RS-' . $rs->id,
                'room_shift' => $roomShiftStr,
                'room_shhft' => $roomShiftStr,
                'room_no' => (string)$rs->new_room_number,
                'room_number' => (string)$rs->new_room_number,
                'guest_name' => $displayGuestName,
                'phone_no' => '',
                'phone_number' => '',
                'guest_phone_no' => '',
                'company_name' => $rs->company_name ?? '',
                // room_shifts has no booking_id: take the stay's booking id via its reservation / check-in
                'booking_id' => $this->resolveBookingId($rs->booking_id ?? null, null, $rs->reservation_id ?? null, $rs->new_room_number ?? null, $rs->guest_name ?? null, null),
                'entry_details' => $fmt['entry_details'],
                'entrey_details' => $fmt['entry_details'],
                'gross_amt' => number_format($rsGross, 2, '.', ''),
                'gross_amount' => number_format($rsGross, 2, '.', ''),
                'payment' => number_format($rsPaid, 2, '.', ''),
                'payment_amt' => number_format($rsPaid, 2, '.', ''),
                'advance_amt' => '0.00',
                'advance' => '0.00',
                'total_adv' => '0.00',
                'pay_mode' => '',
                'payment_mode' => '',
                'balance_amt' => '0.00',
                'balance' => '0.00',
                'cash' => '0.00',
                'upi' => '0.00',
                'card' => '0.00',
                'bank' => '0.00',
                'cheque' => '0.00',
                'credit' => '0.00',
                'refund' => '0.00',
                'user_name' => $uName,
                'entry_date_time' => Carbon::parse($rs->created_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'entrey_date_time' => Carbon::parse($rs->created_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'action_time' => Carbon::parse($rs->created_at)->setTimezone('Asia/Kolkata')->toDateTimeString(),
            ]);
        }

        // 5. Guest Additional Services
        $servicesQuery = GuestAdditionalService::query();
        if ($search) {
            $matchingCiIds = CheckIn::where('booking_id', 'LIKE', '%' . $search . '%')->pluck('id')->toArray();
            $matchingResIds = \App\Models\Reservation::where('booking_id', 'LIKE', '%' . $search . '%')->pluck('id')->toArray();

            $servicesQuery->where(function($q) use ($search, $cleanSearch, $matchingCiIds, $matchingResIds) {
                if (!empty($matchingCiIds)) {
                    $q->orWhereIn('check_in_id', $matchingCiIds);
                }
                if (!empty($matchingResIds)) {
                    $q->orWhereIn('reservation_id', $matchingResIds);
                }
                $q->orWhere('guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('check_in_guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('guest_phone_no', 'LIKE', '%' . $search . '%')
                  ->orWhere('phone_number', 'LIKE', '%' . $search . '%')
                  ->orWhere('room_number', 'LIKE', '%' . $search . '%')
                  ->orWhere('company_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('service_name', 'LIKE', '%' . $search . '%');
                if (!empty($cleanSearch)) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(guest_phone_no), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%'])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(phone_number), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%']);
                }
            });
        } else {
            $servicesQuery->whereBetween('created_at', [$startDateTime, $endDateTime]);
        }
        $services = $servicesQuery->get();

        foreach ($services as $gas) {
            $uName = $this->sanitizeUserName($gas->tariff_by ?: $gas->user_name, $gas->check_in_id, $gas->reservation_id, $gas->room_number);
            if ($targetUser && strtoupper($uName) !== strtoupper($targetUser)) {
                continue;
            }

            // Skip zero payment & zero charges dummy services
            $paid = (float)$gas->present_paid;
            $gross = (float)($gas->total_charges > 0 ? $gas->total_charges : $paid);
            $isSettledEarly = str_contains(strtoupper($gas->service_name ?? ''), 'EARLY CHECK') && strtoupper($gas->payment_status ?? '') === 'SETTLED';
            if ($paid <= 0 && $gross <= 0 && !$isSettledEarly) {
                continue;
            }

            $pm = strtoupper($gas->payment_mode ?? '');

            $effectiveGuest = '';
            if (!empty($gas->check_in_id)) {
                $ciObj = \App\Models\CheckIn::find($gas->check_in_id);
                if ($ciObj && !empty($ciObj->check_in_guest_name)) {
                    $effectiveGuest = $ciObj->check_in_guest_name;
                }
            }
            if (empty($effectiveGuest) && !empty($gas->reservation_id)) {
                $resObj = \App\Models\Reservation::find($gas->reservation_id);
                if ($resObj && !empty($resObj->guest_name)) {
                    $effectiveGuest = $resObj->guest_name;
                }
            }
            if (empty($effectiveGuest)) {
                $effectiveGuest = $gas->check_in_guest_name ?: ($gas->guest_name ?: '');
            }

            $rawGuest = $this->resolveCombinedGuestName($effectiveGuest, '', $gas->reservation_id);
            $srvNameUpper = strtoupper(trim($gas->service_name ?? ''));
            $entryDetailLabel = str_contains($srvNameUpper, 'EARLY CHECK') ? 'Early Checkin' : (in_array($srvNameUpper, ['EXTRA PERSON', 'EXTRA', 'EXTRA_PERSON']) ? 'Extra Person' : ($gas->service_name ?? 'Additional Service'));
            // Settled via ledger: the DAT "(SETTLEMENT)" row is merged into this one, so carry the label here
            if (str_contains($srvNameUpper, 'EARLY CHECK') && strtoupper($gas->payment_status ?? '') === 'SETTLED') {
                $entryDetailLabel = 'Early Checkin (Settlement)';
            }
            $fmt = $this->formatGuestNameAndDetails($rawGuest, $entryDetailLabel, $gas->remarks ?? '');
            // A "Late Check Out" additional service is a charge taken while the guest is still in, not a checkout:
            // shown as "Late Checkout" (a real checkout is "Check Out (Late Time)"); the Check Out filter skips it
            $srvNorm = str_replace(['-', '  '], ' ', $srvNameUpper);
            if (str_contains($srvNorm, 'LATE') && (str_contains($srvNorm, 'CHECK OUT') || str_contains($srvNorm, 'CHECKOUT'))) {
                // settled at checkout: the zero "(SETTLEMENT)" transaction is merged into this row (as User Shift)
                $fmt['entry_details'] = strtoupper($gas->payment_status ?? '') === 'SETTLED' ? 'Late Checkout (Settlement)' : 'Late Checkout';
            }
            $gasAdv = $paid;
            $gasBal = max(0, $gross - $paid);

            $displayGuestName = $this->cleanGuestNameForDisplay($fmt['guest_name'], $fmt['entry_details'], $gas->room_number, $gas->created_at, $gas->reservation_id);

            $gasActionTime = Carbon::parse($gas->created_at)->setTimezone('Asia/Kolkata');
            if (str_contains($srvNameUpper, 'EARLY CHECK') || str_contains(strtoupper($fmt['entry_details']), 'EARLY CHECK')) {
                $ciTime = null;
                if (!empty($gas->check_in_id)) {
                    $ciTime = \App\Models\CheckIn::where('id', $gas->check_in_id)->value('created_at');
                }
                if (!$ciTime && !empty($gas->reservation_id)) {
                    $ciTime = \App\Models\CheckIn::where('reservation_id', $gas->reservation_id)->value('created_at');
                }
                if (!$ciTime && !empty($gas->booking_id)) {
                    $ciTime = \App\Models\CheckIn::where('booking_id', $gas->booking_id)->value('created_at');
                }
                if (!$ciTime && !empty($gas->room_number)) {
                    $ciTime = \App\Models\CheckIn::where('room_number', (string)$gas->room_number)->latest('id')->value('created_at');
                }
                if ($ciTime) {
                    $ciCarbon = Carbon::parse($ciTime)->setTimezone('Asia/Kolkata');
                    if (abs($gasActionTime->diffInSeconds($ciCarbon)) <= 300) {
                        $gasActionTime = $ciCarbon;
                    }
                }
            }

            $items->push([
                'id' => 'GAS-' . $gas->id,
                'room_shift' => '',
                'room_shhft' => '',
                'room_no' => (string)$gas->room_number,
                'room_number' => (string)$gas->room_number,
                'guest_name' => $displayGuestName,
                'phone_no' => (string)($gas->guest_phone_no ?? ''),
                'phone_number' => (string)($gas->guest_phone_no ?? ''),
                'guest_phone_no' => (string)($gas->guest_phone_no ?? ''),
                'company_name' => $gas->company_name ?? '',
                'booking_id' => $this->resolveBookingId($gas->booking_id ?? null, $gas->check_in_id ?? null, $gas->reservation_id ?? null, $gas->room_number ?? null, $gas->guest_name ?? $gas->check_in_guest_name ?? null, $gas->guest_phone_no ?? $gas->phone_number ?? null),
                'entry_details' => $fmt['entry_details'],
                'entrey_details' => $fmt['entry_details'],
                'gross_amt' => number_format($gross, 2, '.', ''),
                'gross_amount' => number_format($gross, 2, '.', ''),
                'payment' => '0.00',
                'payment_amt' => '0.00',
                'advance_amt' => number_format($gasAdv, 2, '.', ''),
                'advance' => number_format($gasAdv, 2, '.', ''),
                'total_adv' => number_format($gasAdv, 2, '.', ''),
                'pay_mode' => $pm,
                'payment_mode' => $pm,
                'balance_amt' => number_format($gasBal, 2, '.', ''),
                'balance' => number_format($gasBal, 2, '.', ''),
                'cash' => number_format($pm === 'CASH' ? $paid : 0, 2, '.', ''),
                'upi' => number_format($pm === 'UPI' ? $paid : 0, 2, '.', ''),
                'card' => number_format($pm === 'CARD' ? $paid : 0, 2, '.', ''),
                'bank' => number_format(in_array($pm, ['BANK', 'ONLINE']) ? $paid : 0, 2, '.', ''),
                'cheque' => number_format($pm === 'CHEQUE' ? $paid : 0, 2, '.', ''),
                'credit' => '0.00',
                'refund' => '0.00',
                'user_name' => $uName,
                'entry_date_time' => $gasActionTime->format('d-m-Y h:i A'),
                'entrey_date_time' => $gasActionTime->format('d-m-Y h:i A'),
                'action_time' => $gasActionTime->toDateTimeString(),
            ]);
        }

        // 6. Reservations (Created, Cancelled, Deleted, or Check-in Date in range)
        if ($search) {
            $createdReservations = \App\Models\Reservation::where(function($q) use ($search, $cleanSearch) {
                $q->where('booking_id', 'LIKE', '%' . $search . '%')
                  ->orWhere('guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('phone_no', 'LIKE', '%' . $search . '%')
                  ->orWhere('room_number', 'LIKE', '%' . $search . '%');
                if (!empty($cleanSearch)) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(booking_id), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%'])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(phone_no), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%']);
                }
            })->get();
            $updatedReservations = collect();
        } else {
            $createdReservations = \App\Models\Reservation::where(function($q) use ($startDateTime, $endDateTime, $fromDate, $toDate) {
                $q->whereBetween('created_at', [$startDateTime, $endDateTime])
                  ->orWhereBetween('check_in_date', [$fromDate, $toDate]);
            })->get();
            $updatedReservations = \App\Models\Reservation::whereBetween('updated_at', [$startDateTime, $endDateTime])
                ->whereRaw('TIMESTAMPDIFF(SECOND, created_at, updated_at) >= 2')
                ->where(function($q) use ($startDateTime, $endDateTime) {
                    $q->where('created_at', '<', $startDateTime)
                      ->orWhere('created_at', '>', $endDateTime);
                })
                ->get();
        }

        // No Show marked in the range (its row is shown on the day it was marked)
        $noShowInRange = $search ? collect() : \App\Models\Reservation::whereBetween('no_show_at', [$startDateTime, $endDateTime])->get();
        $createdResIds = $createdReservations->pluck('id')->flip();

        $allReportReservations = $createdReservations->concat($updatedReservations)->concat($noShowInRange)->unique('id');

        foreach ($allReportReservations as $res) {
            $uName = $res->tariff_by ?: $res->user_name ?: 'N/A';
            $resIsNoShow = in_array(strtoupper(trim($res->status ?? '')), ['NO SHOW', 'NOSHOW']);
            // No Show: the No Show row belongs to the user who marked it, the original booking row to the booking user
            $noShowUser = $resIsNoShow ? ($res->no_show_by ?: $uName) : $uName;
            if ($targetUser && strtoupper($uName) !== strtoupper($targetUser) && strtoupper($noShowUser) !== strtoupper($targetUser)) {
                continue;
            }

            $gross = (float)($res->total_gross_amt ?? 0);
            if ($gross <= 0) {
                $gross = (float)($res->total_gross ?? $res->gross_amount ?? $res->advance_amt ?? 0);
            }
            if ($gross <= 0) {
                $ci = \App\Models\CheckIn::where('reservation_id', $res->id)->first();
                if ($ci && (float)($ci->total_gross ?? 0) > 0) {
                    $gross = (float)$ci->total_gross;
                }
            }
            if ($gross <= 0) {
                $adv = \App\Models\Advance::where('reservation_id', $res->id)->value('advance_amount') 
                    ?? \App\Models\DayAmountTransaction::where('reservation_id', $res->id)->value('old_amount');
                if ($adv && (float)$adv > 0) {
                    $gross = (float)$adv;
                }
            }

            $advAmt = (float)($res->advance_amt ?? 0);
            $pm = strtoupper($res->pay_mode ?? '');

            $cash = 0;
            $upi = 0;
            $card = 0;
            $bank = 0;
            $cheque = 0;
            $credit = 0;
            $phoneNo = $res->phone_no ?? '';

            $isDeleted = in_array(strtoupper(trim($res->status ?? '')), ['DELETED', 'DELETE', 'RESERVATION DELETE']);
            $isCancelled = in_array(strtoupper(trim($res->status ?? '')), ['CANCELLED', 'CANCEL', 'RESERVATION CANCELLED']);
            $isNoShow = in_array(strtoupper(trim($res->status ?? '')), ['NO SHOW', 'NOSHOW']);
            $isRefund = in_array(strtoupper(trim($res->status ?? '')), ['REFUND', 'RESERVATION REFUND']);

            $isEdited = false;
            if (!$isDeleted && !$isCancelled && !$isNoShow && !$isRefund) {
                $statusUpper = strtoupper(trim($res->status ?? ''));
                if (in_array($statusUpper, ['EDITED', 'RESERVATION EDIT', 'RESERVATION (EDIT)', 'RESERVATION_EDIT'])) {
                    $isEdited = true;
                }
            }

            $rawRoomNo = (string)($res->room_number ?? $res->room_no ?? '');
            if (empty($rawRoomNo) && !empty($res->summary['rooms_list'])) {
                $rawRoomNo = (string)$res->summary['rooms_list'];
            }
            if (empty($rawRoomNo) && !empty($res->summary['reserved_rooms_list'])) {
                $rawRoomNo = (string)$res->summary['reserved_rooms_list'];
            }

            $isRoomReserved = !empty($res->is_room_reserved) && ($res->is_room_reserved == 1 || $res->is_room_reserved === true || $res->is_room_reserved === '1');

            $resStatusLabel = 'Reservation';
            if ($isDeleted) {
                $resStatusLabel = 'Reservation (Delete)';
            } elseif ($isCancelled) {
                $resStatusLabel = 'Reservation (Cancel)';
            } elseif ($isNoShow) {
                $resStatusLabel = 'Booking (No Show)';
            } elseif ($isRefund) {
                $resStatusLabel = 'Reservation Refund';
            } elseif ($isEdited) {
                $resStatusLabel = 'Reservation (Edit)';
            } elseif ($isRoomReserved) {
                $resStatusLabel = 'Reservation (Room Reserved)';
            } elseif (!empty($res->low_price)) {
                // Booked below the standard tariff
                $resStatusLabel = 'Reservation (Low Price)';
            }

            // The Reservation row is shown even after check-in (it carries no amounts, so totals are unaffected)

            // a single-room booking already checked in shows its guest (same name as its Check In row); a booking
            // guest edit after check-in must not rename the Reservation row
            $resStays = CheckIn::where('reservation_id', $res->id)->pluck('check_in_guest_name')->filter()->values();
            $rawGuest = $resStays->count() === 1
                ? $this->stayGuestName($res->guest_name ?? '', $resStays->first(), $res->id)
                : $this->resolveCombinedGuestName($res->guest_name ?? '', '', $res->id);
            $fmt = $this->formatGuestNameAndDetails($rawGuest, $resStatusLabel, $res->remarks ?? '');

            $roomNoStr = $rawRoomNo;
            // A cancelled reservation never occupied a room: no room number on its row
            if ($isCancelled) {
                $roomNoStr = '';
            }

            $actionTimestamp = ($isDeleted || $isCancelled || $isNoShow || $isRefund || $isEdited) ? $res->updated_at : $res->created_at;
            if ($isNoShow && $res->no_show_at) {
                $actionTimestamp = $res->no_show_at; // when it was marked No Show
            }

            // No Show: no room on the row; the balance goes to credit only when an advance was paid
            if ($isNoShow) {
                $roomNoStr = '';
                $credit = \App\Models\Reservation::noShowCredit($res, $gross);
            }

            $displayGuestName = $this->cleanGuestNameForDisplay($fmt['guest_name'], $resStatusLabel, $res->room_number, $res->created_at, $res->id);

            $resRow = [
                'id' => 'RES-' . $res->id,
                'room_shift' => '',
                'room_shhft' => '',
                'room_no' => $roomNoStr,
                'room_number' => $roomNoStr,
                'guest_name' => $displayGuestName,
                'phone_no' => (string)$phoneNo,
                'phone_number' => (string)$phoneNo,
                'guest_phone_no' => (string)$phoneNo,
                'company_name' => $res->company_name ?? '',
                'booking_id' => $this->resolveBookingId($res->booking_id ?? null, null, $res->id, $res->room_number, $res->guest_name, $res->phone_no),
                'entry_details' => $fmt['entry_details'],
                'entrey_details' => $fmt['entry_details'],
                'no_of_nights' => (int)($res->no_of_nights ?: 1),
                'nights' => (int)($res->no_of_nights ?: 1),
                'gross_amt' => number_format($gross, 2, '.', ''),
                'gross_amount' => number_format($gross, 2, '.', ''),
                'payment' => '0.00',
                'payment_amt' => '0.00',
                'advance_amt' => '0.00',
                'advance' => '0.00',
                'total_adv' => '0.00',
                'pay_mode' => '',
                'payment_mode' => '',
                'balance_amt' => '0.00',
                'balance' => '0.00',
                'cash' => '0.00',
                'upi' => '0.00',
                'card' => '0.00',
                'bank' => '0.00',
                'cheque' => '0.00',
                'credit' => number_format($credit, 2, '.', ''),
                'refund' => '0.00',
                'user_name' => $isNoShow ? $noShowUser : $uName,
                'entry_date_time' => Carbon::parse($actionTimestamp)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'entrey_date_time' => Carbon::parse($actionTimestamp)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'action_time' => Carbon::parse($actionTimestamp)->setTimezone('Asia/Kolkata')->toDateTimeString(),
            ];

            if ($isNoShow) {
                // The booking itself stays as its own Reservation row (booking user / time, no amounts); the
                // No Show is a separate row. Each is shown only when it falls in the range and matches the user.
                $userOk = fn ($u) => !$targetUser || strtoupper($u) === strtoupper($targetUser);
                if (($search || isset($createdResIds[$res->id])) && $userOk($uName)) {
                    $origLabel = $isRoomReserved ? 'Reservation (Room Reserved)' : (!empty($res->low_price) ? 'Reservation (Low Price)' : 'Reservation');
                    $origFmt = $this->formatGuestNameAndDetails($rawGuest, $origLabel, $res->remarks ?? '');
                    $origTime = Carbon::parse($res->created_at)->setTimezone('Asia/Kolkata');
                    $items->push(array_merge($resRow, [
                        'id' => 'RES-' . $res->id . '-BOOKING',
                        'room_no' => $rawRoomNo,
                        'room_number' => $rawRoomNo,
                        'guest_name' => $this->cleanGuestNameForDisplay($origFmt['guest_name'], $origLabel, $res->room_number, $res->created_at, $res->id),
                        'entry_details' => $origFmt['entry_details'],
                        'entrey_details' => $origFmt['entry_details'],
                        'credit' => '0.00',
                        'user_name' => $uName,
                        'entry_date_time' => $origTime->format('d-m-Y h:i A'),
                        'entrey_date_time' => $origTime->format('d-m-Y h:i A'),
                        'action_time' => $origTime->toDateTimeString(),
                    ]));
                }
                $noShowTime = Carbon::parse($actionTimestamp);
                $noShowInWindow = $search || ($noShowTime->gte(Carbon::parse($startDateTime)) && $noShowTime->lte(Carbon::parse($endDateTime)));
                if (!$noShowInWindow || !$userOk($noShowUser)) {
                    continue;
                }
            }

            // Multi-room No Show: one row per room with its share of gross / credit (same as Total Summary);
            // the last room takes the rounding remainder. Rows keep the reservation id for edit / delete.
            $noShowRooms = $isNoShow ? array_values(array_filter(array_map('trim', explode(',', (string) $res->room_number)))) : [];
            if (count($noShowRooms) > 1) {
                $n = count($noShowRooms);
                foreach ($noShowRooms as $i => $roomNo) {
                    $row = $resRow;
                    foreach (['gross_amt', 'gross_amount', 'credit'] as $k) {
                        $total = (float) $resRow[$k];
                        $share = round($total / $n, 2);
                        $row[$k] = number_format($i === $n - 1 ? $total - $share * ($n - 1) : $share, 2, '.', '');
                    }
                    $items->push($row);
                }
            } else {
                $items->push($resRow);
            }
        }

        // 7. Updated CheckIns (Continue Check In / Stay Extension)
        $updatedCheckInsQuery = CheckIn::whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT'])
            ->whereRaw('TIMESTAMPDIFF(SECOND, created_at, updated_at) >= 2');
        if ($search) {
            $updatedCheckInsQuery->where(function($q) use ($search, $cleanSearch) {
                $q->where('booking_id', 'LIKE', '%' . $search . '%')
                  ->orWhere('booking_guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('check_in_guest_name', 'LIKE', '%' . $search . '%')
                  ->orWhere('guest_phone_no', 'LIKE', '%' . $search . '%')
                  ->orWhere('booking_phone_no', 'LIKE', '%' . $search . '%')
                  ->orWhere('room_number', 'LIKE', '%' . $search . '%')
                  ->orWhere('company_name', 'LIKE', '%' . $search . '%');
                if (!empty($cleanSearch)) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(booking_id), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%'])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(LOWER(guest_phone_no), '-', ''), ' ', ''), '_', '') LIKE ?", ['%' . $cleanSearch . '%']);
                }
            });
        } else {
            $updatedCheckInsQuery->whereBetween('updated_at', [$startDateTime, $endDateTime]);
        }
        $updatedCheckIns = $updatedCheckInsQuery->get();

        foreach ($updatedCheckIns as $uci) {
            $uName = $this->sanitizeUserName($uci->tariff_by ?: $uci->user_name, $uci->id, $uci->reservation_id, $uci->room_number);
            if ($targetUser && strtoupper($uName) !== strtoupper($targetUser)) {
                continue;
            }

            // Check if there is already a transaction logged for this update in Section 1 to avoid duplicate rows
            $hasTxInSec1 = DayAmountTransaction::where(function($q) use ($uci) {
                if ($uci->reservation_id) {
                    $q->where('reservation_id', $uci->reservation_id);
                } else {
                    $q->where('room_number', $uci->room_number)
                      ->where(function($sq) use ($uci) {
                          $sq->where('guest_name', $uci->check_in_guest_name)
                            ->orWhere('check_in_guest_name', $uci->check_in_guest_name);
                      });
                }
            })->whereBetween('created_at', [$startDateTime, $endDateTime])
              ->exists();

            if (!$hasTxInSec1) {
                // Determine label: ONLY show 'Continue' if check_out_date was extended beyond original_check_out_date
                $isActualDateExtension = false;
                if (!empty($uci->original_check_out_date) && !empty($uci->check_out_date)) {
                    if (trim((string)$uci->check_out_date) > trim((string)$uci->original_check_out_date)) {
                        $isActualDateExtension = true;
                    }
                }
                $isCredit = (bool)($uci->is_credit) || strtoupper($uci->pay_mode ?? '') === 'CREDIT' || ((float)($uci->credit ?? 0)) > 0;
                $isCreditCompany = !empty($uci->credit_company);
                $lastTariffTx = \App\Models\DayAmountTransaction::where(function($q) use ($uci) {
                        if ($uci->reservation_id) {
                            $q->where('reservation_id', $uci->reservation_id);
                        }
                        $q->orWhere('room_number', (string)$uci->room_number);
                    })
                    ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), ['CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)', 'TARIFF(CHANGE)', 'TARIFF (CHANGE)'])
                    ->whereBetween('created_at', [$startDateTime, $endDateTime])
                    ->exists();

                $isCpToday = !empty($uci->breakfast_shifted_to_today) && ($uci->breakfast_shifted_to_today == 1 || $uci->breakfast_shifted_to_today === true || $uci->breakfast_shifted_to_today === '1' || strtoupper((string)$uci->breakfast_shifted_to_today) === 'YES');

                if ($isCpToday) {
                    $statusLabel = 'Check In Update (CP Today)';
                } else {
                    $statusLabel = $isActualDateExtension ? 'Continue' : ($isCreditCompany ? 'Check In (Company Credit)' : ($isCredit ? 'Check In (Credit)' : ($lastTariffTx ? 'Tariff(change)' : 'Check In Update')));
                }
                
                $gross = (float)$uci->total_gross;
                $credit = 0;
                $phoneNo = $uci->guest_phone_no ?? $uci->booking_phone_no ?? '';

                $rawGuest = $this->stayGuestName($uci->booking_guest_name ?? $uci->guest_name ?? '', $uci->check_in_guest_name ?? '', $uci->reservation_id);
                $fmt = $this->formatGuestNameAndDetails($rawGuest, $statusLabel, $uci->remarks ?? '');
                $items->push([
                    'id' => 'CI-UPD-' . $uci->id,
                    'room_shift' => '',
                    'room_shhft' => '',
                    'room_no' => (string)$uci->room_number,
                    'room_number' => (string)$uci->room_number,
                    'guest_name' => $fmt['guest_name'],
                    'phone_no' => (string)$phoneNo,
                    'phone_number' => (string)$phoneNo,
                    'guest_phone_no' => (string)$phoneNo,
                    'company_name' => $uci->company_name ?? '',
                    'booking_id' => $this->resolveBookingId($uci->booking_id ?? null, $uci->id, $uci->reservation_id, $uci->room_number, $uci->check_in_guest_name, $uci->guest_phone_no),
                    'entry_details' => $fmt['entry_details'],
                    'entrey_details' => $fmt['entry_details'],
                    'no_of_nights' => (int)($uci->no_of_nights ?: 1),
                    'nights' => (int)($uci->no_of_nights ?: 1),
                    'gross_amt' => number_format($gross, 2, '.', ''),
                    'gross_amount' => number_format($gross, 2, '.', ''),
                    'payment' => number_format((float)($uci->advance_amt ?? 0), 2, '.', ''),
                    'payment_amt' => number_format((float)($uci->advance_amt ?? 0), 2, '.', ''),
                    'advance_amt' => number_format((float)($uci->advance_amt ?? 0), 2, '.', ''),
                    'advance' => number_format((float)($uci->advance_amt ?? 0), 2, '.', ''),
                    'total_adv' => number_format((float)($uci->advance_amt ?? 0), 2, '.', ''),
                    'pay_mode' => $isCredit ? 'CREDIT' : strtoupper((string)($uci->pay_mode ?? '')),
                    'payment_mode' => $isCredit ? 'CREDIT' : strtoupper((string)($uci->pay_mode ?? '')),
                    'balance_amt' => number_format((float)($uci->balance_amt ?? $uci->balance_amount ?? max(0, $gross - ($uci->advance_amt ?? 0) - $credit)), 2, '.', ''),
                    'balance' => number_format((float)($uci->balance_amt ?? $uci->balance_amount ?? max(0, $gross - ($uci->advance_amt ?? 0) - $credit)), 2, '.', ''),
                    'cash' => '0.00',
                    'upi' => '0.00',
                    'card' => '0.00',
                    'bank' => '0.00',
                    'cheque' => '0.00',
                    'credit' => number_format($credit, 2, '.', ''),
                    'refund' => '0.00',
                    'user_name' => $uName,
                    'entry_date_time' => Carbon::parse($uci->updated_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                    'entrey_date_time' => Carbon::parse($uci->updated_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                    'action_time' => Carbon::parse($uci->updated_at)->setTimezone('Asia/Kolkata')->toDateTimeString(),
                ]);
            }
        }

        // 8. Maintenance Records (Created or Cleared in date range)
        $maintenances = \App\Models\Maintenance::whereBetween('created_at', [$startDateTime, $endDateTime])
            ->orWhereBetween('updated_at', [$startDateTime, $endDateTime])
            ->get();

        foreach ($maintenances as $mnt) {
            $uName = $mnt->user_name ?: $mnt->tariff_by ?: 'N/A';
            if ($targetUser && strtoupper($uName) !== strtoupper($targetUser)) {
                continue;
            }

            $detailParts = array_filter(array_map('trim', [
                $mnt->department_name ?? null,
                $mnt->category ?? null,
                $mnt->issue_type ?? null
            ]));
            $catStr = !empty($detailParts) ? implode(' - ', array_unique($detailParts)) : ($mnt->remark ?? 'Maintenance');
            $stUpper = strtoupper(trim($mnt->status ?? 'MAINTENANCE'));
            $statusLabel = match (true) {
                in_array($stUpper, ['CLEARED', 'COMPLETED']) => 'Maintenance Cleared',
                in_array($stUpper, ['IN PROGRESS AVAILABLE', 'IN PROGRESS']) => 'Maintenance In Progress Available',
                in_array($stUpper, ['IN PROGRESS NOT READY', 'NOT READY']) => 'Maintenance In Progress Not Ready',
                in_array($stUpper, ['BLOCK', 'BLOCKED']) => 'Maintenance Block',
                default => 'Maintenance Update (' . ucwords(strtolower($mnt->status ?? 'Maintenance')) . ')',
            };

            $createdEntryDetailStr = 'Maintenance (' . $catStr . ')';
            $updatedEntryDetailStr = str_contains($statusLabel, '(') ? $statusLabel : ($statusLabel . ' (' . $catStr . ')');

            // If created in date range (Original creation entry - NEVER changes when status is updated)
            if ($mnt->created_at >= $startDateTime && $mnt->created_at <= $endDateTime) {
                $items->push([
                    'id' => 'MNT-' . $mnt->id . '-C',
                    'room_shift' => '',
                    'room_shhft' => '',
                    'room_no' => (string)($mnt->room_number ?? ''),
                    'room_number' => (string)($mnt->room_number ?? ''),
                    'guest_name' => '',
                    'phone_no' => '',
                    'phone_number' => '',
                    'guest_phone_no' => '',
                    'company_name' => '',
                    'booking_id' => '',
                    'entry_details' => $createdEntryDetailStr,
                    'entrey_details' => $createdEntryDetailStr,
                    'gross_amt' => '0.00',
                    'gross_amount' => '0.00',
                    'cash' => '0.00',
                    'upi' => '0.00',
                    'card' => '0.00',
                    'bank' => '0.00',
                    'cheque' => '0.00',
                    'credit' => '0.00',
                    'refund' => '0.00',
                    'user_name' => $uName,
                    'entry_date_time' => Carbon::parse($mnt->created_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                    'entrey_date_time' => Carbon::parse($mnt->created_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                    'action_time' => Carbon::parse($mnt->created_at)->setTimezone('Asia/Kolkata')->toDateTimeString(),
                ]);
            }

            // If updated in date range (Separate update entry showing the NEW status)
            if ($mnt->updated_at >= $startDateTime && $mnt->updated_at <= $endDateTime && $mnt->updated_at != $mnt->created_at) {
                $items->push([
                    'id' => 'MNT-' . $mnt->id . '-U',
                    'room_shift' => '',
                    'room_shhft' => '',
                    'room_no' => (string)($mnt->room_number ?? ''),
                    'room_number' => (string)($mnt->room_number ?? ''),
                    'guest_name' => '',
                    'phone_no' => '',
                    'phone_number' => '',
                    'guest_phone_no' => '',
                    'company_name' => '',
                    'booking_id' => '',
                    'entry_details' => $updatedEntryDetailStr,
                    'entrey_details' => $updatedEntryDetailStr,
                    'gross_amt' => '0.00',
                    'gross_amount' => '0.00',
                    'cash' => '0.00',
                    'upi' => '0.00',
                    'card' => '0.00',
                    'bank' => '0.00',
                    'cheque' => '0.00',
                    'credit' => '0.00',
                    'refund' => '0.00',
                    'user_name' => $uName,
                    'entry_date_time' => Carbon::parse($mnt->updated_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                    'entrey_date_time' => Carbon::parse($mnt->updated_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                    'action_time' => Carbon::parse($mnt->updated_at)->setTimezone('Asia/Kolkata')->toDateTimeString(),
                ]);
            }
        }        // 9. Room Status Changes in report
        // ?status=available  → only Available records
        // ?status=notready   → only Not Ready records
        // (no status param)  → only Block/Cleared (financial events, default)
        $statusParam = strtolower(trim((string) $request->input('status', '')));
        if ($statusParam === 'available') {
            $statusFilter = ['AVAILABLE', 'READY', 'ROOM AVAILABLE', 'AVAILABLE ROOM'];
        } elseif ($statusParam === 'notready') {
            $statusFilter = ['NOTREADY', 'NOT READY', 'NOT_READY', 'IN PROGRESS NOT READY'];
        } else {
            // Default: only financial-relevant status events (Block / Cleared)
            $statusFilter = [
                'BLOCK', 'BLOCKED', 'ROOM BLOCK', 'ROOM BLOCKED',
                'CLEAR', 'CLEARED', 'ROOM CLEARED',
            ];
        }

        $roomMasterStatuses = \App\Models\RoomMaster::whereNull('reservation_id')
            ->where(function($q) use ($startDateTime, $endDateTime) {
                $q->whereBetween('created_at', [$startDateTime, $endDateTime])
                  ->orWhereBetween('updated_at', [$startDateTime, $endDateTime]);
            })
            ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), $statusFilter)
            ->get();

        // Deduplicate multi-day bulk status changes
        $groupedStatuses = $roomMasterStatuses->unique(function ($rms) {
            $uName = $rms->user_name ?: $rms->tariff_by ?: 'N/A';
            $actionTime = $rms->created_at ? Carbon::parse($rms->created_at)->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s') : '';
            return ($rms->room_number ?? '') . '_' . strtoupper(trim($rms->status ?? '')) . '_' . strtoupper(trim($uName)) . '_' . $actionTime;
        });

        foreach ($groupedStatuses as $rms) {
            $uName = trim($rms->user_name ?: $rms->tariff_by ?: '');
            if (empty($uName) || strtoupper($uName) === 'N/A') {
                $mntUser = \App\Models\Maintenance::where('room_number', $rms->room_number)
                    ->whereBetween('created_at', [
                        Carbon::parse($rms->created_at)->subMinutes(5),
                        Carbon::parse($rms->created_at)->addMinutes(5)
                    ])
                    ->whereNotNull('user_name')
                    ->where('user_name', '!=', '')
                    ->where('user_name', '!=', 'N/A')
                    ->latest()
                    ->value('user_name');
                if ($mntUser) {
                    $uName = $mntUser;
                }
            }
            if (empty($uName)) {
                $uName = 'N/A';
            }

            if ($targetUser && strtoupper($uName) !== strtoupper($targetUser)) {
                continue;
            }

            $stUpper = strtoupper(trim($rms->status ?? ''));
            $isNotReady = in_array($stUpper, ['NOTREADY', 'NOT READY', 'NOT_READY', 'IN PROGRESS NOT READY']);
            $isMaintenance = in_array($stUpper, ['MAINTENANCE', 'UNDER MAINTENANCE']);
            $entryDetailStr = match (true) {
                in_array($stUpper, ['BLOCK', 'BLOCKED', 'ROOM BLOCK', 'ROOM BLOCKED']) => 'Room Block',
                in_array($stUpper, ['CLEAR', 'CLEARED', 'ROOM CLEARED']) => 'Room Cleared',
                in_array($stUpper, ['AVAILABLE', 'READY', 'ROOM AVAILABLE', 'AVAILABLE ROOM']) => 'Room Available',
                $isNotReady => 'Room Not Ready',
                $isMaintenance => 'Room Maintenance',
                default => 'Room Status: ' . $rms->status,
            };

            $items->push([
                'id' => 'RMS-' . $rms->id,
                'room_shift' => '',
                'room_shhft' => '',
                'room_no' => (string)($rms->room_number ?? ''),
                'room_number' => (string)($rms->room_number ?? ''),
                'guest_name' => '',
                'phone_no' => '',
                'phone_number' => '',
                'guest_phone_no' => '',
                'company_name' => '',
                'booking_id' => '',
                'entry_details' => $entryDetailStr,
                'entrey_details' => $entryDetailStr,
                'gross_amt' => '0.00',
                'gross_amount' => '0.00',
                'cash' => '0.00',
                'upi' => '0.00',
                'card' => '0.00',
                'bank' => '0.00',
                'cheque' => '0.00',
                'credit' => '0.00',
                'refund' => '0.00',
                'user_name' => $uName,
                'entry_date_time' => Carbon::parse($rms->created_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'entrey_date_time' => Carbon::parse($rms->created_at)->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A'),
                'action_time' => Carbon::parse($rms->created_at)->setTimezone('Asia/Kolkata')->toDateTimeString(),
            ]);
        }

        // Stock sales (water bottles etc.) - same rows as User Shift: gross = payment = sale amount, in its pay mode
        $stockSales = \App\Models\StockSale::query()
            ->when(!$search, fn ($q) => $q->whereBetween('created_at', [$fromDate . ' 00:00:00', $toDate . ' 23:59:59']))
            ->get();
        $beveragesTotal = 0.0; // Beverages total of the selected dates, any pay mode (shown in the summary)
        foreach ($stockSales as $s) {
            $sUser = strtoupper(trim((string) $s->user_name));
            if ($targetUser && $sUser !== strtoupper($targetUser)) {
                continue;
            }
            $mode = strtoupper(trim((string) $s->pay_mode)) ?: 'CASH';
            $amt = number_format((float) $s->amount, 2, '.', '');
            $col = ['CASH' => 'cash', 'UPI' => 'upi', 'CARD' => 'card', 'BANK' => 'bank', 'CHEQUE' => 'cheque', 'CREDIT' => 'credit'][$mode] ?? null;
            $paid = $col && $col !== 'credit' ? $amt : '0.00';
            $label = $s->reportLabel(); // "Pending Beverages (...)" once moved to Pending
            $at = $s->created_at ? $s->created_at->copy()->timezone('Asia/Kolkata') : Carbon::now('Asia/Kolkata');
            $stay = $s->stayInfo(); // booking / company of the room's stay (dashboard Beverages)
            $row = [
                'id' => 'STK-' . $s->id,
                'room_shift' => '', 'room_shhft' => '',
                'room_no' => (string) ($s->room_number ?? ''), 'room_number' => (string) ($s->room_number ?? ''),
                'guest_name' => $s->guest_name ?? '',
                'phone_no' => $stay['phone'], 'phone_number' => $stay['phone'], 'guest_phone_no' => $stay['phone'],
                'company_name' => $stay['company_name'],
                'booking_id' => $stay['booking_id'],
                'entry_details' => $label, 'entrey_details' => $label,
                'no_of_nights' => '', 'nights' => '',
                'gross_amt' => $amt, 'gross_amount' => $amt,
                // the sale amount is shown in the Advance column (not Payment)
                'payment' => '0.00', 'payment_amt' => '0.00', 'advance_amt' => $paid, 'advance' => $paid, 'total_adv' => $paid,
                'pay_mode' => (float) $amt > 0 ? $mode : '', 'payment_mode' => (float) $amt > 0 ? $mode : '',
                // PENDING: not paid yet, the amount is still to be collected
                'balance_amt' => $mode === 'PENDING' ? $amt : '0.00', 'balance' => $mode === 'PENDING' ? $amt : '0.00',
                'cash' => '0.00', 'upi' => '0.00', 'card' => '0.00', 'bank' => '0.00', 'cheque' => '0.00', 'credit' => '0.00', 'refund' => '0.00',
                'user_name' => $s->user_name ?? '',
                'remarks' => $s->remarks ?? '',
                'entry_date_time' => $at->format('d-m-Y h:i A'), 'entrey_date_time' => $at->format('d-m-Y h:i A'),
                'action_time' => $at->toDateTimeString(),
            ];
            if ($col) {
                $row[$col] = $amt;
            }
            $items->push($row);
            if (!$search) {
                $beveragesTotal += (float) $amt;
            }
        }

        // Apply Search Filter if search query parameter is present (matches Booking ID, Phone Number, Guest Name, Room No, etc.)
        if ($search) {
            $items = $items->filter(function($row) use ($search, $cleanSearch) {
                $searchLower = strtolower($search);
                $bookingIdClean = preg_replace('/[^a-z0-9]/i', '', strtolower($row['booking_id'] ?? ''));
                $phoneNoClean = preg_replace('/[^a-z0-9]/i', '', strtolower($row['phone_no'] ?? ''));
                $guestNameClean = preg_replace('/[^a-z0-9]/i', '', strtolower($row['guest_name'] ?? ''));
                $roomNoClean = preg_replace('/[^a-z0-9]/i', '', strtolower($row['room_no'] ?? ''));

                return str_contains(strtolower($row['guest_name'] ?? ''), $searchLower)
                    || str_contains(strtolower($row['room_no'] ?? ''), $searchLower)
                    || str_contains(strtolower($row['booking_id'] ?? ''), $searchLower)
                    || str_contains(strtolower($row['phone_no'] ?? ''), $searchLower)
                    || str_contains(strtolower($row['company_name'] ?? ''), $searchLower)
                    || str_contains(strtolower($row['user_name'] ?? ''), $searchLower)
                    || str_contains(strtolower($row['entry_details'] ?? ''), $searchLower)
                    || (!empty($cleanSearch) && (
                        (!empty($bookingIdClean) && str_contains($bookingIdClean, $cleanSearch)) ||
                        (!empty($phoneNoClean) && str_contains($phoneNoClean, $cleanSearch)) ||
                        (!empty($guestNameClean) && str_contains($guestNameClean, $cleanSearch)) ||
                        (!empty($roomNoClean) && str_contains($roomNoClean, $cleanSearch))
                    ));
            });
        }

        // Apply Status Filter if status query parameter is present (e.g. status=checkin, status=checkout, status=available, status=notready, status=maintenance, status=advance, status=credit, status=balance)
        if ($statusParam) {
            $items = $items->filter(function($row) use ($statusParam) {
                $details = strtolower(trim((string)($row['entry_details'] ?? '')));
                $payMode = strtolower(trim((string)($row['pay_mode'] ?? $row['payment_mode'] ?? '')));
                $advAmt = (float)($row['advance_amt'] ?? $row['advance'] ?? 0);
                $creditAmt = (float)($row['credit'] ?? 0);
                $balAmt = (float)($row['balance_amt'] ?? $row['balance'] ?? 0);

                return match ($statusParam) {
                    'available', 'room_available' => (str_contains($details, 'available') || str_contains($details, 'ready')) && !str_contains($details, 'not ready') && !str_contains($details, 'notready') && !str_contains($details, 'maintenance'),
                    'notready', 'not_ready', 'room_not_ready' => (str_contains($details, 'not ready') || str_contains($details, 'notready')) && !str_contains($details, 'maintenance'),
                    'maintenance' => str_contains($details, 'maintenance'),
                    // Check In (Credit) belongs to the Credit filter, not Check In
                    'checkin', 'check_in', 'check-in' => (str_contains($details, 'check in') || str_contains($details, 'checkin')) &&!str_contains($details, 'check out') && !str_contains($details, 'checkout') && !str_contains($details, 'ch-out') && !str_contains($details, 'maintenance') && !str_contains($details, 'credit') && !str_contains($details, 'update'),
                    // additional-service rows (e.g. a "Late Checkout" charge) are not checkouts
                    'checkout', 'check_out', 'check-out' => (str_contains($details, 'check out') || str_contains($details, 'checkout') || str_contains($details, 'ch-out')) && !str_contains($details, 'maintenance')
                        && !str_starts_with((string) ($row['id'] ?? ''), 'GAS-'),
                    'reservation', 'reserve' => str_contains($details, 'reservation') || str_contains($details, 'reserve'),
                    'advance', 'adv' => $this->userReportRowIsAdvance($row),
                    // Only rows with a credit amount; "Check In (Credit)" labels carry no credit
                    'credit' => $creditAmt > 0,
                    'balance', 'bal' => $balAmt > 0,
                    default => str_contains($details, $statusParam) || str_contains($payMode, $statusParam),
                };
            });
        }

        // Support direct query params: ?advance=true/1, ?credit=true/1, ?balance=true/1
        if ($request->filled('advance') && ($request->advance == 'true' || $request->advance == '1' || $request->advance === true)) {
            $items = $items->filter(fn($row) => $this->userReportRowIsAdvance($row));
        }

        if ($request->filled('credit') && ($request->credit == 'true' || $request->credit == '1' || $request->credit === true)) {
            $items = $items->filter(function($row) {
                $details = strtolower(trim((string)($row['entry_details'] ?? '')));
                $payMode = strtolower(trim((string)($row['pay_mode'] ?? $row['payment_mode'] ?? '')));
                $creditAmt = (float)($row['credit'] ?? 0);
                return $creditAmt > 0; // only rows carrying a credit amount
            });
        }

        if ($request->filled('balance') && ($request->balance == 'true' || $request->balance == '1' || $request->balance === true)) {
            $items = $items->filter(function($row) {
                $balAmt = (float)($row['balance_amt'] ?? $row['balance'] ?? 0);
                return $balAmt > 0;
            });
        }

        // Pay Mode filter: ?pay_mode=cash,upi,card,bank,cheque,credit → rows paid in ANY of the selected modes
        $payModes = array_values(array_intersect(
            array_map(fn($m) => strtolower(trim($m)), explode(',', (string) $request->input('pay_mode', ''))),
            ['cash', 'upi', 'card', 'bank', 'cheque', 'credit']
        ));
        if (!empty($payModes)) {
            $items = $items->filter(fn($row) => $this->userReportRowMatchesPayMode($row, $payModes));
        }

        // Date view: only rows whose shown time falls inside the selected dates (e.g. a reservation
        // created on another day but checking in today must not appear with that other day's time).
        // A search is limited to the selected dates too when the page sends them (search "101" on a day
        // shows that day's rows); a search sent without any date still covers all dates.
        $hasDateParams = $request->filled('from_date') || $request->filled('to_date')
            || $request->boolean('today') || $request->boolean('yesterday') || $request->boolean('this_month');

        // Pending Amounts (marked from the Pending Actions screen) that are still owed are carried forward like
        // in User Shift: on a view that includes today, one "Pending Amount" row per stay with its live balance
        // and current room (the room saved on the record goes stale after a room shift)
        $todayStr = Carbon::today()->toDateString();
        // Pending Amount rows carry only a balance (no payment / advance / credit / pay mode), so they belong
        // to the plain view and the Balance filter only; any other filter must not get them added back
        $pendingRowsFit = (!$statusParam || in_array($statusParam, ['balance', 'bal'])) && empty($payModes)
            && !in_array((string) $request->input('advance'), ['true', '1'])
            && !in_array((string) $request->input('credit'), ['true', '1']);
        if ($pendingRowsFit && $fromDate <= $todayStr && $toDate >= $todayStr && \Illuminate\Support\Facades\Schema::hasTable('pending_amounts')) {
            // Marked Pending Amounts first, then every other stay still checked in with an unpaid (non-credit)
            // balance, so a balance (e.g. room 206) never drops out of the list just because nobody marked it
            $pendingSources = \App\Models\PendingAmount::where('status', 'PENDING AMOUNT')->orderByDesc('updated_at')->get()
                // beverages marked pending ("STK-") are carried from the sale itself (below), not a room balance
                ->reject(fn ($pa) => str_starts_with((string) $pa->original_id, 'STK-'))
                ->map(fn ($pa) => (object) ['pa' => $pa, 'ci' => null]);
            // carried forward = checked in before the viewed dates; a stay checked in within them already shows
            // its balance on its own Check In row (a Pending Amount row would repeat it)
            // only stays an admin marked as Pending Amount get a Pending Amount row (no automatic carry-forward)
            $openBalanceStays = collect();
            foreach ($openBalanceStays as $openCi) {
                $pendingSources->push((object) ['pa' => (object) ['id' => 'C' . $openCi->id, 'user_name' => ''], 'ci' => $openCi]);
            }
            $seenStays = [];
            foreach ($pendingSources as $src) {
                $pa = $src->pa;
                $ci = $src->ci; // unmarked stay: it is its own live check-in
                if (!$ci && !empty($pa->booking_id)) {
                    $cands = CheckIn::where('booking_id', $pa->booking_id)
                        ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED'])
                        ->orderByDesc('id')->get();
                    $ci = $cands->count() === 1 ? $cands->first() : ($cands->firstWhere('room_number', (string) $pa->room_number) ?? $cands->first());
                }
                // only a record without a booking is matched by room: a checked-out booking (e.g. an old pending
                // record of room 207) must not pick the next guest in that room as "Pending Amount"
                if (!$ci && empty($pa->booking_id) && !empty($pa->room_number)) {
                    $ci = CheckIn::where('room_number', $pa->room_number)
                        ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED'])
                        ->latest('id')->first();
                }
                if (!$ci || (float) $ci->balance_amt <= 0 || isset($seenStays[$ci->id])) {
                    continue;
                }
                if ($search && stripos((string) $ci->booking_id, $search) === false && stripos((string) $ci->room_number, $search) === false
                    && stripos((string) $ci->guest_phone_no, $search) === false) {
                    continue;
                }
                $seenStays[$ci->id] = true;
                // the stay's other rows must not repeat this balance
                $items = $items->map(function ($row) use ($ci) {
                    // a pending beverage keeps its own balance (it is not the room's balance)
                    if (str_contains((string) ($row['id'] ?? ''), 'STK-')) {
                        return $row;
                    }
                    if (($row['booking_id'] ?? '') === $ci->booking_id && (string) ($row['room_no'] ?? '') === (string) $ci->room_number) {
                        $row['balance'] = '0.00';
                        $row['balance_amt'] = '0.00';
                    }
                    return $row;
                });
                // the date / time it was marked pending (like User Shift), not the live time
                $now = !empty($pa->created_at) ? Carbon::parse($pa->created_at) : Carbon::now('Asia/Kolkata');
                $items->push([
                    'id' => 'PA-' . $pa->id,
                    'room_shift' => '', 'room_shhft' => '',
                    'room_no' => (string) $ci->room_number, 'room_number' => (string) $ci->room_number,
                    'guest_name' => $ci->check_in_guest_name ?: $ci->booking_guest_name,
                    'phone_no' => (string) $ci->guest_phone_no, 'phone_number' => (string) $ci->guest_phone_no, 'guest_phone_no' => (string) $ci->guest_phone_no,
                    'company_name' => $ci->company_name ?? '',
                    'booking_id' => $ci->booking_id,
                    'entry_details' => 'Pending Amount', 'entrey_details' => 'Pending Amount',
                    'no_of_nights' => (int) ($ci->no_of_nights ?: 1), 'nights' => (int) ($ci->no_of_nights ?: 1),
                    'gross_amt' => number_format((float) $ci->total_gross, 2, '.', ''), 'gross_amount' => number_format((float) $ci->total_gross, 2, '.', ''),
                    'payment' => '0.00', 'payment_amt' => '0.00', 'advance_amt' => '0.00', 'advance' => '0.00', 'total_adv' => '0.00',
                    'pay_mode' => '', 'payment_mode' => '',
                    'balance_amt' => number_format((float) $ci->balance_amt, 2, '.', ''), 'balance' => number_format((float) $ci->balance_amt, 2, '.', ''),
                    'cash' => '0.00', 'upi' => '0.00', 'card' => '0.00', 'bank' => '0.00', 'cheque' => '0.00', 'credit' => '0.00', 'refund' => '0.00',
                    'user_name' => $pa->user_name ?? '',
                    'entry_date_time' => $now->format('d-m-Y h:i A'), 'entrey_date_time' => $now->format('d-m-Y h:i A'),
                    'action_time' => $now->toDateTimeString(),
                ]);
            }

            // PENDING beverages sold before the viewed dates and not paid yet: carried forward as Pending Amount
            // (a beverage sold within the dates already shows its balance on its own Beverages row)
            $now = Carbon::now('Asia/Kolkata');
            $carriedBev = \App\Models\StockSale::where('pay_mode', 'PENDING')
                ->where('created_at', '<', Carbon::parse($fromDate . ' 00:00:00', 'Asia/Kolkata')->timezone(config('app.timezone')))
                ->get();
            foreach ($carriedBev as $s) {
                $stay = $s->stayInfo();
                if ($search && stripos($stay['booking_id'], $search) === false && stripos((string) $s->room_number, $search) === false
                    && stripos($stay['phone'], $search) === false) {
                    continue;
                }
                $amt = number_format((float) $s->amount, 2, '.', '');
                $label = $s->reportLabel(true); // "Pending Beverages (Maaza x1)"
                $items->push([
                    'id' => 'PA-STK-' . $s->id,
                    'room_shift' => '', 'room_shhft' => '',
                    'room_no' => (string) ($s->room_number ?? ''), 'room_number' => (string) ($s->room_number ?? ''),
                    'guest_name' => $s->guest_name ?? '',
                    'phone_no' => $stay['phone'], 'phone_number' => $stay['phone'], 'guest_phone_no' => $stay['phone'],
                    'company_name' => $stay['company_name'],
                    'booking_id' => $stay['booking_id'],
                    'entry_details' => $label, 'entrey_details' => $label,
                    'no_of_nights' => '', 'nights' => '',
                    'gross_amt' => $amt, 'gross_amount' => $amt,
                    'payment' => '0.00', 'payment_amt' => '0.00', 'advance_amt' => '0.00', 'advance' => '0.00', 'total_adv' => '0.00',
                    'pay_mode' => 'PENDING', 'payment_mode' => 'PENDING',
                    'balance_amt' => $amt, 'balance' => $amt,
                    'cash' => '0.00', 'upi' => '0.00', 'card' => '0.00', 'bank' => '0.00', 'cheque' => '0.00', 'credit' => '0.00', 'refund' => '0.00',
                    'user_name' => $s->user_name ?? '',
                    'entry_date_time' => $now->format('d-m-Y h:i A'), 'entrey_date_time' => $now->format('d-m-Y h:i A'),
                    'action_time' => $now->toDateTimeString(),
                ]);
            }
        }
        if (!$search || $hasDateParams) {
            $items = $items->filter(function ($row) use ($fromDate, $toDate) {
                $t = $row['action_time'] ?? null;
                // a carried-forward Pending Amount row keeps its (older) marked date but is still shown
                if (empty($t) || str_starts_with((string) ($row['id'] ?? ''), 'PA-')) {
                    return true;
                }
                $d = substr((string) $t, 0, 10);
                return $d >= $fromDate && $d <= $toDate;
            })->values();
        }

        // Sort items by action_time descending (latest activity first), prioritizing ROOM ADVANCE over CHECK IN on identical timestamps
        $sortedItems = $items->map(function($i) {
            $i['user_name'] = $this->normalizeUserName($i['user_name'] ?? '');

            $detailsUpper = strtoupper(trim((string)($i['entry_details'] ?? $i['entrey_details'] ?? '')));
            // Late checkout is shown as "Check Out (Late Time)" (a "Late Checkout" additional-service charge stays as it is)
            if (in_array(str_replace(['-', '  '], ' ', $detailsUpper), ['LATE CHECKOUT', 'LATE CHECK OUT'])
                && !str_starts_with((string) ($i['id'] ?? ''), 'GAS-')) {
                $i['entry_details'] = 'Check Out (Late Time)';
                $i['entrey_details'] = 'Check Out (Late Time)';
            }
            // Left before the booked check-out date
            if ($detailsUpper === 'CHECK OUT (EARLY)') {
                $i['entry_details'] = 'Check Out (Early Date)';
                $i['entrey_details'] = 'Check Out (Early Date)';
            }
            // Checkout time edit is shown as "Check Out (Time Update)" instead of "CH-OUT (TIME UPDATE)"
            if (str_contains($detailsUpper, 'TIME UPDATE') || str_contains($detailsUpper, 'CHECKOUTTIME')) {
                $i['entry_details'] = 'Check Out (Time Update)';
                $i['entrey_details'] = 'Check Out (Time Update)';
            }
            // a Mistake Shift (RS-) keeps the stay's gross and paid amount
            if (str_contains($detailsUpper, 'MISTAKE') && !str_starts_with((string) ($i['id'] ?? ''), 'RS-')) {
                $i['gross_amt']    = '0.00';
                $i['gross_amount'] = '0.00';
                $i['payment']      = '0.00';
                $i['payment_amt']  = '0.00';
                $i['advance_amt']  = '0.00';
                $i['advance']      = '0.00';
                $i['total_adv']    = '0.00';
                $i['pay_mode']     = '';
                $i['payment_mode'] = '';
                $i['balance_amt']  = '0.00';
                $i['balance']      = '0.00';
                $i['cash']         = '0.00';
                $i['upi']          = '0.00';
                $i['card']         = '0.00';
                $i['bank']         = '0.00';
                $i['cheque']       = '0.00';
                $i['credit']       = '0.00';
                $i['refund']       = '0.00';
            }

            return $i;
        })->sortByDesc(function ($item) {
            $time = \Carbon\Carbon::parse($item['action_time'] ?? $item['created_at'] ?? 0)->timestamp;
            $details = strtoupper(trim((string)($item['entry_details'] ?? $item['entrey_details'] ?? '')));
            
            $typePriority = 0;
            if (str_contains($details, 'EARLY CHECK')) {
                $typePriority = 10; // Early Checkin comes FIRST
            } elseif (str_contains($details, 'CHECK IN') || str_contains($details, 'CHECKIN')) {
                $typePriority = 5; // Main Check In comes SECOND
            } elseif (str_contains($details, 'ROOM ADVANCE') || str_contains($details, 'ADVANCE') || str_contains($details, 'RESERVATION')) {
                $typePriority = 3;
            } elseif (str_contains($details, 'CHECK OUT') || str_contains($details, 'CHECKOUT') || str_contains($details, 'CH-OUT')) {
                $typePriority = 1;
            }

            return ($time * 100) + $typePriority;
        })->values();

        // Calculate grand summary
        $totalGross = $sortedItems->sum(fn($i) => (float)$i['gross_amt']);
        // BALANCE = what is really still pending: the live balance of each stay in this report that is
        // still checked in (non-credit), counted once per stay. Summing row balances counted one stay
        // several times and kept balances that were paid later.
        $reportBookingIds = $sortedItems->pluck('booking_id')->filter()->unique()->values()->all();
        $liveStays = empty($reportBookingIds) ? collect() : CheckIn::whereIn('booking_id', $reportBookingIds)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED'])
            ->get(['id', 'balance_amt', 'is_credit']);
        $totalBalance = (float) $liveStays->filter(fn ($ci) => !$ci->is_credit && (float) $ci->balance_amt > 0)->sum('balance_amt');
        // + unpaid additional services of those stays (e.g. a Late Checkout charge half paid), same as User Shift
        if ($liveStays->isNotEmpty()) {
            $totalBalance += (float) \App\Models\GuestAdditionalService::whereIn('check_in_id', $liveStays->pluck('id'))
                ->where('remaining_balance', '>', 0)
                ->sum('remaining_balance');
        }
        $totalCash = $sortedItems->sum(fn($i) => (float)$i['cash']);
        $totalUpi = $sortedItems->sum(fn($i) => (float)$i['upi']);
        $totalCard = $sortedItems->sum(fn($i) => (float)$i['card']);
        $totalBank = $sortedItems->sum(fn($i) => (float)$i['bank']);
        $totalCheque = $sortedItems->sum(fn($i) => (float)($i['cheque'] ?? 0));
        $totalCredit = $sortedItems->sum(fn($i) => (float)$i['credit']);
        $totalRefund = $sortedItems->sum(fn($i) => (float)($i['refund'] ?? 0));

        // Several rooms booked with one advance: a Check In row shows its own room's share, the Reservation /
        // Reservation Advance rows the whole booking's gross (same as User Shift). Display only.
        $sortedItems = $sortedItems->map(function ($i) {
            $id = (string) ($i['id'] ?? '');
            $details = strtoupper((string) ($i['entry_details'] ?? ''));
            if (preg_match('/^CI-(\d+)$/', $id, $m) && (float) ($i['payment'] ?? 0) > 0) {
                $paid = CheckIn::find($m[1])?->sharedBookingPaid();
                if ($paid !== null) {
                    foreach (['payment', 'payment_amt', 'advance_amt', 'advance', 'total_adv'] as $k) {
                        $i[$k] = number_format($paid, 2, '.', '');
                    }
                }
                return $i;
            }

            if ($details === 'ROOM ADVANCE' && preg_match('/^TX-(\d+)$/', $id, $m)) {
                // Payment column: paid for the room so far; the Advance column keeps this payment
                $paid = \App\Models\DayAmountTransaction::roomPaidSoFar($m[1]);
                if ($paid !== null) {
                    $i['payment'] = $i['payment_amt'] = number_format($paid, 2, '.', '');
                }
                return $i;
            }

            $resId = null;
            if (preg_match('/^TX-(\d+)$/', $id, $m) && in_array($details, ['RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE'])) {
                $resId = \App\Models\DayAmountTransaction::whereKey($m[1])->value('reservation_id');
            } elseif (preg_match('/^RES-(\d+)$/', $id, $m) && $details === 'RESERVATION') {
                $resId = $m[1];
            }
            $gross = $resId ? (\App\Models\Reservation::find($resId)?->bookingGross() ?? 0) : 0;
            if ($gross > 0) {
                $i['gross_amt'] = $i['gross_amount'] = number_format($gross, 2, '.', '');
            }
            return $i;
        })->values();

        // Collect distinct users list for dropdown filter in UI
        $userNamesFromDb = \App\Models\User::pluck('name')->toArray();
        $userNamesFromItems = $sortedItems->pluck('user_name')->toArray();
        $allUsers = array_values(array_unique(array_filter(array_merge(['ALL'], $userNamesFromDb, $userNamesFromItems))));

        return response()->json([
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'selected_user' => $targetUser ?: 'ALL',
            'users_list' => $allUsers,
            'summary' => [
                'total_gross' => number_format($totalGross, 2, '.', ''),
                'total_balance' => number_format($totalBalance, 2, '.', ''),
                'total_cash' => number_format($totalCash, 2, '.', ''),
                'total_upi' => number_format($totalUpi, 2, '.', ''),
                'total_card' => number_format($totalCard, 2, '.', ''),
                'total_bank' => number_format($totalBank, 2, '.', ''),
                'total_cheque' => number_format($totalCheque, 2, '.', ''),
                'total_credit' => number_format($totalCredit, 2, '.', ''),
                'total_refund' => number_format($totalRefund, 2, '.', ''),
                // with a search, only the beverages rows found are counted
                'total_beverages' => number_format($search
                    ? $sortedItems->filter(fn ($i) => str_starts_with((string) ($i['id'] ?? ''), 'STK-'))->sum(fn ($i) => (float) $i['gross_amt'])
                    : $beveragesTotal, 2, '.', ''),
                'total_records' => $sortedItems->count(),
            ],
            'data' => $sortedItems,
        ]);
    }

    /**
     * Dedicated User Report Search Endpoint
     * Searches across all user report data regardless of date range.
     * GET /api/reports/user-report/search?search=WLK-1299383-1HVMMH
     */
    public function userReportSearch(Request $request)
    {
        return $this->userReport($request);
    }

    /**
     * Present Rooms Amount Pending List: every stay still checked in that owes money (room balance of a
     * non-credit stay + unpaid additional services), with each payment received for the View popup.
     * GET /api/reports/present-rooms-pending
     */
    public function presentRoomsPendingList(Request $request)
    {
        $closed = ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED'];
        $advanceTypes = ['ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE', 'CHECK IN ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'RESERVATION', 'ADV'];
        $fmtDate = fn ($d) => $d ? Carbon::parse($d)->format('d-m-Y') : '';
        $rows = [];

        $stays = CheckIn::whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), $closed)->orderBy('room_number')->get();
        foreach ($stays as $ci) {
            // Credit stays: the room balance moved to credit (company pays), nothing is pending from the guest
            $isCredit = (bool) $ci->is_credit || strtoupper((string) $ci->pay_mode) === 'CREDIT' || (float) $ci->credit > 0;
            $roomBalance = $isCredit ? 0.0 : max(0, (float) $ci->balance_amt);

            // Same services the room chart's "Additional Amount" box adds up
            $services = \App\Models\GuestAdditionalService::where('check_in_id', $ci->id)
                ->when($ci->reservation_id, function ($q) use ($ci) {
                    $q->orWhere(function ($sub) use ($ci) {
                        $sub->where('reservation_id', $ci->reservation_id)
                            ->where(function ($roomQ) use ($ci) {
                                $roomQ->whereNull('room_number')->orWhere('room_number', '')->orWhere('room_number', $ci->room_number);
                            });
                    });
                })
                ->get();
            $addiAmt = round((float) $services->sum('total_charges'), 2);
            $addiPaid = round((float) $services->sum('present_paid'), 2);
            $addiBalance = max(0, round((float) $services->sum('remaining_balance'), 2));

            $balance = round($roomBalance + $addiBalance, 2);
            if ($balance <= 0) {
                continue; // only stays with an amount pending
            }

            // Room payments of this stay. A multi-room booking shares its booking id, so keep this room's
            // payments only (plus the rooms the guest was shifted from: those keep the old room number)
            $bookingStays = CheckIn::where(function ($q) use ($ci) {
                $q->whereRaw('1 = 0');
                if (!empty($ci->booking_id)) $q->orWhere('booking_id', $ci->booking_id);
                if (!empty($ci->reservation_id)) $q->orWhere('reservation_id', $ci->reservation_id);
            })->count();
            $stayRooms = [(string) $ci->room_number];
            if ($bookingStays > 1 && !empty($ci->reservation_id)) {
                $stayRooms = array_merge($stayRooms, \App\Models\RoomShift::where('reservation_id', $ci->reservation_id)
                    ->where('new_room_number', $ci->room_number)->pluck('old_room_number')->map(fn ($r) => (string) $r)->all());
            }
            $roomPayments = \App\Models\DayAmountTransaction::where(function ($q) use ($ci) {
                    $q->whereRaw('1 = 0');
                    if (!empty($ci->booking_id)) $q->orWhere('booking_id', $ci->booking_id);
                    if (!empty($ci->reservation_id)) $q->orWhere('reservation_id', $ci->reservation_id);
                })
                ->where(function ($q) use ($advanceTypes) {
                    $q->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), $advanceTypes)
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw('UPPER(adv_type)'), $advanceTypes);
                })
                ->where('old_amount', '>', 0)
                ->when($bookingStays > 1, fn ($q) => $q->whereIn('room_number', $stayRooms))
                ->get();

            $paymentRows = [];
            foreach ($roomPayments as $t) {
                $day = $t->date ?: $t->receipt_date ?: $t->created_at;
                $time = (!empty($t->time) && !in_array(substr((string) $t->time, 0, 8), ['00:00:00', '00:00']))
                    ? substr((string) $t->time, 0, 8)
                    : Carbon::parse($t->created_at)->format('H:i:s');
                $at = Carbon::parse(Carbon::parse($day)->toDateString() . ' ' . $time);
                $mode = strtoupper(trim((string) ($t->old_pay_mode ?: $t->pay_mode ?: '')));
                if ($mode === '' || str_contains($mode, 'ADVANCE')) {
                    $mode = (float) $t->upi > 0 ? 'UPI' : ((float) $t->card > 0 ? 'CARD' : ((float) $t->bank > 0 ? 'BANK' : ((float) $t->cheque > 0 ? 'CHEQUE' : 'CASH')));
                }
                $paymentRows[] = [
                    'type' => ucwords(strtolower((string) ($t->payment_type ?: $t->adv_type ?: 'Room Advance'))),
                    'amount' => round((float) $t->old_amount, 2),
                    'mode' => $mode,
                    'user_name' => strtoupper((string) ($t->user_name ?: $t->tariff_by ?: '')),
                    'date_time' => $at->format('d-m-Y H:i'),
                    'sort_at' => $at->toDateTimeString(),
                ];
            }
            foreach ($services->where('present_paid', '>', 0) as $srv) {
                $at = Carbon::parse($srv->transaction_date ?: $srv->created_at);
                if ($srv->transaction_date && $at->format('H:i:s') === '00:00:00') {
                    $at = Carbon::parse($at->toDateString() . ' ' . Carbon::parse($srv->created_at)->format('H:i:s'));
                }
                $paymentRows[] = [
                    'type' => ucwords(strtolower((string) ($srv->service_name ?: 'Additional Service'))),
                    'amount' => round((float) $srv->present_paid, 2),
                    'mode' => strtoupper((string) ($srv->payment_mode ?: '')),
                    'user_name' => strtoupper((string) ($srv->tariff_by ?: '')),
                    'date_time' => $at->format('d-m-Y H:i'),
                    'sort_at' => $at->toDateTimeString(),
                ];
            }
            usort($paymentRows, fn ($a, $b) => strcmp($b['sort_at'], $a['sort_at']));

            $gross = round((float) $ci->total_gross, 2);
            $payments = round((float) $ci->advance_amt + $addiPaid, 2);
            $listedPayments = round(array_sum(array_column($paymentRows, 'amount')), 2);

            $rows[] = [
                'check_in_id' => $ci->id,
                'room_no' => (string) $ci->room_number,
                'company_name' => (string) ($ci->company_name ?? ''),
                'booking_id' => (string) ($ci->booking_id ?? ''),
                'guest_name' => strtoupper((string) ($ci->check_in_guest_name ?: $ci->booking_guest_name)),
                // check_ins stores these two swapped (booking_type = "CLASSIC AC"); shown the same way as the room chart
                'booking_type' => strtoupper((string) ($ci->room_type ?? '')),
                'room_type' => strtoupper((string) ($ci->booking_type ?? '')),
                'check_in_date' => $fmtDate($ci->check_in_date),
                'check_out_date' => $fmtDate($ci->check_out_date),
                'nights' => (int) ($ci->no_of_nights ?: 1),
                'gross_amt' => $gross,
                'addi_amt' => $addiAmt,
                'total_amt' => round($gross + $addiAmt, 2),
                'payments' => $payments,
                'balance' => $balance,
                'payment_rows' => $paymentRows,
                // The View list must add up to Payments; if a payment was saved without its transaction
                // the difference is reported instead of silently showing wrong totals
                'payments_difference' => round($payments - $listedPayments, 2),
            ];
        }

        return response()->json([
            'data' => $rows,
            'summary' => [
                'total_rooms' => count($rows),
                'gross_amt' => round(array_sum(array_column($rows, 'gross_amt')), 2),
                'addi_amt' => round(array_sum(array_column($rows, 'addi_amt')), 2),
                'total_amt' => round(array_sum(array_column($rows, 'total_amt')), 2),
                'payments' => round(array_sum(array_column($rows, 'payments')), 2),
                'balance' => round(array_sum(array_column($rows, 'balance')), 2),
            ],
        ]);
    }

    /**
     * User report row for the Advance filter: every row whose Advance column shows an amount (Room / Reservation
     * Advance, Extra Person, Early Checkin...). Same value the page shows: a plain "Check In" row carries the
     * stay's total advance internally but shows 0.00 Advance (that advance is on its own Room Advance row).
     */
    private function userReportRowIsAdvance(array $row): bool
    {
        $details = strtoupper(trim((string) ($row['entry_details'] ?? $row['entrey_details'] ?? '')));
        $isCheckInRow = (in_array($details, ['CHECK IN', 'CHECK-IN', 'CHECKIN'])
                || str_starts_with($details, 'CHECK IN (') || str_starts_with($details, 'CHECKIN (') || str_starts_with($details, 'CHECK-IN ('))
            && !str_contains($details, 'ADVANCE');
        if ($isCheckInRow) {
            return false;
        }
        return (float) ($row['advance_amt'] ?? $row['advance'] ?? $row['total_adv'] ?? 0) > 0;
    }

    /**
     * User report row paid in one of the given modes: either the mode's amount column is set,
     * or the row's Pay Mode names it and the row carries a payment / advance.
     */
    private function userReportRowMatchesPayMode(array $row, array $payModes): bool
    {
        $payMode = strtoupper(trim((string) ($row['pay_mode'] ?? $row['payment_mode'] ?? '')));
        $hasAmount = (float) ($row['payment'] ?? $row['payment_amt'] ?? 0) > 0
            || (float) ($row['advance_amt'] ?? $row['advance'] ?? 0) > 0;
        $modeWords = [
            'cash'   => ['CASH'],
            'upi'    => ['UPI', 'GPAY', 'PHONEPE', 'PAYTM'],
            'card'   => ['CARD'],
            'bank'   => ['BANK', 'NEFT', 'RTGS', 'IMPS'],
            'cheque' => ['CHEQUE', 'CHQ'],
            // credit: only rows carrying a credit amount ("Check In (Credit)" labels carry none)
        ];

        foreach ($payModes as $mode) {
            if ((float) ($row[$mode] ?? 0) > 0) {
                return true;
            }
            if ($hasAmount) {
                foreach ($modeWords[$mode] ?? [] as $word) {
                    if (str_contains($payMode, $word)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Delete an entry from User Activity Report by ID or prefixed ID (TX-1, RMS-12, RES-101, CI-CRT-5, etc.)
     */
    public function deleteUserReportEntry(Request $request, $id = null)
    {
        $entryId = $id ?? $request->input('id') ?? $request->input('entry_id');

        if (empty($entryId)) {
            return response()->json(['error' => 'Entry ID is required.'], 400);
        }

        $strId = (string)$entryId;

        // Correctly extract prefix and numeric ID (handles multi-dash IDs like CI-CRT-123, CI-UPD-456)
        $prefix = '';
        $actualId = 0;

        if (preg_match('/^([A-Z0-9]+(?:-[A-Z0-9]+)?)-(\d+)$/i', $strId, $matches)) {
            $prefix = strtoupper($matches[1]);
            $actualId = (int)$matches[2];
        } else {
            $actualId = (int)preg_replace('/[^0-9]/', '', $strId);
            $parts = explode('-', $strId);
            $prefix = strtoupper($parts[0] ?? '');
        }

        $deleted = false;
        $type = 'Unknown';

        try {
            \DB::beginTransaction();

            if (str_starts_with($prefix, 'TX')) {
                $type = 'Transaction';
                $record = \App\Models\DayAmountTransaction::find($actualId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                }
            } elseif (str_starts_with($prefix, 'RMS')) {
                $type = 'Room Master Status';
                $record = \App\Models\RoomMaster::find($actualId);
                if ($record) {
                    $stUpper = strtoupper(trim($record->status ?? ''));
                    if (in_array($stUpper, ['AVAILABLE', 'READY', 'ROOM AVAILABLE', 'AVAILABLE ROOM'])) {
                        $createdTime = $record->created_at;
                        $roomNum = $record->room_number;
                        $query = \App\Models\RoomMaster::where('room_number', $roomNum)
                            ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), [
                                'AVAILABLE', 'READY', 'ROOM AVAILABLE', 'AVAILABLE ROOM'
                            ]);
                        if ($createdTime) {
                            $fromTime = \Carbon\Carbon::parse($createdTime)->subMinutes(2);
                            $toTime = \Carbon\Carbon::parse($createdTime)->addMinutes(2);
                            $query->whereBetween('created_at', [$fromTime, $toTime]);
                        }
                        $query->delete();
                    } else {
                        $record->delete();
                    }
                    $deleted = true;
                }
            } elseif (str_starts_with($prefix, 'RS')) {
                $type = 'Room Shift';
                $record = \App\Models\RoomShift::find($actualId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                }
            } elseif (str_starts_with($prefix, 'RES')) {
                $type = 'Reservation';
                $record = \App\Models\Reservation::find($actualId);
                if ($record) {
                    \App\Models\RoomMaster::where('reservation_id', $record->id)->update([
                        'status' => 'AVAILABLE',
                        'guest_name' => '',
                        'reservation_id' => null
                    ]);
                    $record->delete();
                    $deleted = true;
                }
            } elseif (str_starts_with($prefix, 'CI') || str_starts_with($prefix, 'CO')) {
                $type = 'CheckIn';
                $tx = \App\Models\DayAmountTransaction::find($actualId);
                if ($tx && (str_starts_with($prefix, 'CO') || str_contains($prefix, 'UPD'))) {
                    $tx->delete();
                    $deleted = true;
                    $type = 'Transaction';
                } else {
                    $record = \App\Models\CheckIn::find($actualId);
                    if ($record) {
                        $resId = $record->reservation_id;
                        $record->delete();

                        if ($resId) {
                            \App\Models\RoomWiseLedger::where('reservation_id', $resId)->delete();
                        }
                        $deleted = true;
                    } elseif ($tx) {
                        $tx->delete();
                        $deleted = true;
                        $type = 'Transaction';
                    }
                }
            } elseif (str_starts_with($prefix, 'GAS')) {
                $type = 'Additional Service';
                $record = \App\Models\GuestAdditionalService::find($actualId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                }
            } elseif (str_starts_with($prefix, 'MNT')) {
                $type = 'Maintenance';
                $record = \App\Models\Maintenance::find($actualId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                }
            } else {
                // Search across models if prefix was unrecognized
                $tx = \App\Models\DayAmountTransaction::find($actualId);
                if ($tx) {
                    $tx->delete();
                    $deleted = true;
                    $type = 'Transaction';
                } else {
                    $rms = \App\Models\RoomMaster::find($actualId);
                    if ($rms) {
                        $stUpper = strtoupper(trim($rms->status ?? ''));
                        if (in_array($stUpper, ['AVAILABLE', 'READY', 'ROOM AVAILABLE', 'AVAILABLE ROOM'])) {
                            $createdTime = $rms->created_at;
                            $roomNum = $rms->room_number;
                            $query = \App\Models\RoomMaster::where('room_number', $roomNum)
                                ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), [
                                    'AVAILABLE', 'READY', 'ROOM AVAILABLE', 'AVAILABLE ROOM'
                                ]);
                            if ($createdTime) {
                                $fromTime = \Carbon\Carbon::parse($createdTime)->subMinutes(2);
                                $toTime = \Carbon\Carbon::parse($createdTime)->addMinutes(2);
                                $query->whereBetween('created_at', [$fromTime, $toTime]);
                            }
                            $query->delete();
                        } else {
                            $rms->delete();
                        }
                        $deleted = true;
                        $type = 'Room Master Status';
                    } else {
                        $rs = \App\Models\RoomShift::find($actualId);
                        if ($rs) {
                            $rs->delete();
                            $deleted = true;
                            $type = 'Room Shift';
                        } else {
                            $res = \App\Models\Reservation::find($actualId);
                            if ($res) {
                                $res->delete();
                                $deleted = true;
                                $type = 'Reservation';
                            }
                        }
                    }
                }
            }

            \DB::commit();

            if ($deleted) {
                return response()->json([
                    'success' => true,
                    'message' => "Successfully deleted {$type} entry ({$entryId}) from User Activity Report."
                ], 200);
            } else {
                return response()->json([
                    'success' => false,
                    'error' => "Record with ID {$entryId} not found or already deleted."
                ], 404);
            }
        } catch (\Exception $e) {
            \DB::rollBack();
            return response()->json([
                'success' => false,
                'error' => 'Failed to delete record: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Combines reservation booking name and check-in guest name if both exist and are different.
     */
    /**
     * Guest name of a stay row: the CHECK-IN guest (the person staying) first, the booking guest only when the
     * check-in name is empty. Editing the Booking Guest Name must not rename the guest in the reports.
     * A combined mistake-guest name ("A TO B") is kept as it is.
     */
    private function stayGuestName($bookingName, $checkInName, $resId = null)
    {
        $booking = trim((string) $bookingName);
        if (str_contains(strtoupper($booking), ' TO ') || str_contains($booking, '->')) {
            return $this->resolveCombinedGuestName($booking, $checkInName, $resId);
        }
        return $this->resolveCombinedGuestName($checkInName, $booking, $resId);
    }

    private function resolveCombinedGuestName($name1, $name2 = '', $resId = null)
    {
        $n1 = trim((string)$name1);
        $n2 = trim((string)$name2);

        if (!empty($n1)) {
            return $n1;
        }
        if (!empty($n2)) {
            return $n2;
        }
        if ($resId) {
            $res = \App\Models\Reservation::find($resId);
            if ($res && !empty($res->guest_name)) {
                return trim((string)$res->guest_name);
            }
        }
        return '';
    }

    private function formatMistakeBookingGuestName($guestName, $roomNumber = null, $createdAt = null, $reservationId = null)
    {
        $currentName = trim((string)$guestName);
        if (empty($currentName)) {
            return '';
        }

        if (str_contains(strtoupper($currentName), ' TO ') || str_contains(strtoupper($currentName), ' -> ')) {
            return strtoupper($currentName);
        }

        $oldGuest = null;

        // 1. Try finding from RoomShift table around that creation time or for that room/res
        if ($reservationId) {
            $oldGuest = \App\Models\RoomShift::where('reservation_id', $reservationId)
                ->whereNotNull('guest_name')
                ->where('guest_name', '!=', '')
                ->whereRaw("UPPER(guest_name) NOT LIKE ?", ['%' . strtoupper($currentName) . '%'])
                ->value('guest_name');
        }

        // 2. Try finding from DayAmountTransaction before this transaction time on same room
        if (!$oldGuest && !empty($roomNumber)) {
            $query = DayAmountTransaction::where('room_number', (string)$roomNumber)
                ->whereNotNull('guest_name')
                ->where('guest_name', '!=', '')
                ->whereRaw("UPPER(guest_name) NOT LIKE ?", ['%' . strtoupper($currentName) . '%']);
            if ($createdAt) {
                $query->where('created_at', '<=', $createdAt);
            }
            $prevTx = $query->latest('id')->first();
            if ($prevTx) {
                $oldGuest = $prevTx->guest_name;
            }
        }

        // 3. Try finding from Reservation created before this transaction on same room
        if (!$oldGuest && !empty($roomNumber)) {
            $query = \App\Models\Reservation::where('room_number', 'LIKE', '%' . (string)$roomNumber . '%')
                ->whereNotNull('guest_name')
                ->where('guest_name', '!=', '')
                ->whereRaw("UPPER(guest_name) NOT LIKE ?", ['%' . strtoupper($currentName) . '%']);
            if ($createdAt) {
                $query->where('created_at', '<=', $createdAt);
            }
            $prevRes = $query->latest('id')->first();
            if ($prevRes) {
                $oldGuest = $prevRes->guest_name;
            }
        }

        if ($oldGuest && strtoupper(trim($oldGuest)) !== strtoupper(trim($currentName))) {
            return strtoupper(trim($oldGuest)) . ' TO ' . strtoupper(trim($currentName));
        }

        return strtoupper($currentName);
    }

    private function cleanGuestNameForDisplay($guestName, $statusOrEntryDetails, $roomNumber = null, $createdAt = null, $reservationId = null)
    {
        $name = trim((string)$guestName);
        if (empty($name)) {
            return '';
        }

        $upperStatus = strtoupper(trim((string)$statusOrEntryDetails));
        $isMistakeStatus = str_contains($upperStatus, 'MISTAKE') || str_contains($upperStatus, 'SWITCH');

        if ($isMistakeStatus) {
            if (str_contains(strtoupper($name), ' TO ')) {
                return strtoupper($name);
            }
            if (str_contains(strtoupper($name), ' -> ')) {
                return strtoupper(str_replace(' -> ', ' TO ', $name));
            }

            return $this->formatMistakeBookingGuestName($name, $roomNumber, $createdAt, $reservationId);
        } else {
            if (str_contains(strtoupper($name), ' TO ')) {
                $parts = explode(' TO ', strtoupper($name));
                return trim(end($parts));
            }
            if (str_contains(strtoupper($name), ' -> ')) {
                $parts = explode(' -> ', strtoupper($name));
                return trim(end($parts));
            }
            return strtoupper($name);
        }
    }

    /**
     * Returns exact guest_name from database and formats status entry details with Late Checkout brackets.
     */
    private function formatGuestNameAndDetails($rawGuestName, $defaultEntryDetails, $remarks = '', $txType = '')
    {
        $guestName = trim((string)$rawGuestName);
        $entryDetails = $defaultEntryDetails;

        $upperDetails = strtoupper($entryDetails);
        $combined = strtoupper($remarks . ' ' . $txType);

        if (str_contains($upperDetails, 'EARLY CHECK-IN') || str_contains($upperDetails, 'EARLY CHECK IN') || str_contains($upperDetails, 'EARLY CHECKIN')) {
            if (str_contains($upperDetails, 'ADDITIONAL SERVICE') || str_contains($upperDetails, 'CHARGES')) {
                $entryDetails = 'Early Checkin';
            }
        }

        if (str_contains($upperDetails, 'ROLLBACK') || str_contains($upperDetails, 'ROLL BACK')) {
            $entryDetails = 'Check Out (Roll Back)';
        }
        elseif (str_contains($upperDetails, 'REMOVE') || str_contains($upperDetails, 'REMOVED')) {
            $entryDetails = 'Ch-In (Remove)';
        }
        elseif (str_contains($upperDetails, 'MISTAKE')) {
            $entryDetails = 'Checkin(Mistake Booking)';
        }
        elseif (str_contains($upperDetails, 'TIME UPDATE') || str_contains($upperDetails, 'CHECKOUTTIME')) {
            $entryDetails = 'CH-OUT (TIME UPDATE)';
        }
        // 1. For Check Out entries -> apply Early Checkout / Late Checkout tags if applicable
        elseif (str_contains($upperDetails, 'CHECK OUT') || str_contains($upperDetails, 'CHECKOUT') || str_contains($upperDetails, 'LATE CHECKOUT') || str_contains($upperDetails, 'LATE CHECK OUT')) {
            if (str_contains($upperDetails, 'ROLLBACK') || str_contains($upperDetails, 'ROLL BACK')) {
                $entryDetails = 'Check Out (Roll Back)';
            } elseif (str_contains($upperDetails, 'HOUR') || str_contains($upperDetails, 'DAY USE')) {
                // Day Use / hourly stay: keep its booking type label, e.g. "Check Out (3 Hours)"
                $entryDetails = $defaultEntryDetails;
            } elseif (str_contains($upperDetails, 'EARLY') || str_contains($combined, 'EARLY') || str_contains(strtoupper($guestName), 'EARLY')) {
                $entryDetails = 'Check Out (Early)';
            } elseif (str_contains($upperDetails, 'LATE CHECKOUT') || str_contains($upperDetails, 'LATE CHECK OUT') || str_contains($upperDetails, 'LATE CHECK-OUT') || str_contains($combined, 'LATE CHECK OUT') || str_contains($combined, 'LATE CHECKOUT') || str_contains($combined, 'LATE CHECK-OUT')) {
                $entryDetails = 'Late Checkout';
            } else {
                $entryDetails = 'Check Out';
            }
        }
        // 2. For Check In entries -> apply Day Before or Late Checkin tags
        elseif (str_contains($upperDetails, 'CHECK IN') || str_contains($upperDetails, 'CHECKIN')) {
            $extraTag = '';
            if (str_contains($combined, 'DAY BEFORE') || str_contains($combined, 'DAYBEFORE') || str_contains(strtoupper($guestName), 'DAY BEFORE') || str_contains(strtoupper($guestName), 'DAYBEFORE')) {
                $extraTag = 'Day Before';
            } elseif (str_contains($combined, 'LATE CHECK IN') || str_contains($combined, 'LATE CHECKIN') || str_contains(strtoupper($guestName), 'LATE CHECK IN')) {
                $extraTag = 'Late Checkin';
            }

            if (!empty($extraTag) && !str_contains($entryDetails, '(')) {
                $entryDetails = 'Check In (' . $extraTag . ')';
            }
        }

        return [
            'guest_name' => $guestName,
            'entry_details' => $entryDetails,
        ];
    }

    /**
     * Helper to auto-resolve missing booking_id from CheckIn or Reservation
     */
    private function resolveBookingId($bookingId = null, $checkInId = null, $resId = null, $roomNumber = null, $guestName = null, $phoneNo = null)
    {
        $bId = trim((string)$bookingId);
        if (!empty($bId) && $bId !== '-') {
            return $bId;
        }

        if (!empty($checkInId)) {
            $ciBookingId = CheckIn::where('id', $checkInId)->value('booking_id');
            if (!empty($ciBookingId)) return $ciBookingId;
        }

        if (!empty($resId)) {
            $resBookingId = \App\Models\Reservation::where('id', $resId)->value('booking_id');
            if (!empty($resBookingId)) return $resBookingId;

            $ciBookingId = CheckIn::where('reservation_id', $resId)->whereNotNull('booking_id')->where('booking_id', '!=', '')->value('booking_id');
            if (!empty($ciBookingId)) return $ciBookingId;
        }

        if (!empty($roomNumber)) {
            $rmStr = trim((string)$roomNumber);
            $gNameStr = trim((string)$guestName);
            $pNoStr = trim((string)$phoneNo);

            if (!empty($gNameStr) || !empty($pNoStr)) {
                $ci = CheckIn::where('room_number', $rmStr)
                    ->where(function($q) use ($gNameStr, $pNoStr) {
                        if (!empty($gNameStr)) {
                            $q->where('check_in_guest_name', 'LIKE', '%' . $gNameStr . '%')
                              ->orWhere('booking_guest_name', 'LIKE', '%' . $gNameStr . '%');
                        }
                        if (!empty($pNoStr)) {
                            $q->orWhere('guest_phone_no', 'LIKE', '%' . $pNoStr . '%')
                              ->orWhere('booking_phone_no', 'LIKE', '%' . $pNoStr . '%');
                        }
                    })
                    ->whereNotNull('booking_id')
                    ->where('booking_id', '!=', '')
                    ->latest()
                    ->first();

                if ($ci && !empty($ci->booking_id)) {
                    return $ci->booking_id;
                }

                $res = \App\Models\Reservation::where('room_number', 'LIKE', '%' . $rmStr . '%')
                    ->where(function($q) use ($gNameStr, $pNoStr) {
                        if (!empty($gNameStr)) {
                            $q->where('guest_name', 'LIKE', '%' . $gNameStr . '%');
                        }
                        if (!empty($pNoStr)) {
                            $q->orWhere('phone_no', 'LIKE', '%' . $pNoStr . '%');
                        }
                    })
                    ->whereNotNull('booking_id')
                    ->where('booking_id', '!=', '')
                    ->latest()
                    ->first();

                if ($res && !empty($res->booking_id)) {
                    return $res->booking_id;
                }
            }

            // Fallback lookup by room_number only
            $ciFallback = CheckIn::where('room_number', $rmStr)
                ->whereNotNull('booking_id')
                ->where('booking_id', '!=', '')
                ->latest()
                ->first();
            if ($ciFallback && !empty($ciFallback->booking_id)) {
                return $ciFallback->booking_id;
            }

            $resFallback = \App\Models\Reservation::where('room_number', 'LIKE', '%' . $rmStr . '%')
                ->whereNotNull('booking_id')
                ->where('booking_id', '!=', '')
                ->latest()
                ->first();
            if ($resFallback && !empty($resFallback->booking_id)) {
                return $resFallback->booking_id;
            }
        }

        return '';
    }

    /**
     * Helper to sanitize and auto-resolve 'SELF' or missing user_name
     */
    private function sanitizeUserName($userName = null, $checkInId = null, $resId = null, $roomNumber = null)
    {
        $raw = $this->resolveRawUserName($userName, $checkInId, $resId, $roomNumber);
        return $this->normalizeUserName($raw);
    }

    private function resolveRawUserName($userName = null, $checkInId = null, $resId = null, $roomNumber = null)
    {
        $uName = trim((string)$userName);
        if (!empty($uName) && strtoupper($uName) !== 'SELF' && strtoupper($uName) !== 'N/A') {
            return $uName;
        }

        if (!empty($checkInId)) {
            $ciUser = CheckIn::where('id', $checkInId)->value('tariff_by');
            if (!empty($ciUser) && strtoupper(trim($ciUser)) !== 'SELF') {
                return trim($ciUser);
            }
        }

        if (!empty($resId)) {
            $resUser = \App\Models\Reservation::where('id', $resId)->value('tariff_by');
            if (!empty($resUser) && strtoupper(trim($resUser)) !== 'SELF') {
                return trim($resUser);
            }
        }

        if (!empty($roomNumber)) {
            $rmStr = trim((string)$roomNumber);
            $ciUser = CheckIn::where('room_number', $rmStr)
                ->whereNotNull('tariff_by')
                ->where('tariff_by', '!=', '')
                ->where('tariff_by', '!=', 'SELF')
                ->latest()
                ->value('tariff_by');
            if (!empty($ciUser)) {
                return trim($ciUser);
            }

            $resUser = \App\Models\Reservation::where('room_number', 'LIKE', '%' . $rmStr . '%')
                ->whereNotNull('tariff_by')
                ->where('tariff_by', '!=', '')
                ->where('tariff_by', '!=', 'SELF')
                ->latest()
                ->value('tariff_by');
            if (!empty($resUser)) {
                return trim($resUser);
            }
        }

        $authUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : null;
        return $authUser ?: 'ADMIN';
    }

    private function normalizeUserName($userName)
    {
        if (empty($userName)) {
            return '';
        }
        $name = trim($userName);

        static $userMap = null;
        if ($userMap === null) {
            $userMap = [];
            try {
                $allUsers = \App\Models\User::all();
                foreach ($allUsers as $u) {
                    $un = strtoupper(trim($u->username ?? ''));
                    $nm = strtoupper(trim($u->name ?? ''));
                    if ($un) {
                        $userMap[$un] = $u->username;
                        $userMap[$nm] = $u->username;
                        $firstWordUn = explode(' ', $un)[0];
                        if ($firstWordUn) {
                            $userMap[$firstWordUn] = $u->username;
                        }
                        $firstWordNm = explode(' ', $nm)[0];
                        if ($firstWordNm) {
                            $userMap[$firstWordNm] = $u->username;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Fallback
            }
        }

        $upperName = strtoupper($name);

        if (isset($userMap[$upperName])) {
            return $userMap[$upperName];
        }

        $firstWord = explode(' ', $upperName)[0];
        if (isset($userMap[$firstWord])) {
            return $userMap[$firstWord];
        }

        return $name;
    }

    /**
     * Upload Old Summary Report from Excel (.xls, .xlsx, .csv)
     * POST /api/reports/old-summary-report/upload
     */
    public function uploadOldSummaryReport(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt',
        ]);

        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());

        try {
            $rows = [];
            if (class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
                try {
                    $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file->getPathname());
                    $sheet = $spreadsheet->getActiveSheet();
                    $rows = $sheet->toArray(null, true, true, true);
                } catch (\Throwable $t) {
                    $rows = [];
                }
            }

            // Fallback for CSV/TXT if PhpOffice was unable to parse
            if (empty($rows) && ($extension === 'csv' || $extension === 'txt')) {
                if (($handle = fopen($file->getPathname(), "r")) !== FALSE) {
                    $lineNum = 1;
                    while (($data = fgetcsv($handle, 10000, ",")) !== FALSE) {
                        $rowMap = [];
                        $colIdx = 'A';
                        foreach ($data as $val) {
                            $rowMap[$colIdx] = $val;
                            $colIdx++;
                        }
                        $rows[$lineNum] = $rowMap;
                        $lineNum++;
                    }
                    fclose($handle);
                }
            }

            if (empty($rows) || count($rows) < 2) {
                return response()->json(['success' => false, 'message' => 'File is empty or could not be read properly.'], 422);
            }

            $headerRow = array_shift($rows);
            $headers = [];
            foreach ($headerRow as $colKey => $hName) {
                $clean = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower((string)$hName)), '_');
                if (!empty($clean)) {
                    $headers[$colKey] = $clean;
                }
            }

            if (empty($headers)) {
                return response()->json(['error' => 'No valid header columns found in Excel.'], 422);
            }

            // Map header names to model columns
            $columnMap = [
                'invoice_no' => 'invoice_no',
                'inv_no' => 'invoice_no',
                'invoice' => 'invoice_no',
                'bill_no' => 'invoice_no',
                'guest_name' => 'guest_name',
                'name' => 'guest_name',
                'customer_name' => 'guest_name',
                'guest' => 'guest_name',
                'room_f' => 'room_no',
                'room_no' => 'room_no',
                'room_number' => 'room_no',
                'room' => 'room_no',
                'r_no' => 'room_no',
                'company_nam' => 'company_name',
                'company_name' => 'company_name',
                'company' => 'company_name',
                'ota' => 'company_name',
                'booking_id' => 'booking_id',
                'b_id' => 'booking_id',
                'booking' => 'booking_id',
                'phone_no' => 'phone_no',
                'phone_number' => 'phone_no',
                'phone' => 'phone_no',
                'mobile' => 'phone_no',
                'mobile_no' => 'phone_no',
                'check_in_date' => 'check_in_date',
                'checkin_date' => 'check_in_date',
                'check_in_dt' => 'check_in_date',
                'checkin_dt' => 'check_in_date',
                'chk_in' => 'check_in_date',
                'chk_in_dt' => 'check_in_date',
                'c_in_dt' => 'check_in_date',
                'c_in_date' => 'check_in_date',
                'cin_dt' => 'check_in_date',
                'cin_date' => 'check_in_date',
                'in_dt' => 'check_in_date',
                'in_date' => 'check_in_date',
                'check_in' => 'check_in_date',
                'c_in_ti' => 'check_in_time',
                'c_in_tim' => 'check_in_time',
                'c_in_time' => 'check_in_time',
                'check_in_time' => 'check_in_time',
                'checkin_time' => 'check_in_time',
                'cin_ti' => 'check_in_time',
                'cin_tim' => 'check_in_time',
                'cin_time' => 'check_in_time',
                'chk_in_tim' => 'check_in_time',
                'chk_in_time' => 'check_in_time',
                'in_tim' => 'check_in_time',
                'in_time' => 'check_in_time',
                'check_out_date' => 'check_out_date',
                'checkout_date' => 'check_out_date',
                'check_out_dt' => 'check_out_date',
                'checkout_dt' => 'check_out_date',
                'chk_out' => 'check_out_date',
                'chk_out_dt' => 'check_out_date',
                'c_out_dt' => 'check_out_date',
                'c_out_date' => 'check_out_date',
                'cout_dt' => 'check_out_date',
                'cout_date' => 'check_out_date',
                'out_dt' => 'check_out_date',
                'out_date' => 'check_out_date',
                'check_out' => 'check_out_date',
                'c_out_t' => 'check_out_time',
                'c_out_ti' => 'check_out_time',
                'c_out_tim' => 'check_out_time',
                'c_out_time' => 'check_out_time',
                'check_out_time' => 'check_out_time',
                'checkout_time' => 'check_out_time',
                'cout_t' => 'check_out_time',
                'cout_tim' => 'check_out_time',
                'cout_time' => 'check_out_time',
                'chk_out_tim' => 'check_out_time',
                'chk_out_time' => 'check_out_time',
                'out_tim' => 'check_out_time',
                'out_time' => 'check_out_time',
                'persons' => 'persons',
                'no_of_guests' => 'persons',
                'pax' => 'persons',
                'no_of_pax' => 'persons',
                'guests' => 'persons',
                'person' => 'persons',
                'room_type' => 'room_type',
                'booking_type' => 'booking_type',
                'food_pl' => 'food_plan',
                'food_plan' => 'food_plan',
                'ep_cp_plan' => 'food_plan',
                'charges' => 'charges',
                'room_charges' => 'charges',
                'tariff' => 'charges',
                'rate' => 'charges',
                'night' => 'nights',
                'nights' => 'nights',
                'no_of_nights' => 'nights',
                'total_charges' => 'total_charges',
                'total_re' => 'total_gross',
                'total_rent' => 'total_gross',
                'total_gross' => 'total_gross',
                'gross' => 'total_gross',
                'total' => 'total_gross',
                'total_t' => 'total_tax',
                'total_tax' => 'total_tax',
                'tax' => 'total_tax',
                'tax_amount' => 'total_tax',
                'tax_amt' => 'total_tax',
                'total_invoi' => 'total_invoice',
                'total_invoice' => 'total_invoice',
                'net_amount' => 'total_invoice',
                't_adv_a' => 'total_adv',
                't_adv_amt' => 'total_adv',
                't_adv' => 'total_adv',
                'total_adv' => 'total_adv',
                'advance' => 'total_adv',
                'adv' => 'total_adv',
                'check_out_p' => 'balance_amt',
                'check_out_pay' => 'balance_amt',
                'balance_amt' => 'balance_amt',
                'balance' => 'balance_amt',
                'advance_payment_details' => 'advance_payment_details',
                'addl_to' => 'additional_services_details',
                'addl_total' => 'additional_services_details',
                'additional_services_details' => 'additional_services_details',
                'cash' => 'cash',
                'upi' => 'upi',
                'card' => 'card',
                'cheque' => 'cheque',
                'bank' => 'bank',
                'credit' => 'credit',
                'btc' => 'credit',
                'bill_to_company' => 'credit',
                'btc_amount' => 'credit',
                'btc_amt' => 'credit',
                'credit_btc' => 'credit',
                'refund_amou' => 'refund',
                'refund_amount' => 'refund',
                'refund_amt' => 'refund',
                'refund' => 'refund',
                'pay_mode' => 'pay_mode',
                'payment_mode' => 'pay_mode',
                'user_name' => 'user_name',
                'username' => 'user_name',
                'user' => 'user_name',
                'created_by' => 'user_name',
                'createdby' => 'user_name',
                'op_user' => 'user_name',
                'operator' => 'user_name',
                'staff' => 'user_name',
                'receptionist' => 'user_name',
                'biller' => 'user_name',
                'cashier' => 'user_name',
                'reference' => 'reference',
                'referance' => 'reference',
                'ref' => 'reference',
                'ref_no' => 'reference',
                'reference_no' => 'reference',
                'referance_no' => 'reference',
                'remark' => 'remark',
                'remarks' => 'remark',
                'note' => 'remark',
                'notes' => 'remark',
                'comment' => 'remark',
                'comments' => 'remark',
            ];

            $imported = 0;
            $skipped = 0;
            $errors = [];

            foreach ($rows as $rowIndex => $row) {
                $recordData = [];
                $extraData = [];

                foreach ($headers as $colKey => $hName) {
                    $val = trim((string)($row[$colKey] ?? ''));

                    if (isset($columnMap[$hName])) {
                        $dbCol = $columnMap[$hName];
                        $recordData[$dbCol] = $val;
                    } elseif (preg_match('/refer/i', $hName)) {
                        $recordData['reference'] = $val;
                    } elseif (preg_match('/user|staff|operator|cashier|biller|created_by/i', $hName)) {
                        $recordData['user_name'] = $val;
                    } elseif (preg_match('/remark|comment|notes?/i', $hName)) {
                        $recordData['remark'] = $val;
                    } else {
                        $extraData[$hName] = $val;
                    }
                }

                if (empty($recordData) && empty($extraData)) {
                    $skipped++;
                    continue;
                }

                // Smart company extraction from booking_id or credit_company if company_name is TREEBO, empty, or '-'
                $compVal = trim((string)($recordData['company_name'] ?? ''));
                $bIdVal = trim((string)($recordData['booking_id'] ?? ''));

                $extractedComp = '';
                if (preg_match('/AGODA/i', $bIdVal)) {
                    $extractedComp = 'AGODA';
                } elseif (preg_match('/MAKEMYTRIP/i', $bIdVal)) {
                    $extractedComp = 'MAKEMYTRIP';
                } elseif (preg_match('/BOOKING/i', $bIdVal)) {
                    $extractedComp = 'BOOKING.COM';
                } elseif (preg_match('/CLEARTRIP/i', $bIdVal)) {
                    $extractedComp = 'CLEARTRIP';
                } elseif (preg_match('/GOIBIBO/i', $bIdVal)) {
                    $extractedComp = 'GOIBIBO';
                } elseif (preg_match('/TRAVELPLUS|TMC/i', $bIdVal)) {
                    $extractedComp = 'TRAVELPLUS';
                } elseif (preg_match('/BREVISTAY/i', $bIdVal)) {
                    $extractedComp = 'BREVISTAY';
                } elseif (preg_match('/WALK\s*IN|WLK/i', $bIdVal)) {
                    $extractedComp = 'WALKIN';
                }

                if (!empty($extractedComp) && ($compVal === 'TREEBO' || empty($compVal) || $compVal === '-')) {
                    $recordData['company_name'] = $extractedComp;
                } elseif (empty($compVal) || $compVal === '-') {
                    $recordData['company_name'] = !empty($extraData['credit_company']) ? $extraData['credit_company'] : 'WALKIN';
                }

                try {
                    // Date parsing
                    foreach (['check_in_date', 'check_out_date'] as $dateCol) {
                        if (isset($recordData[$dateCol]) && !empty($recordData[$dateCol])) {
                            $rawDate = trim((string)$recordData[$dateCol]);
                            if (is_numeric($rawDate)) {
                                $recordData[$dateCol] = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float)$rawDate)->format('Y-m-d');
                            } else {
                                $cleanDate = str_replace('/', '-', $rawDate);
                                if (preg_match('/^\d{1,2}-\d{1,2}-\d{4}$/', $cleanDate)) {
                                    $recordData[$dateCol] = Carbon::createFromFormat('d-m-Y', $cleanDate)->format('Y-m-d');
                                } elseif (preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $cleanDate)) {
                                    $recordData[$dateCol] = Carbon::createFromFormat('Y-m-d', $cleanDate)->format('Y-m-d');
                                } else {
                                    $recordData[$dateCol] = Carbon::parse($cleanDate)->format('Y-m-d');
                                }
                            }
                        }
                    }

                    // Time parsing
                    foreach (['check_in_time', 'check_out_time'] as $timeCol) {
                        if (isset($recordData[$timeCol]) && !empty($recordData[$timeCol])) {
                            $rawTime = trim((string)$recordData[$timeCol]);
                            if (is_numeric($rawTime) && (float)$rawTime < 1) {
                                $recordData[$timeCol] = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float)$rawTime)->format('H:i:s');
                            } else {
                                $recordData[$timeCol] = date('H:i:s', strtotime($rawTime));
                            }
                        }
                    }

                    // Float & Int casts
                    foreach (['charges', 'total_charges', 'total_gross', 'total_tax', 'total_invoice', 'total_adv', 'balance_amt', 'cash', 'upi', 'card', 'cheque', 'bank', 'credit', 'refund'] as $numCol) {
                        if (isset($recordData[$numCol])) {
                            $recordData[$numCol] = (float) str_replace(',', '', $recordData[$numCol]);
                        }
                    }
                    foreach (['persons', 'nights'] as $intCol) {
                        if (isset($recordData[$intCol])) {
                            $recordData[$intCol] = (int) $recordData[$intCol];
                        }
                    }

                    if (!empty($extraData)) {
                        $recordData['extra_data'] = $extraData;
                    }

                    \App\Models\OldSummaryReport::create($recordData);
                    $imported++;
                } catch (\Exception $e) {
                    $skipped++;
                    $errors[] = 'Row ' . ($rowIndex + 2) . ': ' . $e->getMessage();
                }
            }

            return response()->json([
                'success' => true,
                'message' => "Old Summary Report import completed! {$imported} records imported, {$skipped} skipped.",
                'imported' => $imported,
                'skipped' => $skipped,
                'errors' => array_slice($errors, 0, 10),
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to read Excel file: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get Old Summary Report with filtering & totals
     * GET /api/reports/old-summary-report
     */
    public function oldSummaryReport(Request $request)
    {
        $query = \App\Models\OldSummaryReport::query();

        // Date range filters
        if ($request->filled('this_month') && ($request->this_month == 'true' || $request->this_month == 1)) {
            $fromDate = Carbon::now()->startOfMonth()->format('Y-m-d');
            $toDate = Carbon::now()->endOfMonth()->format('Y-m-d');
            $query->whereBetween('check_out_date', [$fromDate, $toDate]);
        } elseif ($request->filled('today') && ($request->today == 'true' || $request->today == 1)) {
            $date = Carbon::today()->format('Y-m-d');
            $query->where(function($q) use ($date) {
                $q->whereDate('check_out_date', $date)
                  ->orWhereDate('check_in_date', $date)
                  ->orWhereDate('created_at', $date);
            });
        } elseif ($request->filled('date')) {
            $date = $request->date;
            $query->where(function($q) use ($date) {
                $q->whereDate('check_out_date', $date)
                  ->orWhereDate('check_in_date', $date)
                  ->orWhereDate('created_at', $date);
            });
        } elseif ($request->filled('from_date') && $request->filled('to_date')) {
            $query->where(function($q) use ($request) {
                $q->whereBetween('check_out_date', [$request->from_date, $request->to_date])
                  ->orWhereBetween('check_in_date', [$request->from_date, $request->to_date])
                  ->orWhereBetween('created_at', [$request->from_date . ' 00:00:00', $request->to_date . ' 23:59:59']);
            });
        }

        // Search filter
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('guest_name', 'LIKE', "%{$search}%")
                  ->orWhere('phone_no', 'LIKE', "%{$search}%")
                  ->orWhere('booking_id', 'LIKE', "%{$search}%")
                  ->orWhere('room_no', 'LIKE', "%{$search}%")
                  ->orWhere('invoice_no', 'LIKE', "%{$search}%")
                  ->orWhere('company_name', 'LIKE', "%{$search}%")
                  ->orWhere('user_name', 'LIKE', "%{$search}%");
            });
        }

        // Compute aggregate sums directly in DB query for maximum speed
        $aggregates = (clone $query)->selectRaw('
            COUNT(*) as total_count,
            COALESCE(SUM(total_gross), 0) as total_gross,
            COALESCE(SUM(total_tax), 0) as total_tax,
            COALESCE(SUM(total_invoice), 0) as total_invoice,
            COALESCE(SUM(total_adv), 0) as total_adv,
            COALESCE(SUM(cash), 0) as cash,
            COALESCE(SUM(upi), 0) as upi,
            COALESCE(SUM(card), 0) as card,
            COALESCE(SUM(cheque), 0) as cheque,
            COALESCE(SUM(bank), 0) as bank,
            COALESCE(SUM(credit), 0) as credit,
            COALESCE(SUM(refund), 0) as refund
        ')->first();

        $summary = [
            'total_gross' => round((float)($aggregates->total_gross ?? 0), 2),
            'total_tax' => round((float)($aggregates->total_tax ?? 0), 2),
            'total_invoice' => round((float)($aggregates->total_invoice ?? 0), 2),
            'total_adv' => round((float)($aggregates->total_adv ?? 0), 2),
            'cash' => round((float)($aggregates->cash ?? 0), 2),
            'upi' => round((float)($aggregates->upi ?? 0), 2),
            'card' => round((float)($aggregates->card ?? 0), 2),
            'cheque' => round((float)($aggregates->cheque ?? 0), 2),
            'bank' => round((float)($aggregates->bank ?? 0), 2),
            'credit' => round((float)($aggregates->credit ?? 0), 2),
            'refund' => round((float)($aggregates->refund ?? 0), 2),
        ];

        $totalRecords = (int)($aggregates->total_count ?? 0);

        // Check if user requested all or paginated
        $perPageParam = $request->input('per_page');
        if ($perPageParam === 'all' || $request->input('paginate') === 'false') {
            $records = $query->orderBy('id', 'desc')->get();
            return response()->json([
                'success' => true,
                'count' => $records->count(),
                'total_records' => $totalRecords,
                'summary' => $summary,
                'data' => $records,
            ]);
        }

        $perPage = (int) ($perPageParam ?? 50);
        if ($perPage <= 0) $perPage = 50;

        $paginated = $query->orderBy('id', 'desc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'count' => $paginated->count(),
            'total_records' => $totalRecords,
            'current_page' => $paginated->currentPage(),
            'last_page' => $paginated->lastPage(),
            'per_page' => $paginated->perPage(),
            'summary' => $summary,
            'data' => $paginated->items(),
        ]);
    }

    /**
     * Delete an entry or clear Old Summary Report
     * DELETE /api/reports/old-summary-report/{id?}
     */
    public function deleteOldSummaryReportEntry(Request $request, $id = null)
    {
        $entryId = $id ?? $request->input('id');

        if ($entryId === 'all' || $request->input('clear_all') == true) {
            \App\Models\OldSummaryReport::truncate();
            return response()->json(['success' => true, 'message' => 'All Old Summary Report entries cleared successfully.']);
        }

        if ($entryId) {
            $record = \App\Models\OldSummaryReport::find($entryId);
            if (!$record) {
                return response()->json(['error' => 'Record not found'], 404);
            }
            $record->delete();
            return response()->json(['success' => true, 'message' => 'Record deleted successfully.']);
        }

        return response()->json(['error' => 'Entry ID or clear_all is required.'], 400);
    }

    /**
     * Month Wise Business Report & Company Gross Matrix
     * GET /api/reports/month-wise-business-report
     */
    /**
     * ARR report: stays whose check-in date falls in the range (month or from/to).
     * Online = companies without WALKIN in the name, Walk-in = WALKIN kinds (WALKIN, TREEBO-WALKIN...).
     * ARR = room tariff (without tax) / room nights. Hourly / Day Use stays are listed
     * apart and kept out of the ARR, and HOUSE GUEST (no charge) is left out.
     */
    public function arrReport(Request $request)
    {
        $from = $request->get('from');
        $to = $request->get('to');
        if (empty($from) || empty($to)) {
            $ym = $request->get('month', date('Y-m')); // 2026-12
            $from = date('Y-m-01', strtotime($ym . '-01'));
            $to = date('Y-m-t', strtotime($ym . '-01'));
        }

        $rows = \App\Models\CheckIn::query()
            ->whereBetween('check_in_date', [$from, $to])
            ->orderBy('check_in_date')->orderBy('check_in_time')
            ->get(['id', 'company_name', 'booking_guest_name', 'check_in_guest_name', 'booking_phone_no', 'guest_phone_no',
                   'booking_id', 'room_number', 'room_type', 'check_in_date', 'check_out_date', 'no_of_nights',
                   'no_of_guests', 'room_charges', 'total_charges', 'status']);

        $out = [];
        foreach ($rows as $r) {
            $company = strtoupper(trim((string) $r->company_name)) ?: 'WALKIN';
            $key = preg_replace('/[^A-Z]/', '', $company);
            if (str_contains($key, 'HOUSEGUEST')) continue; // free stay, no tariff

            $stay = strtoupper(trim((string) $r->room_type));
            $hourly = $stay !== '' && $stay !== 'MULTIPLE DAY';
            $nights = max(1, (int) $r->no_of_nights);
            $tariff = (float) $r->room_charges;
            $total = (float) $r->total_charges > 0 ? (float) $r->total_charges : $tariff * $nights;

            $out[] = [
                'id' => $r->id,
                'group' => $hourly ? 'HOURLY' : (str_contains($key, 'WALKIN') ? 'WALKIN' : 'ONLINE'),
                'company_name' => $company,
                'stay_type' => $stay ?: 'MULTIPLE DAY',
                'guest_name' => $r->check_in_guest_name ?: $r->booking_guest_name,
                'phone' => $r->guest_phone_no ?: $r->booking_phone_no,
                'booking_id' => $r->booking_id,
                'room_number' => $r->room_number,
                'check_in_date' => $r->check_in_date,
                'check_out_date' => $r->check_out_date,
                'pax' => (int) $r->no_of_guests,
                'tariff' => round($tariff, 2),
                'days' => $hourly ? 0 : $nights,
                'total' => round($total, 2),
                'status' => $r->status,
            ];
        }

        return response()->json(['from' => $from, 'to' => $to, 'rows' => $out]);
    }

    public function monthWiseBusinessReport(Request $request)
    {
        $year = $request->get('year', date('Y'));
        $month = $request->get('month'); // e.g. '01', 'Jan', '2024-01'
        if (empty($month)) {
            if ((string)$year === date('Y')) {
                $month = date('M');
            }
        }
        $from = $request->get('from');
        $to = $request->get('to');

        $unifiedRecords = [];

        // 1. Fetch from OldSummaryReport
        $oldQuery = \App\Models\OldSummaryReport::query();
        if (!empty($from) && !empty($to)) {
            $oldQuery->whereBetween('check_in_date', [$from, $to]);
        } elseif (!empty($year)) {
            $oldQuery->whereYear('check_in_date', $year);
        }
        $oldRecords = $oldQuery->get();

        foreach ($oldRecords as $row) {
            $cDate = $row->check_in_date;
            if (empty($cDate)) continue;

            $extra = is_array($row->extra_data) ? $row->extra_data : [];
            $comp = !empty($row->company_name) ? trim($row->company_name) : '';
            if (empty($comp) && is_array($extra)) {
                $comp = !empty($extra['credit_company']) ? trim($extra['credit_company']) : (!empty($extra['credit_compan']) ? trim($extra['credit_compan']) : '');
            }
            if (empty($comp)) {
                $comp = 'WALKIN';
            }
            $comp = strtoupper($comp);

            $tariff = (float) $row->charges;
            $tax = (float) $row->total_tax;
            $gross = (float) $row->total_gross;
            if ($gross == 0 && ($tariff > 0 || $tax > 0)) {
                $gross = $tariff + $tax;
            }
            if ($tariff == 0 && $gross > 0) {
                $tariff = max(0, $gross - $tax);
            }

            $commission = 0;
            if (isset($extra['total_commission']) && is_numeric($extra['total_commission'])) {
                $commission = (float) $extra['total_commission'];
            } elseif (isset($extra['commission']) && is_numeric($extra['commission'])) {
                $commission = (float) $extra['commission'];
            }

            $unifiedRecords[] = [
                'company_name' => $comp,
                'check_in_date' => $cDate,
                'tariff' => $tariff,
                'tax' => $tax,
                'gross' => $gross,
                'nights' => (int) ($row->nights ?: 1),
                'commission' => $commission,
                'additional_service' => 0,
                'total_gross' => $gross,
            ];
        }

        // 2. Fetch from live CheckIn table (Entries added only upon Checkout)
        $checkInQuery = \App\Models\CheckIn::query()
            ->whereIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT', 'COMPLETED', 'Completed', 'CHECK OUT', 'Check Out', 'Checkout', 'checked-out', 'completed']);
            
        if (!empty($from) && !empty($to)) {
            $checkInQuery->where(function($q) use ($from, $to) {
                $q->whereBetween('check_in_date', [$from, $to])
                  ->orWhereBetween('check_out_date', [$from, $to])
                  ->orWhereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59']);
            });
        } elseif (!empty($year)) {
            $checkInQuery->where(function($q) use ($year) {
                $q->whereYear('check_in_date', $year)
                  ->orWhereYear('check_out_date', $year)
                  ->orWhereYear('created_at', $year);
            });
        }

        $checkIns = $checkInQuery->get();

        // OTA Commission Structure map
        $otaComms = \App\Models\OtaCommissionStructure::all()->keyBy(function($item) {
            return strtoupper(trim($item->company_name));
        });

        foreach ($checkIns as $ci) {
            // Determine relevant date (use check_out_date if checked out, or check_in_date, or created_at)
            $cDate = !empty($ci->check_out_date) ? $ci->check_out_date : (!empty($ci->check_in_date) ? $ci->check_in_date : substr((string)$ci->created_at, 0, 10));
            if (empty($cDate)) continue;

            // Company resolution for CheckIn
            $comp = !empty($ci->company_name) ? trim($ci->company_name) : '';
            $company = !empty($comp) ? strtoupper($comp) : 'WALKIN';

            $gross = (float) ($ci->total_gross > 0 ? $ci->total_gross : ($ci->total_invoice > 0 ? $ci->total_invoice : ($ci->room_charges * ($ci->no_of_nights ?: 1))));
            $tax = (float) ($ci->total_tax ?: 0);
            $tariff = (float) ($ci->charges > 0 ? $ci->charges : max(0, $gross - $tax));

            // Compute commission if available
            $commission = 0;
            if ($ci->inv_commission !== null) {
                // commission edited on the Invoice Modification page for this record
                $commission = round((float) $ci->inv_commission, 2);
            } elseif (isset($otaComms[$company])) {
                $commItem = $otaComms[$company];
                $pct = (float) ($commItem->commission_percentage ?: 0);
                if ($pct > 0) {
                    $commission = round(($gross * $pct) / 100, 2);
                }
            }

            // Fetch Additional Services total
            $addlTotal = (float) \App\Models\GuestAdditionalService::where(function ($q) use ($ci) {
                $q->where('check_in_id', $ci->id);
                if ($ci->reservation_id) {
                    $q->orWhere('reservation_id', $ci->reservation_id);
                }
            })->sum('present_paid');

            $unifiedRecords[] = [
                'company_name' => $company,
                'check_in_date' => $cDate,
                'tariff' => $tariff,
                'tax' => $tax,
                'gross' => $gross,
                'nights' => (int) ($ci->no_of_nights ?: 1),
                'commission' => $commission,
                'additional_service' => $addlTotal,
                'total_gross' => $gross + $addlTotal,
            ];
        }

        // 1. Matrix: Month Wise Business Gross Report (Company Name vs Months)
        $companyGrossMatrix = [];
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $monthlyTotals = [];
        foreach ($months as $m) {
            $monthlyTotals[$m] = 0;
        }

        // 2. Breakdown: Month Wise Business Report (Tariff, Tax, Gross, Commission, Net Rate, Additional Service, Total Gross)
        $companyBreakdown = [];

        foreach ($unifiedRecords as $row) {
            $company = $row['company_name'];
            $cDate = $row['check_in_date'];
            $time = strtotime($cDate);
            if (!$time) continue;

            $recordYear = date('Y', $time);
            if (!empty($year) && (string)$recordYear !== (string)$year) {
                continue;
            }

            $monthKey = date('M', $time); // Jan, Feb, Mar...

            $tariff = (float) $row['tariff'];
            $tax = (float) $row['tax'];
            $gross = (float) $row['gross'];
            $commission = (float) $row['commission'];
            $netRate = $gross - $commission;
            $addl = (float) ($row['additional_service'] ?? 0);
            $rowTotalGross = (float) ($row['total_gross'] ?? ($gross + $addl));

            // Matrix aggregation
            if (!isset($companyGrossMatrix[$company])) {
                $companyGrossMatrix[$company] = [
                    'company_name' => $company,
                ];
                foreach ($months as $m) {
                    $companyGrossMatrix[$company][$m] = 0;
                }
                $companyGrossMatrix[$company]['total'] = 0;
            }

            if (isset($companyGrossMatrix[$company][$monthKey])) {
                $companyGrossMatrix[$company][$monthKey] += $gross;
                $companyGrossMatrix[$company]['total'] += $gross;
                $monthlyTotals[$monthKey] += $gross;
            }

            // Breakdown aggregation (filtered if month is requested)
            $includeInBreakdown = true;
            if (!empty($month)) {
                $mTime = strtotime($month . ' 1');
                $targetMonthKey = $mTime ? date('M', $mTime) : $month;
                $monthNum = (int) date('m', $time);
                $targetMonthNum = is_numeric($month) ? (int)$month : ($mTime ? (int)date('m', $mTime) : 0);

                if (strcasecmp($month, $monthKey) !== 0 && 
                    strcasecmp($targetMonthKey, $monthKey) !== 0 && 
                    ($targetMonthNum === 0 || $targetMonthNum !== $monthNum)) {
                    $includeInBreakdown = false;
                }
            }

            if ($includeInBreakdown) {
                if (!isset($companyBreakdown[$company])) {
                    $companyBreakdown[$company] = [
                        'company_name' => $company,
                        'tariff' => 0,
                        'tax' => 0,
                        'gross' => 0,
                        'nights' => 0,
                        'commission' => 0,
                        'net_rate' => 0,
                        'additional_service' => 0,
                        'total_gross' => 0,
                    ];
                }

                $companyBreakdown[$company]['tariff'] += $tariff;
                $companyBreakdown[$company]['tax'] += $tax;
                $companyBreakdown[$company]['gross'] += $gross;
                $companyBreakdown[$company]['nights'] += (int) ($row['nights'] ?? 1);
                $companyBreakdown[$company]['commission'] += $commission;
                $companyBreakdown[$company]['net_rate'] += $netRate;
                $companyBreakdown[$company]['additional_service'] += $addl;
                $companyBreakdown[$company]['total_gross'] += $rowTotalGross;
            }
        }

        // Format matrix values
        $grossMatrixList = array_values($companyGrossMatrix);

        // Format breakdown values & compute totals
        $breakdownList = array_values($companyBreakdown);
        $breakdownTotal = [
            'company_name' => 'Total',
            'tariff' => 0,
            'tax' => 0,
            'gross' => 0,
            'nights' => 0,
            'commission' => 0,
            'net_rate' => 0,
            'additional_service' => 0,
            'total_gross' => 0,
        ];

        foreach ($breakdownList as $b) {
            $breakdownTotal['tariff'] += $b['tariff'];
            $breakdownTotal['tax'] += $b['tax'];
            $breakdownTotal['gross'] += $b['gross'];
            $breakdownTotal['nights'] += $b['nights'];
            $breakdownTotal['commission'] += $b['commission'];
            $breakdownTotal['net_rate'] += $b['net_rate'];
            $breakdownTotal['additional_service'] += ($b['additional_service'] ?? 0);
            $breakdownTotal['total_gross'] += ($b['total_gross'] ?? ($b['gross'] + ($b['additional_service'] ?? 0)));
        }

        return response()->json([
            'success' => true,
            'year' => (string) $year,
            'month' => $month ? (string) $month : null,
            'gross_matrix' => [
                'months' => $months,
                'companies' => $grossMatrixList,
                'monthly_totals' => $monthlyTotals,
                'grand_total' => array_sum($monthlyTotals),
            ],
            'business_breakdown' => [
                'companies' => $breakdownList,
                'total' => $breakdownTotal,
            ]
        ]);
    }

    /**
     * Low Price & Approval Report API
     */
    public function lowPriceReport(Request $request)
    {
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $type = strtolower($request->input('type', 'all')); // 'all', 'reservation', 'checkin'

        $lowPriceFilter = $request->has('low_price') ? filter_var($request->input('low_price'), FILTER_VALIDATE_BOOLEAN) : null;
        $approvedFilter = $request->has('low_price_approved') ? filter_var($request->input('low_price_approved'), FILTER_VALIDATE_BOOLEAN) : null;

        $reservations = collect();
        $checkIns = collect();

        // 1. Fetch Reservations
        if (in_array($type, ['all', 'reservation', 'reservations'])) {
            $resQuery = \App\Models\Reservation::query();
            
            if ($lowPriceFilter !== null) {
                $resQuery->where('low_price', $lowPriceFilter);
            } else {
                $resQuery->where('low_price', true);
            }

            if ($approvedFilter !== null) {
                $resQuery->where('low_price_approved', $approvedFilter);
            }

            if ($fromDate && $toDate) {
                $resQuery->whereBetween('check_in_date', [$fromDate, $toDate]);
            } elseif ($fromDate) {
                $resQuery->whereDate('check_in_date', '>=', $fromDate);
            } elseif ($toDate) {
                $resQuery->whereDate('check_in_date', '<=', $toDate);
            }

            $reservations = $resQuery->orderBy('id', 'desc')->get()->map(function ($r) {
                $origGross = (float)($r->total_gross_amt ?? 0);
                $finalGross = (float)($r->total_gross_amt ?? 0);
                $hikePrice = 0.00;
                $dateTimeStr = $r->created_at ? $r->created_at->format('d-m-Y H:i A') : ($r->check_in_date ? $r->check_in_date->format('d-m-Y') : '');

                return [
                    'source' => 'RESERVATION',
                    'id' => $r->id,
                    'booking_id' => $r->booking_id,
                    'guest_name' => $r->guest_name,
                    'phone_no' => $r->phone_no,
                    'room_number' => $r->room_number,
                    'room_type' => $r->room_type,
                    'booking_type' => $r->booking_type,
                    'company_name' => $r->company_name,
                    'check_in_date' => $r->check_in_date ? $r->check_in_date->format('Y-m-d') : null,
                    'check_out_date' => $r->check_out_date ? $r->check_out_date->format('Y-m-d') : null,
                    'total_gross_amt' => (float)$r->total_gross_amt,
                    'original_gross' => $origGross,
                    'hike_price' => $hikePrice,
                    'hike_price_formatted' => number_format($hikePrice, 2),
                    'price_difference' => $hikePrice,
                    'advance_amt' => (float)$r->advance_amt,
                    'balance_amt' => (float)$r->balance_amt,
                    'status' => $r->status,
                    'tariff_by' => $r->tariff_by,
                    'admin_user_by' => $r->tariff_by ?? 'Admin',
                    'date_time' => $dateTimeStr,
                    'low_price' => (bool)$r->low_price,
                    'low_price_approved' => (bool)$r->low_price_approved,
                    'created_at' => $r->created_at ? $r->created_at->toDateTimeString() : null,
                ];
            });
        }

        // 2. Fetch CheckIns
        if (in_array($type, ['all', 'checkin', 'checkins'])) {
            $ciQuery = \App\Models\CheckIn::query();

            if ($lowPriceFilter !== null) {
                $ciQuery->where('low_price', $lowPriceFilter);
            } else {
                $ciQuery->where('low_price', true);
            }

            if ($approvedFilter !== null) {
                $ciQuery->where('low_price_approved', $approvedFilter);
            }

            if ($fromDate && $toDate) {
                $ciQuery->whereBetween('check_in_date', [$fromDate, $toDate]);
            } elseif ($fromDate) {
                $ciQuery->whereDate('check_in_date', '>=', $fromDate);
            } elseif ($toDate) {
                $ciQuery->whereDate('check_in_date', '<=', $toDate);
            }

            $checkIns = $ciQuery->orderBy('id', 'desc')->get()->map(function ($c) {
                $origGross = (float)($c->original_gross > 0 ? $c->original_gross : $c->total_gross);
                $finalGross = (float)$c->total_gross;
                $hikePrice = max(0, round($origGross - $finalGross, 2));
                $dateTimeStr = $c->created_at ? $c->created_at->format('d-m-Y H:i A') : ($c->check_in_date ? date('d-m-Y', strtotime($c->check_in_date)) : '');

                return [
                    'source' => 'CHECK-IN',
                    'id' => $c->id,
                    'booking_id' => $c->booking_id,
                    'guest_name' => $c->check_in_guest_name,
                    'phone_no' => $c->guest_phone_no,
                    'room_number' => $c->room_number,
                    'room_type' => $c->room_type,
                    'booking_type' => $c->booking_type,
                    'company_name' => $c->company_name,
                    'check_in_date' => $c->check_in_date,
                    'check_out_date' => $c->check_out_date,
                    'total_gross_amt' => (float)$c->total_gross,
                    'original_gross' => $origGross,
                    'hike_price' => $hikePrice,
                    'hike_price_formatted' => number_format($hikePrice, 2),
                    'price_difference' => $hikePrice,
                    'advance_amt' => (float)$c->advance_amt,
                    'balance_amt' => (float)$c->balance_amt,
                    'status' => $c->status,
                    'tariff_by' => $c->tariff_by,
                    'admin_user_by' => $c->tariff_by ?? 'Admin',
                    'date_time' => $dateTimeStr,
                    'low_price' => (bool)$c->low_price,
                    'low_price_approved' => (bool)$c->low_price_approved,
                    'created_at' => $c->created_at ? $c->created_at->toDateTimeString() : null,
                ];
            });
        }

        $allData = $reservations->concat($checkIns);

        $summary = [
            'total_records' => $allData->count(),
            'approved_count' => $allData->where('low_price_approved', true)->count(),
            'pending_approval_count' => $allData->where('low_price_approved', false)->count(),
            'total_gross' => round($allData->sum('total_gross_amt'), 2),
            'total_hike_price' => round($allData->sum('hike_price'), 2),
        ];

        return response()->json([
            'success' => true,
            'summary' => $summary,
            'data' => $allData->values()
        ]);
    }

    /**
     * Report for Checked-Out guests with Low Price Approved
     */
    public function checkedOutLowPriceReport(Request $request)
    {
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $search = $request->input('search');

        $lowPriceFilter = $request->has('low_price') ? filter_var($request->input('low_price'), FILTER_VALIDATE_BOOLEAN) : true;
        $approvedFilter = $request->has('low_price_approved') ? filter_var($request->input('low_price_approved'), FILTER_VALIDATE_BOOLEAN) : true;
        $statusFilter = $request->input('status', 'CHECKED-OUT');

        // Query CheckIns table
        $ciQuery = \App\Models\CheckIn::query();

        // Status Filter
        if (!empty($statusFilter) && strtoupper($statusFilter) !== 'ALL') {
            $ciQuery->whereIn(DB::raw('UPPER(status)'), [strtoupper($statusFilter), 'CHECKED OUT']);
        }

        // Low price filter
        if ($lowPriceFilter !== null) {
            $ciQuery->where('low_price', $lowPriceFilter);
        }

        // Approved filter
        if ($approvedFilter !== null) {
            $ciQuery->where('low_price_approved', $approvedFilter);
        }

        // Date filter
        if ($fromDate && $toDate) {
            $ciQuery->whereBetween('check_out_date', [$fromDate, $toDate]);
        } elseif ($fromDate) {
            $ciQuery->whereDate('check_out_date', '>=', $fromDate);
        } elseif ($toDate) {
            $ciQuery->whereDate('check_out_date', '<=', $toDate);
        }

        // Search filter (guest name, room number, phone no, company name, booking id)
        if ($search) {
            $ciQuery->where(function ($q) use ($search) {
                $q->where('check_in_guest_name', 'LIKE', "%{$search}%")
                  ->orWhere('booking_guest_name', 'LIKE', "%{$search}%")
                  ->orWhere('guest_phone_no', 'LIKE', "%{$search}%")
                  ->orWhere('room_number', 'LIKE', "%{$search}%")
                  ->orWhere('company_name', 'LIKE', "%{$search}%")
                  ->orWhere('booking_id', 'LIKE', "%{$search}%");
            });
        }

        $records = $ciQuery->orderBy('check_out_date', 'desc')->orderBy('id', 'desc')->get()->map(function ($c) {
            $origGross = (float)($c->original_gross > 0 ? $c->original_gross : $c->total_gross);
            $finalGross = (float)$c->total_gross;
            $hikePrice = max(0, round($origGross - $finalGross, 2));
            $dateTimeStr = $c->created_at ? $c->created_at->format('d-m-Y H:i A') : ($c->check_out_date ? date('d-m-Y', strtotime($c->check_out_date)) . ' ' . ($c->check_out_time ?? '00:00:00') : '');

            return [
                'id' => $c->id,
                'reservation_id' => $c->reservation_id,
                'booking_id' => $c->booking_id,
                'guest_name' => $c->check_in_guest_name,
                'phone_no' => $c->guest_phone_no,
                'room_number' => $c->room_number,
                'room_type' => $c->room_type,
                'booking_type' => $c->booking_type,
                'company_name' => $c->company_name,
                'check_in_date' => $c->check_in_date,
                'check_out_date' => $c->check_out_date,
                'check_in_time' => $c->check_in_time,
                'check_out_time' => $c->check_out_time,
                'original_gross' => $origGross,
                'total_gross' => $finalGross,
                'hike_price' => $hikePrice,
                'hike_price_formatted' => number_format($hikePrice, 2),
                'price_difference' => $hikePrice,
                'advance_amt' => (float)$c->advance_amt,
                'balance_amt' => (float)$c->balance_amt,
                'status' => $c->status,
                'tariff_by' => $c->tariff_by,
                'admin_user_by' => $c->tariff_by ?? 'Admin',
                'date_time' => $dateTimeStr,
                'low_price' => (bool)$c->low_price,
                'low_price_approved' => (bool)$c->low_price_approved,
                'created_at' => $c->created_at ? $c->created_at->toDateTimeString() : null,
            ];
        });

        $summary = [
            'total_records' => $records->count(),
            'total_original_gross' => round($records->sum('original_gross'), 2),
            'total_final_gross' => round($records->sum('total_gross'), 2),
            'total_hike_price' => round($records->sum('hike_price'), 2),
            'total_price_difference' => round($records->sum('hike_price'), 2),
            'approved_count' => $records->where('low_price_approved', true)->count(),
            'pending_approval_count' => $records->where('low_price_approved', false)->count(),
        ];

        return response()->json([
            'success' => true,
            'summary' => $summary,
            'data' => $records->values()
        ]);
    }
}

