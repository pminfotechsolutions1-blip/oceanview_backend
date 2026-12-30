<?php

namespace App\Http\Controllers;

use App\Models\CheckIn;
use App\Models\CreditClearance;
use App\Models\CreditClearanceItem;
use App\Models\DayAmountTransaction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Credit Clearance: when an OTA / company transfers money (e.g. MakeMyTrip NEFT 8,184 for 4 bookings),
 * the transfer is saved with its amount / date / transaction no and the credit bookings it pays.
 * A booking's due is its "Ota Payments" from the Total Summary report (charges − advance − commission);
 * its remaining balance is that minus everything already cleared for the check-in.
 */
class CreditClearanceController extends Controller
{
    /** Amount already cleared per check-in id. */
    private function clearedFor($checkInIds, $exceptClearanceId = null)
    {
        return CreditClearanceItem::whereIn('check_in_id', collect($checkInIds)->filter()->unique()->values())
            ->when($exceptClearanceId, fn ($q) => $q->where('credit_clearance_id', '!=', $exceptClearanceId))
            ->groupBy('check_in_id')
            ->select('check_in_id', DB::raw('SUM(paid_amount) as paid'))
            ->pluck('paid', 'check_in_id');
    }

    /** Amount the OTA / company owes for a check-in = its "Ota Payments" in the Total Summary report. */
    private function dueFor(CheckIn $ci): float
    {
        return app(ReportController::class)->otaPaymentsForCheckIn($ci);
    }

    private function bookingRow(CheckIn $ci, $cleared)
    {
        $b = app(ReportController::class)->otaBreakdownForCheckIn($ci);
        $due = $b['ota_payments'];
        $paid = round((float) ($cleared[$ci->id] ?? 0), 2);
        return [
            'check_in_id' => $ci->id,
            'room_number' => $ci->room_number,
            'company_name' => $ci->credit_company ?: $ci->company_name,
            'guest_name' => $ci->booking_guest_name ?: $ci->check_in_guest_name,
            'booking_id' => $ci->booking_id,
            'check_in_date' => $ci->check_in_date ? Carbon::parse($ci->check_in_date)->format('Y-m-d') : null,
            'check_out_date' => $ci->check_out_date ? Carbon::parse($ci->check_out_date)->format('Y-m-d') : null,
            'gross_amount' => round((float) $ci->total_gross, 2),
            'advance_amount' => round((float) $ci->advance_amt, 2),
            // Total Summary split: commission incl. GST / TCS, Pending = charges − advance − commission
            'comm_per' => $b['comm_per'],
            'commission' => $b['total_commission'],
            'pending' => $due,
            'credit_amount' => $due,
            'cleared_amount' => $paid,
            'balance' => round($due - $paid, 2),
        ];
    }

    /** Saved clearances (by transaction date) with their bookings. */
    public function index(Request $request)
    {
        $from = $request->input('from', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $to = $request->input('to', Carbon::now()->format('Y-m-d'));

        $list = CreditClearance::with('items')
            ->whereBetween('trans_date', [$from, $to])
            ->orderByDesc('trans_date')->orderByDesc('id')
            ->get();

        // Current remaining balance of every booking in the list (after all clearances).
        $checkInIds = $list->flatMap(fn ($c) => $c->items->pluck('check_in_id'))->filter()->unique();
        $cleared = $this->clearedFor($checkInIds);
        $credits = CheckIn::whereIn('id', $checkInIds)->get()->mapWithKeys(fn ($ci) => [$ci->id => $this->dueFor($ci)]);

        $data = $list->map(function ($c) use ($cleared, $credits) {
            return [
                'id' => $c->id,
                'amount' => round((float) $c->amount, 2),
                'trans_date' => $c->trans_date ? Carbon::parse($c->trans_date)->format('Y-m-d') : null,
                'trans_no' => $c->trans_no,
                'receipt_no' => $c->receipt_no,
                'pay_mode' => $c->pay_mode ?: 'BANK',
                'credit_company' => $c->credit_company,
                'total_paid' => round((float) $c->total_paid, 2),
                'unallocated' => round((float) $c->amount - (float) $c->total_paid, 2),
                'bookings' => $c->items->count(),
                'user_name' => $c->user_name,
                'saved_at' => $c->created_at ? $c->created_at->timezone(config('app.timezone'))->format('Y-m-d H:i') : null,
                'items' => $c->items->map(fn ($i) => [
                    'id' => $i->id,
                    'receipt_no' => $i->receiptNo(),
                    'check_in_id' => $i->check_in_id,
                    'room_number' => $i->room_number,
                    'company_name' => $i->company_name,
                    'guest_name' => $i->guest_name,
                    'booking_id' => $i->booking_id,
                    'gross_amount' => round((float) $i->gross_amount, 2),
                    'advance_amount' => round((float) $i->advance_amount, 2),
                    'balance_before' => round((float) $i->balance_before, 2),
                    'paid_amount' => round((float) $i->paid_amount, 2),
                    'balance_after' => round((float) $i->balance_before - (float) $i->paid_amount, 2),
                    'current_balance' => $i->check_in_id
                        ? round((float) ($credits[$i->check_in_id] ?? 0) - (float) ($cleared[$i->check_in_id] ?? 0), 2)
                        : null,
                ])->values(),
            ];
        });

        return response()->json([
            'data' => $data,
            'totals' => [
                'amount' => round($data->sum('amount'), 2),
                'paid' => round($data->sum('total_paid'), 2),
                'unallocated' => round($data->sum('unallocated'), 2),
            ],
        ]);
    }

    /**
     * A saved transfer by its Trans. No: amount, how much is already allotted (to which bookings) and the
     * remaining amount, so the rest can be allotted to more bookings. data = null when it is not saved yet.
     */
    public function byTransNo(Request $request)
    {
        $transNo = trim((string) $request->input('trans_no', ''));
        $c = $transNo === '' ? null : CreditClearance::with('items')->where('trans_no', $transNo)->first();
        if (!$c) {
            return response()->json(['data' => null]);
        }

        $cleared = $this->clearedFor($c->items->pluck('check_in_id'));
        $credits = CheckIn::whereIn('id', $c->items->pluck('check_in_id')->filter())->get()
            ->mapWithKeys(fn ($ci) => [$ci->id => $this->dueFor($ci)]);

        return response()->json(['data' => [
            'id' => $c->id,
            'trans_no' => $c->trans_no,
            'receipt_no' => $c->receipt_no,
            'amount' => round((float) $c->amount, 2),
            'trans_date' => $c->trans_date ? Carbon::parse($c->trans_date)->format('Y-m-d') : null,
            'pay_mode' => $c->pay_mode ?: 'BANK',
            'total_paid' => round((float) $c->total_paid, 2),
            'remaining' => round((float) $c->amount - (float) $c->total_paid, 2),
            'items' => $c->items->map(fn ($i) => [
                'check_in_id' => $i->check_in_id,
                'room_number' => $i->room_number,
                'company_name' => $i->company_name,
                'guest_name' => $i->guest_name,
                'booking_id' => $i->booking_id,
                'paid_amount' => round((float) $i->paid_amount, 2),
                'current_balance' => $i->check_in_id
                    ? round((float) ($credits[$i->check_in_id] ?? 0) - (float) ($cleared[$i->check_in_id] ?? 0), 2)
                    : null,
            ])->values(),
        ]]);
    }

    /** A booking's credit company: its credit_company, else its company_name (e.g. TREEBO). */
    private function whereCreditCompany($q, string $company)
    {
        return $q->where(function ($w) use ($company) {
            $w->where('credit_company', $company)
                ->orWhere(fn ($x) => $x->where(fn ($e) => $e->whereNull('credit_company')->orWhere('credit_company', ''))
                    ->where('company_name', $company));
        });
    }

    /** Credit companies: the Credit Company master plus every company that has credit bookings. */
    private function creditCompanyNames()
    {
        $master = \App\Models\CreditCompany::pluck('company_name');
        $fromBookings = CheckIn::where('credit', '>', 0)->get(['credit_company', 'company_name'])
            ->map(fn ($c) => trim((string) ($c->credit_company ?: $c->company_name)));
        return $master->merge($fromBookings)->map(fn ($n) => trim((string) $n))->filter()
            ->unique(fn ($n) => strtoupper($n))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function companies()
    {
        return response()->json(['data' => $this->creditCompanyNames()]);
    }

    /**
     * Credit bookings matching a booking id (full or part, e.g. the OTA PNR) with their remaining balance,
     * or — with company — every credit booking of that company that still has a balance to clear.
     */
    public function searchBooking(Request $request)
    {
        $company = trim((string) $request->input('company', ''));
        if ($company !== '') {
            $rows = $this->whereCreditCompany(CheckIn::where('credit', '>', 0), $company)
                ->orderBy('check_in_date')->orderBy('booking_id')->orderBy('room_number')
                ->limit(300)
                ->get();
            $cleared = $this->clearedFor($rows->pluck('id'));
            $data = $rows->map(fn ($ci) => $this->bookingRow($ci, $cleared))
                ->filter(fn ($r) => $r['balance'] > 0.009)->values();
            return response()->json(['data' => $data]);
        }

        $q = trim((string) $request->input('booking_id', ''));
        if ($q === '') {
            return response()->json(['data' => []]);
        }

        $rows = CheckIn::where('booking_id', 'LIKE', '%' . $q . '%')
            ->where('credit', '>', 0)
            ->orderBy('booking_id')->orderBy('room_number')
            ->limit(50)
            ->get();

        $cleared = $this->clearedFor($rows->pluck('id'));

        return response()->json(['data' => $rows->map(fn ($ci) => $this->bookingRow($ci, $cleared))->values()]);
    }

    /**
     * Credit Clearance Report: one row per credit booking (room) with its charges, commission split,
     * OTA Pending (Total Summary's Ota Payments), what was received (OTA Payment) and the balance,
     * plus the transfers it was paid by (Trans No / Date / Receipt Amt / Pay Mode / Receipt No ...).
     * Only bookings with a clearance saved. Filters: from / to (Trans. Date), status ALL | FULL | PART, search.
     */
    public function report(Request $request)
    {
        $rc = app(ReportController::class);
        $status = strtoupper((string) $request->input('status', 'ALL'));
        $search = trim((string) $request->input('search', ''));
        $ymd = fn ($d) => $d ? Carbon::parse($d)->format('Y-m-d') : null;
        $hm = fn ($t) => $t ? Carbon::parse($t)->format('H:i') : null;

        // Only cleared bookings: rooms with a clearance saved (in the Trans. Date range when given)
        $clearedIds = CreditClearanceItem::whereNotNull('check_in_id')
            ->whereHas('clearance', function ($q) use ($request) {
                $q->when($request->filled('from'), fn ($w) => $w->whereDate('trans_date', '>=', $request->from))
                  ->when($request->filled('to'), fn ($w) => $w->whereDate('trans_date', '<=', $request->to));
            })
            ->pluck('check_in_id')->unique();

        // Company dropdown: the Credit Company master; filters on the booking's credit company
        $companies = $this->creditCompanyNames();
        $company = trim((string) $request->input('company', ''));

        // Search also finds the bookings a transfer was allotted to, by its Trans. No / Receipt No
        $transIds = $search === '' ? collect() : CreditClearanceItem::whereHas('clearance', fn ($q) => $q
                ->where('trans_no', 'LIKE', "%{$search}%")->orWhere('receipt_no', 'LIKE', "%{$search}%"))
            ->pluck('check_in_id')->filter()->unique();

        $checkIns = CheckIn::whereIn('id', $clearedIds)
            ->when($company !== '' && strtoupper($company) !== 'ALL', fn ($q) => $this->whereCreditCompany($q, $company))
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search, $transIds) {
                $w->whereIn('id', $transIds)
                    ->orWhere('booking_id', 'LIKE', "%{$search}%")
                    ->orWhere('room_number', $search)
                    ->orWhere('invoice_no', 'LIKE', "%{$search}%")
                    ->orWhere('booking_guest_name', 'LIKE', "%{$search}%")
                    ->orWhere('check_in_guest_name', 'LIKE', "%{$search}%")
                    ->orWhere('company_name', 'LIKE', "%{$search}%")
                    ->orWhere('credit_company', 'LIKE', "%{$search}%");
            }))
            ->orderByDesc('check_out_date')->orderBy('booking_id')->orderBy('room_number')
            ->get();

        $items = CreditClearanceItem::with('clearance')
            ->whereIn('check_in_id', $checkIns->pluck('id'))
            ->orderBy('id')
            ->get()
            ->groupBy('check_in_id');

        $data = [];
        foreach ($checkIns as $ci) {
            $b = $rc->otaBreakdownForCheckIn($ci);
            $paidItems = $items[$ci->id] ?? collect();
            $received = round((float) $paidItems->sum('paid_amount'), 2);
            $otaBalance = round($b['ota_payments'] - $received, 2);

            // FULL = nothing left to receive; PART = paid but a balance is still due
            if ($status === 'PART' && $otaBalance <= 0.009) continue;
            if ($status === 'FULL' && $otaBalance > 0.009) continue;

            $gross = round((float) $ci->total_gross, 2);
            $creditCompany = $ci->credit_company ?: $ci->company_name;

            $data[] = [
                'check_in_id' => $ci->id,
                'invoice_no' => $ci->invoice_no,
                'company_name' => $ci->company_name,
                'credit_company' => $creditCompany,
                'booking_id' => $ci->booking_id,
                'room_number' => $ci->room_number,
                'check_in_date' => $ymd($ci->check_in_date),
                'check_in_time' => $hm($ci->check_in_time),
                'check_out_date' => $ymd($ci->check_out_date),
                'check_out_time' => $hm($ci->check_out_time),
                'booking_guest_name' => $ci->booking_guest_name ?: $ci->check_in_guest_name,
                'booking_phone_no' => $ci->booking_phone_no,
                'check_in_guest_name' => $ci->check_in_guest_name,
                'guest_phone_no' => $ci->guest_phone_no,
                'stay_type' => $ci->room_type,      // e.g. MULTIPLE DAY / 3 HOURS
                'room_category' => $ci->booking_type, // e.g. CLASSIC AC
                'pax' => (int) $ci->no_of_guests,
                'food_plan' => $ci->ep_cp_plan,
                'reference' => $ci->reference,
                'remarks' => $ci->remarks,
                'room_charge' => round((float) $ci->room_charges, 2),
                'nights' => (int) $ci->no_of_nights,
                'r_charges' => $b['total_charges'],
                'tax' => round((float) $ci->total_tax, 2),
                'gross_amount' => $gross,
                'advance' => $b['total_adv'],
                'balance' => round($gross - $b['total_adv'], 2),
                'comm_per' => $b['comm_per'],
                'commission' => $b['commission'],
                'gst18' => $b['gst18'],
                'tcs05' => $b['tcs05'],
                'tcs01' => $b['tcs01'],
                'total_commission' => $b['total_commission'],
                'ota_pending' => $b['ota_payments'],
                'ota_payment' => $received,
                'ota_balance' => $otaBalance,
                'payments' => $paidItems->map(fn ($i) => [
                    'clearance_id' => $i->credit_clearance_id,
                    'trans_no' => $i->clearance?->trans_no,
                    'trans_date' => $ymd($i->clearance?->trans_date),
                    'receipt_amt' => round((float) $i->paid_amount, 2),
                    'pay_mode' => $i->clearance?->pay_mode ?: 'BANK',
                    'receipt_no' => $i->receiptNo(),
                    'trans_total' => round((float) $i->clearance?->amount, 2),
                    // what is left of the transfer after everything allotted from it
                    'trans_balance' => round((float) $i->clearance?->amount - (float) $i->clearance?->total_paid, 2),
                    'credit_company' => $i->clearance?->credit_company ?: $creditCompany,
                    'user_name' => $i->clearance?->user_name,
                ])->values(),
            ];
        }

        $col = collect($data);
        return response()->json([
            'data' => $data,
            'companies' => $companies,
            'totals' => [
                'gross' => round($col->sum('gross_amount'), 2),
                'advance' => round($col->sum('advance'), 2),
                'commission' => round($col->sum('total_commission'), 2),
                'ota_pending' => round($col->sum('ota_pending'), 2),
                'ota_payment' => round($col->sum('ota_payment'), 2),
                'ota_balance' => round($col->sum('ota_balance'), 2),
            ],
        ]);
    }

    /**
     * Credit & Payments Clear Report: every credit booking (room) — cleared or not — with Gross / Advance /
     * Commission / OTA Pay (what the OTA owes) / Payments (received by credit clearances) / Balance, and the
     * clearance transactions that paid it (View). Filters: from / to (check-out date), company,
     * status ALL | PENDING | CLEARED, search.
     */
    public function paymentsReport(Request $request)
    {
        $rc = app(ReportController::class);
        $status = strtoupper((string) $request->input('status', 'ALL'));
        $search = trim((string) $request->input('search', ''));
        $company = trim((string) $request->input('company', ''));
        $ymd = fn ($d) => $d ? Carbon::parse($d)->format('Y-m-d') : null;

        $clearedIds = CreditClearanceItem::whereNotNull('check_in_id')->pluck('check_in_id')->unique();
        $transIds = $search === '' ? collect() : CreditClearanceItem::whereHas('clearance', fn ($q) => $q
                ->where('trans_no', 'LIKE', "%{$search}%")->orWhere('receipt_no', 'LIKE', "%{$search}%"))
            ->pluck('check_in_id')->filter()->unique();

        $checkIns = CheckIn::where(fn ($q) => $q->where('credit', '>', 0)->orWhereIn('id', $clearedIds))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('check_out_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('check_out_date', '<=', $request->to))
            ->when($company !== '' && strtoupper($company) !== 'ALL', fn ($q) => $this->whereCreditCompany($q, $company))
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search, $transIds) {
                $w->whereIn('id', $transIds)
                    ->orWhere('booking_id', 'LIKE', "%{$search}%")
                    ->orWhere('room_number', $search)
                    ->orWhere('booking_guest_name', 'LIKE', "%{$search}%")
                    ->orWhere('check_in_guest_name', 'LIKE', "%{$search}%")
                    ->orWhere('booking_phone_no', 'LIKE', "%{$search}%")
                    ->orWhere('guest_phone_no', 'LIKE', "%{$search}%");
            }))
            ->orderByDesc('check_out_date')->orderBy('booking_id')->orderBy('room_number')
            ->get();

        $items = CreditClearanceItem::with(['clearance', 'dayAmount'])
            ->whereIn('check_in_id', $checkIns->pluck('id'))
            ->orderBy('id')
            ->get()
            ->groupBy('check_in_id');

        // Rooms in the booking: the reservation's room count (or how many rooms were checked in under it)
        $resIds = $checkIns->pluck('reservation_id')->filter()->unique();
        $resRooms = \App\Models\Reservation::whereIn('id', $resIds)->pluck('no_of_rooms', 'id');
        $ciRooms = CheckIn::whereIn('reservation_id', $resIds)->groupBy('reservation_id')
            ->select('reservation_id', DB::raw('COUNT(*) as n'))->pluck('n', 'reservation_id');

        $data = [];
        foreach ($checkIns as $ci) {
            $b = $rc->otaBreakdownForCheckIn($ci);
            $paidItems = $items[$ci->id] ?? collect();
            $payments = round((float) $paidItems->sum('paid_amount'), 2);
            $balance = round($b['ota_payments'] - $payments, 2);

            if ($status === 'PENDING' && $balance <= 0.009) continue;
            if ($status === 'CLEARED' && $balance > 0.009) continue;

            $rooms = $ci->reservation_id
                ? max(1, (int) ($resRooms[$ci->reservation_id] ?? 0), (int) ($ciRooms[$ci->reservation_id] ?? 0))
                : 1;

            $data[] = [
                'check_in_id' => $ci->id,
                'room_number' => $ci->room_number,
                'guest_name' => $ci->booking_guest_name ?: $ci->check_in_guest_name,
                'phone_no' => $ci->booking_phone_no ?: $ci->guest_phone_no,
                'booking_id' => $ci->booking_id,
                'invoice_no' => $ci->invoice_no,
                'company_name' => $ci->credit_company ?: $ci->company_name,
                'no_of_rooms' => $rooms,
                'no_of_persons' => (int) $ci->no_of_guests + (int) $ci->child,
                'check_in_date' => $ymd($ci->check_in_date),
                'check_out_date' => $ymd($ci->check_out_date),
                'status' => $ci->status,
                'gross_amount' => round((float) $ci->total_gross, 2),
                'advance' => $b['total_adv'],
                'comm_per' => $b['comm_per'],
                'commission' => $b['total_commission'],
                'ota_pay' => $b['ota_payments'],
                'payments' => $payments,
                'balance' => $balance,
                'transactions' => $paidItems->map(fn ($i) => [
                    'id' => $i->id,
                    'receipt_no' => $i->receiptNo(),
                    'trans_no' => $i->clearance?->trans_no,
                    'trans_date' => $ymd($i->clearance?->trans_date),
                    'pay_mode' => $i->clearance?->pay_mode ?: 'BANK',
                    'paid_amount' => round((float) $i->paid_amount, 2),
                    'balance_before' => round((float) $i->balance_before, 2),
                    'balance_after' => round((float) $i->balance_before - (float) $i->paid_amount, 2),
                    'trans_total' => round((float) $i->clearance?->amount, 2),
                    'user_name' => $i->clearance?->user_name,
                    'saved_at' => $i->created_at ? $i->created_at->timezone(config('app.timezone'))->format('Y-m-d H:i') : null,
                ])->values(),
            ];
        }

        $col = collect($data);
        return response()->json([
            'data' => $data,
            'companies' => $this->creditCompanyNames(),
            'totals' => [
                'gross' => round($col->sum('gross_amount'), 2),
                'advance' => round($col->sum('advance'), 2),
                'commission' => round($col->sum('commission'), 2),
                'ota_pay' => round($col->sum('ota_pay'), 2),
                'payments' => round($col->sum('payments'), 2),
                'balance' => round($col->sum('balance'), 2),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'trans_date' => 'required|date',
            'trans_no' => 'nullable|string|max:100',
            'credit_company' => 'nullable|string|max:191',
            'pay_mode' => 'nullable|string|max:30',
            'items' => 'required|array|min:1',
            'items.*.check_in_id' => 'required|integer|exists:check_ins,id',
            'items.*.paid_amount' => 'required|numeric|min:0.01',
        ], [
            'items.required' => 'Add at least one booking.',
            'items.*.paid_amount.min' => 'OTA Pay must be more than 0 for every booking.',
        ]);

        // Trans. No is optional; without one it is always a new transfer (never merged into another one)
        $transNo = trim((string) ($v['trans_no'] ?? ''));
        // A Trans. No already saved: its remaining amount is allotted to more bookings (same transfer)
        $existing = $transNo === '' ? null : CreditClearance::with('items')->where('trans_no', $transNo)->first();

        $ids = collect($v['items'])->pluck('check_in_id');
        if ($ids->count() !== $ids->unique()->count()) {
            return response()->json(['message' => 'The same booking room is added twice.'], 422);
        }
        if ($existing) {
            $already = $existing->items->pluck('check_in_id')->intersect($ids);
            if ($already->isNotEmpty()) {
                $rooms = $existing->items->whereIn('check_in_id', $already)->pluck('room_number')->implode(', ');
                return response()->json(['message' => "Room {$rooms} is already allotted in Trans. No {$transNo}."], 422);
            }
        }

        $totalPaid = round(collect($v['items'])->sum(fn ($i) => (float) $i['paid_amount']), 2);
        $transAmount = $existing ? (float) $existing->amount : (float) $v['amount'];
        $available = $existing ? round($transAmount - (float) $existing->total_paid, 2) : $transAmount;
        if ($totalPaid - $available > 0.009) {
            return response()->json([
                'message' => $existing
                    ? 'Total Payable (' . number_format($totalPaid, 2) . ') is more than the remaining amount of Trans. No ' . $transNo . ' (' . number_format($available, 2) . ').'
                    : 'Total Payable (' . number_format($totalPaid, 2) . ') is more than the transferred Amount (' . number_format($transAmount, 2) . ').',
            ], 422);
        }

        $user = $request->user();

        $clearance = DB::transaction(function () use ($v, $transNo, $totalPaid, $ids, $user, $existing) {
            $checkIns = CheckIn::whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
            $cleared = $this->clearedFor($ids);

            if ($existing) {
                $clearance = $existing;
                $clearance->update(['total_paid' => round((float) $clearance->total_paid + $totalPaid, 2)]);
            } else {
                $clearance = CreditClearance::create([
                    'amount' => round((float) $v['amount'], 2),
                    'trans_date' => $v['trans_date'],
                    'trans_no' => $transNo !== '' ? $transNo : null,
                    'credit_company' => $v['credit_company'] ?? null,
                    'pay_mode' => strtoupper(trim($v['pay_mode'] ?? '')) ?: 'BANK',
                    'total_paid' => $totalPaid,
                    'user_id' => $user?->id,
                    'user_name' => $user?->name ?? $user?->username,
                ]);
                // Credit receipt no from its own serial (not a Day Amount "Rcp-" receipt)
                $clearance->update(['receipt_no' => 'CR-' . str_pad($clearance->id, 4, '0', STR_PAD_LEFT)]);
            }

            foreach ($v['items'] as $item) {
                $ci = $checkIns[$item['check_in_id']];
                $row = $this->bookingRow($ci, $cleared);
                $clearance->items()->create([
                    'check_in_id' => $ci->id,
                    'room_number' => $row['room_number'],
                    'company_name' => $row['company_name'],
                    'guest_name' => $row['guest_name'],
                    'booking_id' => $row['booking_id'],
                    'gross_amount' => $row['gross_amount'],
                    'advance_amount' => $row['advance_amount'],
                    'balance_before' => $row['balance'],
                    'paid_amount' => round((float) $item['paid_amount'], 2),
                ]);
                $this->postDayAmount($clearance, $clearance->items()->latest('id')->first(), $ci);
            }

            return $clearance;
        });

        return response()->json([
            'message' => $existing ? "Added to Trans. No {$transNo}." : 'Credit clearance saved.',
            'id' => $clearance->id,
        ], 201);
    }

    /**
     * The money received for one cleared booking as a Day Amount row ("CREDIT CLEARANCE"), dated the
     * transfer date, in the clearance's pay mode (BANK → Bank column via old_amount / old_pay_mode).
     * No reservation_id, so the stay's own reports (Total Summary etc.) are not changed by it.
     */
    public function postDayAmount(CreditClearance $c, CreditClearanceItem $item, ?CheckIn $ci): DayAmountTransaction
    {
        $mode = strtoupper(trim((string) $c->pay_mode)) ?: 'BANK';
        $amt = round((float) $item->paid_amount, 2);

        $dat = DayAmountTransaction::create([
            'booking_id' => $item->booking_id,
            'room_number' => $item->room_number,
            'company_name' => $ci?->company_name ?? $item->company_name,
            'guest_name' => $ci?->booking_guest_name ?: $item->guest_name,
            'check_in_guest_name' => $ci?->check_in_guest_name ?: $item->guest_name,
            'guest_phone_no' => $ci?->guest_phone_no,
            'phone_number' => $ci?->booking_phone_no,
            'booking_type' => $ci?->booking_type,
            'room_type' => $ci?->room_type,
            'payment_type' => 'CREDIT CLEARANCE',
            'adv_type' => 'CREDIT CLEARANCE',
            'cash' => $mode === 'CASH' ? $amt : 0,
            'upi' => $mode === 'UPI' ? $amt : 0,
            'card' => $mode === 'CARD' ? $amt : 0,
            'cheque' => $mode === 'CHEQUE' ? $amt : 0,
            'credit' => 0,
            'refund' => 0,
            'old_amount' => $amt,
            'old_pay_mode' => $mode,
            'tariff_by' => $c->user_name,
            'user_name' => $c->user_name,
            'receipt_date' => $c->trans_date,
            'date' => $c->trans_date,
            'time' => Carbon::now()->format('H:i:s'),
        ]);
        // Same receipt format as every payment: "Rcp-0138-BANK 1002.52/-"
        $dat->update(['receipt_no' => CreditClearanceItem::receiptFor($dat, $mode, $amt)]);
        $item->update(['day_amount_transaction_id' => $dat->id]);

        return $dat;
    }

    public function destroy($id)
    {
        $clearance = CreditClearance::findOrFail($id);
        DB::transaction(function () use ($clearance) {
            // its Day Amount rows go too
            $datIds = $clearance->items()->whereNotNull('day_amount_transaction_id')->pluck('day_amount_transaction_id');
            DayAmountTransaction::whereIn('id', $datIds)->delete();
            $clearance->items()->delete();
            $clearance->delete();
        });

        return response()->json(['message' => 'Credit clearance deleted.']);
    }
}
