<?php

namespace App\Http\Controllers;

use App\Models\DayAmountTransaction;
use App\Models\GuestAdditionalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DayAmountTransactionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $excludedTypes = [
            'STAY EXTENSION', 'CONTINUE CHECK IN', 'CONTINUE', 
            'CHECKIN UPDATE', 'CHECK IN UPDATE', 'CHECK-IN UPDATE',
            'CHECK IN REMOVE', 'CHECKIN REMOVE', 'CHECK-IN REMOVE',
            'RESERVATION SWITCH', 'PRINT BILL YES', 'PRINT BILL NO',
            'ROLLBACK CHECKOUT', 'ROLLBACK EXTEND', 'ROLLBACK-EXTEND', 'ROLLBACK',
            'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)',
            'TARIFF(CHANGE)', 'TARIFF (CHANGE)', 'TARIFF CHANGE', // rate-edit audit rows, not money
            'CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)',
            'CHECKIN(MISTAKE BOOKING)', 'CHECK IN (MISTAKE BOOKING)',
            'CHECKIN (MISTAKE BOOKING)', 'MISTAKE BOOKING',
            'RESERVATION (EDIT)', 'RESERVATION EDIT', 'RESERVATION(EDIT)',
            'RESERVATION UPDATE', 'RESERVATION (UPDATE)',
        ];

        $query = DayAmountTransaction::query()
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), $excludedTypes)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), $excludedTypes)
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%REMOVE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%REMOVE%')
            // Audit-only rows (Check In (Edit), Name/Phone Edit, CH-OUT (Time Update), Guest GST/Company...)
            // carry no money; '(EDIT)' / ' EDIT' patterns so that "CREDIT" is not caught
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%(EDIT)%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '% EDIT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%TIME UPDATE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%PRICE APPROVAL%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%CHECKOUTTIME%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'GUEST (%')
            // "BREAKFAST (TODAY)" / "(SETTLEMENT)" are log rows; a paid BREAKFAST service row is real money
            ->where(function ($q) {
                $q->whereNotNull('guest_additional_service_id')
                  ->orWhere(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'BREAKFAST%');
            })
            ->withoutClearedCredit()
            ->where(function($q) {
                $q->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%RESERVATION%EDIT%')
                  ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%RESERVATION%EDIT%');
            });
        
        $period = $request->get('period');

        if ($period === 'yesterday') {
            $from = $to = date('Y-m-d', strtotime('-1 day'));
        } elseif ($period === 'this_month') {
            $from = date('Y-m-01');
            $to = date('Y-m-d');
        } elseif ($period === 'today') {
            $from = $to = date('Y-m-d');
        } elseif ($request->filled('from') && $request->filled('to')) {
            $from = $request->from;
            $to = $request->to;
        } elseif ($request->filled('from_date') && $request->filled('to_date')) {
            $from = $request->from_date;
            $to = $request->to_date;
        } elseif ($request->filled('date')) {
            $from = $to = $request->get('date');
        } else {
            // Default to today if no period or date is provided
            $from = $to = date('Y-m-d');
        }
        $query->where('date', '>=', $from)->where('date', '<=', $to);

        $history = ExpenseController::withRefundAccounts(self::withReceiptDescriptions(
            $query->orderBy('date', 'desc')->orderBy('time', 'desc')->orderBy('id', 'desc')->get()->toArray()
        ));

        // No Show with an advance paid: its unpaid balance goes to credit, so it is listed (and counted in the
        // TODAY / THIS MONTH credit). A No Show without credit carries no money and is not listed.
        $history = array_merge($history, $this->noShowCreditRows($from, $to), self::stockSaleRows($from, $to));
        usort($history, fn ($a, $b) => strcmp(($b['date'] ?? '') . ' ' . ($b['time'] ?? ''), ($a['date'] ?? '') . ' ' . ($a['time'] ?? '')));

        return response()->json($history);
    }

    /**
     * Credit rows for reservations marked NO SHOW between $from and $to (by the time they were marked):
     * credit = booking gross - advances paid. Room stays blank (the guest never occupied it).
     */
    private function noShowCreditRows(string $from, string $to): array
    {
        $rows = [];
        $noShows = \App\Models\Reservation::whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['NO SHOW', 'NOSHOW'])
            ->whereBetween(\Illuminate\Support\Facades\DB::raw('COALESCE(no_show_at, updated_at)'), [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->get();
        foreach ($noShows as $res) {
            $credit = \App\Models\Reservation::noShowCredit($res);
            if ($credit <= 0) {
                continue; // no money on this No Show
            }
            $at = \Carbon\Carbon::parse($res->no_show_at ?? $res->updated_at);
            $rows[] = [
                'id' => 'NS-' . $res->id,
                'reservation_id' => $res->id,
                'booking_id' => $res->booking_id,
                'phone_number' => $res->phone_no,
                'room_number' => '',
                'shifted_from' => null,
                'company_name' => $res->company_name,
                'guest_name' => $res->guest_name,
                'check_in_guest_name' => $res->guest_name,
                'booking_type' => $res->booking_type,
                'room_type' => $res->room_type,
                'payment_type' => 'NO SHOW',
                'adv_type' => 'NO SHOW',
                'status' => 'NO SHOW',
                'cash' => '0.00', 'upi' => '0.00', 'card' => '0.00', 'bank' => '0.00', 'cheque' => '0.00', 'refund' => '0.00',
                'credit' => number_format($credit, 2, '.', ''),
                'old_amount' => number_format($credit, 2, '.', ''),
                'old_pay_mode' => 'CREDIT',
                'user_name' => $res->no_show_by ?: $res->tariff_by,
                'tariff_by' => $res->no_show_by ?: $res->tariff_by,
                'date' => $at->toDateString(),
                'time' => $at->toTimeString(),
                'receipt_no' => null,
                'created_at' => $at->toDateTimeString(),
                'updated_at' => $res->updated_at,
                'account_name' => null,
                'is_no_show' => true,
            ];
        }
        return $rows;
    }

    /**
     * Beverages (stock sales) between $from and $to as report rows ("STK-<id>"): the amount in its pay mode
     * column (cash / upi), complimentary items with 0. Same rows as User Shift / User Date Wise.
     */
    public static function stockSaleRows(string $from, string $to, ?string $search = null): array
    {
        $rows = [];
        // complimentary / 0 amount sales carry no money: not listed here
        $sales = \App\Models\StockSale::whereBetween('sale_date', [$from, $to])
            ->where('amount', '>', 0)
            // PENDING beverages are not collected yet: no money received
            ->where(fn ($q) => $q->whereNull('pay_mode')->orWhereNotIn('pay_mode', ['COMPLIMENTARY', 'PENDING']))
            ->get();
        foreach ($sales as $s) {
            $label = 'BEVERAGES (' . strtoupper($s->item_name) . ' x' . (int) $s->qty . ')';
            if ($search !== null && $search !== '' && stripos($label, $search) === false
                && stripos((string) $s->room_number, $search) === false && stripos((string) $s->guest_name, $search) === false) {
                continue;
            }
            $mode = strtoupper(trim((string) $s->pay_mode)) ?: 'CASH';
            $amt = number_format((float) $s->amount, 2, '.', '');
            $stay = $s->stayInfo(); // booking / company of the room's stay (dashboard Beverages)
            $row = [
                'id' => 'STK-' . $s->id,
                'reservation_id' => null,
                'booking_id' => $stay['booking_id'],
                'phone_number' => $stay['phone'],
                'room_number' => (string) ($s->room_number ?? ''),
                'shifted_from' => null,
                'company_name' => $stay['company_name'],
                'guest_name' => $s->guest_name ?? '',
                'check_in_guest_name' => $s->guest_name ?? '',
                'payment_type' => $label,
                'adv_type' => 'BEVERAGES',
                'status' => $label,
                'cash' => '0.00', 'upi' => '0.00', 'card' => '0.00', 'bank' => '0.00', 'cheque' => '0.00', 'credit' => '0.00', 'refund' => '0.00',
                'old_amount' => $amt,
                'old_pay_mode' => $mode,
                'user_name' => $s->user_name,
                'tariff_by' => $s->user_name,
                'date' => $s->sale_date ? $s->sale_date->format('Y-m-d') : null,
                'time' => $s->created_at ? $s->created_at->format('H:i:s') : null,
                'receipt_no' => null,
                'created_at' => $s->created_at,
                'updated_at' => $s->updated_at,
                // UPI beverages: the account chosen in Masters -> Beverages at the time of the sale
                'account_name' => $mode === 'UPI' ? ($s->account_name ?: \App\Models\BeverageUpiAccount::current()) : null,
                'is_stock_sale' => true,
            ];
            $col = ['CASH' => 'cash', 'UPI' => 'upi', 'CARD' => 'card'][$mode] ?? null;
            if ($col) {
                $row[$col] = $amt;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Cash / UPI / card / total of the beverages sold between $from and $to. */
    private static function stockSaleTotals(string $from, string $to): array
    {
        $t = ['cash' => 0.0, 'upi' => 0.0, 'card' => 0.0];
        foreach (self::stockSaleRows($from, $to) as $r) {
            foreach ($t as $k => $v) {
                $t[$k] += (float) $r[$k];
            }
        }
        $t['total'] = $t['cash'] + $t['upi'] + $t['card'];
        return $t;
    }

    /**
     * Search transactions by guest_name and/or company_name.
     * Optional: date, from_date, to_date for date range filtering.
     *
     * GET /day-amount-transactions/search?guest_name=John&company_name=Acme&from_date=2026-04-01&to_date=2026-04-27
     */
    public function search(Request $request)
    {
        $excludedTypes = [
            'STAY EXTENSION', 'CONTINUE CHECK IN', 'CONTINUE', 
            'CHECKIN UPDATE', 'CHECK IN UPDATE', 'CHECK-IN UPDATE',
            'CHECK IN REMOVE', 'CHECKIN REMOVE', 'CHECK-IN REMOVE',
            'RESERVATION SWITCH', 'PRINT BILL YES', 'PRINT BILL NO',
            'ROLLBACK CHECKOUT', 'ROLLBACK EXTEND', 'ROLLBACK-EXTEND', 'ROLLBACK',
            'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)',
            'TARIFF(CHANGE)', 'TARIFF (CHANGE)', 'TARIFF CHANGE', // rate-edit audit rows, not money
            'CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)',
            'CHECKIN(MISTAKE BOOKING)', 'CHECK IN (MISTAKE BOOKING)',
            'CHECKIN (MISTAKE BOOKING)', 'MISTAKE BOOKING',
            'RESERVATION (EDIT)', 'RESERVATION EDIT', 'RESERVATION(EDIT)',
            'RESERVATION UPDATE', 'RESERVATION (UPDATE)',
        ];

        $query = DayAmountTransaction::query()
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), $excludedTypes)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), $excludedTypes)
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%REMOVE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%REMOVE%')
            // Audit-only rows (Check In (Edit), Name/Phone Edit, CH-OUT (Time Update), Guest GST/Company...)
            // carry no money; '(EDIT)' / ' EDIT' patterns so that "CREDIT" is not caught
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%(EDIT)%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '% EDIT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%TIME UPDATE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%PRICE APPROVAL%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%CHECKOUTTIME%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'GUEST (%')
            // "BREAKFAST (TODAY)" / "(SETTLEMENT)" are log rows; a paid BREAKFAST service row is real money
            ->where(function ($q) {
                $q->whereNotNull('guest_additional_service_id')
                  ->orWhere(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'BREAKFAST%');
            })
            ->withoutClearedCredit()
            ->where(function($q) {
                $q->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%RESERVATION%EDIT%')
                  ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%RESERVATION%EDIT%');
            });

        // Filter by guest name, booking id, or room number (partial, case-insensitive)
        if ($request->filled('guest_name')) {
            $searchTerm = $request->guest_name;
            $query->where(function($q) use ($searchTerm) {
                $q->where('guest_name', 'LIKE', '%' . $searchTerm . '%')
                  ->orWhere('room_number', 'LIKE', '%' . $searchTerm . '%');
                
                // Avoid false matches where a 3-digit room number matches middle of a long booking ID
                if (strlen($searchTerm) > 4 || !is_numeric($searchTerm)) {
                    $q->orWhere('booking_id', 'LIKE', '%' . $searchTerm . '%');
                }
            });
        }

        // Filter by company name (partial, case-insensitive)
        if ($request->filled('company_name')) {
            $query->where('company_name', 'LIKE', '%' . $request->company_name . '%');
        }

        // Filter by booking ID (partial, case-insensitive)
        if ($request->filled('booking_id')) {
            $query->where('booking_id', 'LIKE', '%' . $request->booking_id . '%');
        }

        // Filter by phone number (partial, case-insensitive)
        if ($request->filled('phone_number')) {
            $query->where('phone_number', 'LIKE', '%' . $request->phone_number . '%');
        }

        // Predefined period filter
        if ($request->filled('period')) {
            $period = $request->period;
            if ($period === 'yesterday') {
                $query->where('date', date('Y-m-d', strtotime('-1 day')));
            } elseif ($period === 'this_month') {
                $query->where('date', '>=', date('Y-m-01'))->where('date', '<=', date('Y-m-d'));
            } elseif ($period === 'today') {
                $query->where('date', date('Y-m-d'));
            }
        } else {
            // Single date filter
            if ($request->filled('date')) {
                $query->where('date', $request->date);
            }

            // Date range filter (from_date - to_date)
            if ($request->filled('from_date')) {
                $query->where('date', '>=', $request->from_date);
            }
            if ($request->filled('to_date')) {
                $query->where('date', '<=', $request->to_date);
            }
        }

        $results = $query->orderBy('date', 'desc')
                         ->orderBy('time', 'desc')
                         ->orderBy('id', 'desc')
                         ->get();

        $data = ExpenseController::withRefundAccounts(self::withReceiptDescriptions($results->toArray()));

        // Beverages rows matching the search (item name / "beverages"), in the same period
        if (!$request->filled('company_name') && !$request->filled('booking_id') && !$request->filled('phone_number')) {
            $p = $request->input('period');
            [$sf, $st] = match ($p) {
                'yesterday' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
                'this_month' => [date('Y-m-01'), date('Y-m-d')],
                'today' => [date('Y-m-d'), date('Y-m-d')],
                default => [
                    $request->input('from_date') ?: ($request->input('date') ?: '2000-01-01'),
                    $request->input('to_date') ?: ($request->input('date') ?: '2999-12-31'),
                ],
            };
            $data = array_merge($data, self::stockSaleRows($sf, $st, (string) $request->input('guest_name', '')));
            usort($data, fn ($a, $b) => strcmp(($b['date'] ?? '') . ' ' . ($b['time'] ?? ''), ($a['date'] ?? '') . ' ' . ($a['time'] ?? '')));
        }

        return response()->json([
            'total'  => count($data),
            'data'   => $data,
        ]);
    }

    /**
     * Payment Receipt rows show "PAYMENT RECEIPT (PR-xxxx)" as their Payment Type, never the receipt's Description
     * (the description stays in Receipt Pay and Reports; it is only parsed here for the room / booking id columns).
     */
    private static function withReceiptDescriptions(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if (strtoupper((string) ($r['adv_type'] ?? '')) === 'PAYMENT RECEIPT' && is_numeric($r['id'] ?? null)) {
                $ids[] = (int) $r['id'];
            }
        }
        if (!$ids) {
            return $rows;
        }
        $desc = \App\Models\PaymentReceipt::whereIn('day_amount_transaction_id', $ids)
            ->get(['day_amount_transaction_id', 'description', 'receipt_no'])->keyBy('day_amount_transaction_id');
        foreach ($rows as &$r) {
            $pr = $desc[(int) ($r['id'] ?? 0)] ?? null;
            if ($pr && in_array((int) $r['id'], $ids, true)) {
                $d = trim((string) $pr->description);
                $r['payment_type'] = $d !== '' ? $d : 'PAYMENT RECEIPT';
                $r['payment_receipt_no'] = $pr->receipt_no;
            }
        }
        unset($r);
        $rows = self::fillReceiptRooms($rows);
        // Day Amount Transactions does not show the receipt's description: only "PAYMENT RECEIPT (PR-0002)"
        // (the description is read above just to fill the room / booking id / company columns)
        foreach ($rows as &$r) {
            if (isset($r['payment_receipt_no'])) {
                $r['payment_type'] = 'PAYMENT RECEIPT' . ($r['payment_receipt_no'] ? ' (' . $r['payment_receipt_no'] . ')' : '');
            }
        }
        unset($r);
        return $rows;
    }

    /**
     * Receipts made from a row's Receipt button have the description "RECEIPT - ROOM 304 - <booking id> - <remarks>".
     * The list shows those parts in their own columns. They are NOT saved on the row itself: many reports find a
     * stay's payments by booking id / room, and would count the receipt in the room bill.
     */
    private static function fillReceiptRooms(array $rows): array
    {
        $parts = [];
        $names = [];
        foreach ($rows as $i => $r) {
            if (!isset($r['payment_receipt_no']) || !preg_match('/^RECEIPT - (?:ROOM (\S+)(?: - |$))?(.*)$/s', (string) $r['payment_type'], $m)) {
                continue;
            }
            $seg = $m[2] === '' ? [] : explode(' - ', $m[2]);
            $parts[$i] = [$m[1], $seg];
            for ($n = 1; $n <= count($seg); $n++) {
                $names[] = implode(' - ', array_slice($seg, 0, $n));
            }
        }
        if (!$parts) {
            return $rows;
        }
        // the part that is a real booking id; whatever follows it is the remark
        $known = [];
        foreach ([\App\Models\Reservation::class, \App\Models\CheckIn::class] as $model) {
            foreach ($model::whereIn('booking_id', array_unique($names))->get(['booking_id', 'company_name']) as $b) {
                $known[strtoupper(trim((string) $b->booking_id))] = $b->company_name;
            }
        }
        foreach ($parts as $i => [$room, $seg]) {
            $n = count($seg);
            while ($n > 0 && !array_key_exists(strtoupper(trim(implode(' - ', array_slice($seg, 0, $n)))), $known)) {
                $n--;
            }
            if ($n > 0) {
                $booking = trim(implode(' - ', array_slice($seg, 0, $n)));
                $rows[$i]['booking_id'] = $booking;
                $rows[$i]['company_name'] = $known[strtoupper($booking)];
            }
            $rows[$i]['room_number'] = $room;
            $rows[$i]['payment_type'] = trim(implode(' - ', array_slice($seg, $n))) ?: 'RECEIPT';
        }
        return $rows;
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'reservation_id' => 'nullable|integer',
            'booking_id'     => 'nullable|string',
            'phone_number'   => 'nullable|string',
            'room_number'    => 'nullable|string',
            'company_name'   => 'nullable|string',
            'guest_name'     => 'nullable|string',
            'payment_type'   => 'nullable|string',
            'cash'           => 'nullable|numeric',
            'upi'            => 'nullable|numeric',
            'card'           => 'nullable|numeric',
            'credit'         => 'nullable|numeric',
            'cheque'         => 'nullable|numeric',
            'refund'         => 'nullable|numeric',
            'bank'           => 'nullable|string',
            'bank_name'      => 'nullable|string',
            'account_name'   => 'nullable|string',
            'date'           => 'nullable|date',
            'time'           => 'nullable|string',
            'receipt_no'     => 'nullable|string',
        ]);

        $validated['bank'] = $this->resolveBank($validated, $request, null);
        $validated['date']      = $validated['date'] ?? date('Y-m-d');
        $validated['time']      = $validated['time'] ?? date('H:i:s');
        $validated['user_name'] = Auth::user() ? Auth::user()->name : ($request->user_name ?? 'Admin');

        $transaction = DayAmountTransaction::create($validated);
        return response()->json($transaction, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(DayAmountTransaction $dayAmountTransaction)
    {
        return response()->json($dayAmountTransaction);
    }

    /**
     * Update the specified resource in storage.
     */
    /**
     * Edit of a "CREDIT CLEARANCE" Day Amount row (super admin only). The row is one booking's allotment of a
     * credit clearance transfer, so its allotment (paid_amount) and the transfer's total_paid change with it;
     * the new total may not be more than the transferred amount. Mode / date go to the transfer too when it
     * has only this one booking. Nothing else (advances etc.) is touched.
     */
    private function updateCreditClearanceRow(Request $request, DayAmountTransaction $dat, array $v)
    {
        $role = strtolower(str_replace([' ', '_'], '', (string) ($request->user()?->role ?? '')));
        if ($role !== 'superadmin') {
            return response()->json(['message' => 'Only super admin can update a Credit Clearance receipt.'], 403);
        }

        $amt = round((float) ($v['old_amount'] ?? 0), 2);
        $mode = strtoupper(trim((string) ($v['old_pay_mode'] ?? ''))) ?: strtoupper((string) $dat->old_pay_mode);
        if ($amt <= 0 || !in_array($mode, ['CASH', 'UPI', 'CARD', 'CHEQUE', 'BANK', 'ONLINE'], true)) {
            return response()->json(['message' => 'Enter a valid amount and Trans. Mode.'], 422);
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $dat, $v, $amt, $mode) {
            $item = \App\Models\CreditClearanceItem::where('day_amount_transaction_id', $dat->id)->lockForUpdate()->first();
            $clearance = $item?->clearance;
            if ($item && $clearance) {
                $otherPaid = (float) $clearance->items()->where('id', '!=', $item->id)->sum('paid_amount');
                if ($otherPaid + $amt - (float) $clearance->amount > 0.009) {
                    abort(response()->json([
                        'message' => 'Amount is more than the transfer allows: Trans. amount ' . number_format((float) $clearance->amount, 2)
                            . ', other bookings ' . number_format($otherPaid, 2) . ', so at most ' . number_format(max(0, (float) $clearance->amount - $otherPaid), 2) . '.',
                    ], 422));
                }
            }

            $date = !empty($v['date']) ? date('Y-m-d', strtotime($v['date'])) : $dat->date;
            $dat->update([
                'cash'         => $mode === 'CASH' ? $amt : 0,
                'upi'          => $mode === 'UPI' ? $amt : 0,
                'card'         => $mode === 'CARD' ? $amt : 0,
                'cheque'       => $mode === 'CHEQUE' ? $amt : 0,
                'credit'       => 0,
                'refund'       => 0,
                'old_amount'   => $amt,
                'old_pay_mode' => $mode,
                'bank'         => $this->resolveBank($v, $request, $dat->bank),
                'tariff_by'    => $v['tariff_by'] ?? $dat->tariff_by,
                'user_name'    => $v['user_name'] ?? $dat->user_name,
                'date'         => $date,
                'receipt_date' => $date,
                'time'         => !empty($v['time']) ? $v['time'] : $dat->time,
            ]);
            $dat->update(['receipt_no' => \App\Models\CreditClearanceItem::receiptFor($dat, $mode, $amt)]);

            if ($item && $clearance) {
                $item->update(['paid_amount' => $amt]);
                $sync = ['total_paid' => round((float) $clearance->items()->sum('paid_amount'), 2)];
                if ($clearance->items()->count() === 1) {
                    $sync['pay_mode'] = $mode;
                    $sync['trans_date'] = $date;
                }
                $clearance->update($sync);
            }

            return response()->json(['message' => 'Transaction updated successfully', 'data' => $dat->fresh()]);
        });
    }

    public function update(Request $request, DayAmountTransaction $dayAmountTransaction)
    {

        $input = $request->all();
        // Normalize keys to lowercase for better compatibility with frontend
        $normalizedInput = [];
        foreach ($input as $key => $value) {
            $normalizedInput[strtolower($key)] = $value;
        }

        $validated = \Validator::make($normalizedInput, [
            'reservation_id'      => 'nullable|integer',
            'booking_id'          => 'nullable|string',
            'phone_number'        => 'nullable|string',
            'room_number'         => 'nullable|string',
            'company_name'        => 'nullable|string',
            'guest_name'          => 'nullable|string',
            'check_in_guest_name' => 'nullable|string',
            'guest_phone_no'      => 'nullable|string',
            'booking_type'        => 'nullable|string',
            'room_type'           => 'nullable|string',
            'payment_type'        => 'nullable|string',
            'cash'                => 'nullable|numeric',
            'upi'                 => 'nullable|numeric',
            'card'                => 'nullable|numeric',
            'credit'              => 'nullable|numeric',
            'cheque'              => 'nullable|numeric',
            'refund'              => 'nullable|numeric',
            'old_amount'          => 'nullable|numeric',
            'old_pay_mode'        => 'nullable|string',
            'adv_type'            => 'nullable|string',
            'tariff_by'           => 'nullable|string',
            'receipt_date'        => 'nullable|date',
            'bank'                => 'nullable',
            'bank_name'           => 'nullable|string',
            'account_name'        => 'nullable|string',
            'date'                => 'nullable|date',
            'time'                => 'nullable|string',
            'receipt_no'          => 'nullable|string',
            'user_name'           => 'nullable|string',
        ])->validate();

        // Refund voucher row: the amount stays a refund and its Refund Report entry changes with it
        if (strtoupper(trim((string) $dayAmountTransaction->payment_type)) === 'REFUND'
            && preg_match('/^VOC-(\d+)/i', (string) $dayAmountTransaction->receipt_no, $vm)) {
            return app(RefundReportController::class)->updateVoucher($dayAmountTransaction, (int) $vm[1], $validated);
        }

        // Payment Receipt row: the receipt and its row change together (room / booking shown in the list are not saved)
        if (strtoupper(trim((string) $dayAmountTransaction->adv_type)) === 'PAYMENT RECEIPT'
            && ($receipt = \App\Models\PaymentReceipt::where('day_amount_transaction_id', $dayAmountTransaction->id)->first())) {
            return app(PaymentReceiptController::class)->updateFromTransaction($receipt, $validated);
        }

        // Credit Clearance row (super admin only): the amount / mode change here and in its clearance allotment
        if (strtoupper(trim((string) $dayAmountTransaction->payment_type)) === 'CREDIT CLEARANCE') {
            return $this->updateCreditClearanceRow($request, $dayAmountTransaction, $validated);
        }

        $validated['bank'] = $this->resolveBank($validated, $request, $dayAmountTransaction->bank);

        // Capture original attributes BEFORE model update for accurate linking
        $origResId     = $dayAmountTransaction->reservation_id;
        $origBookingId = $dayAmountTransaction->booking_id;
        $origRoomNo    = $dayAmountTransaction->room_number;
        $origDate      = $dayAmountTransaction->date;
        $origTime      = $dayAmountTransaction->time;
        $origReceipt   = $dayAmountTransaction->receipt_no;
        $origAmount    = $dayAmountTransaction->old_amount ?? (($dayAmountTransaction->cash ?? 0) 
                         + ($dayAmountTransaction->upi ?? 0) 
                         + ($dayAmountTransaction->card ?? 0) 
                         + ($dayAmountTransaction->cheque ?? 0) 
                         + ($dayAmountTransaction->credit ?? 0));

        $paymentTypeStr = strtoupper($dayAmountTransaction->payment_type ?? '');
        $advTypeStr    = strtoupper($dayAmountTransaction->adv_type ?? '');
        $isAdvance     = str_contains($paymentTypeStr, 'ADV') || str_contains($advTypeStr, 'ADV') || $paymentTypeStr === 'ROOM ADVANCE';

        // Optional: Update receipt_no text if payment mode is changed
        if (!isset($validated['receipt_no']) && $dayAmountTransaction->receipt_no) {
            $mode = 'CASH';
            if (($validated['upi'] ?? 0) > 0) $mode = 'UPI';
            elseif (($validated['card'] ?? 0) > 0) $mode = 'CARD';
            elseif (($validated['cheque'] ?? 0) > 0) $mode = 'CHEQUE';
            elseif (($validated['credit'] ?? 0) > 0) $mode = 'CREDIT';

            // Replace old mode in receipt_no if it matches pattern Rcp-XXXX-MODE
            $currentReceipt = $dayAmountTransaction->receipt_no;
            $validated['receipt_no'] = preg_replace('/(CASH|UPI|CARD|CHEQUE|CREDIT)/i', $mode, $currentReceipt);
        }

        if ($dayAmountTransaction->adv_type === 'EXTRA') {
            $validated['adv_type'] = 'EXTRA';
        }

        // Changing ONE room's payment to a "Reservation" type would share it across all rooms of a multi-room
        // reservation (split equally); it stays that room's ROOM ADVANCE. An unchanged type is left as it is,
        // so a real booking-level Reservation Advance keeps being shared.
        foreach (['adv_type', 'payment_type'] as $typeKey) {
            if (!empty($validated[$typeKey])
                && strtoupper(trim((string) $validated[$typeKey])) !== strtoupper(trim((string) $dayAmountTransaction->{$typeKey}))) {
                $validated[$typeKey] = \App\Models\Advance::typeForRoomPayment(
                    $validated['reservation_id'] ?? $dayAmountTransaction->reservation_id,
                    $validated['room_number'] ?? $dayAmountTransaction->room_number,
                    $validated[$typeKey]
                );
            }
        }

        // Receipt Date can be corrected from the edit page. Only a plain YYYY-MM-DD `date` is taken (a full
        // timestamp converted through UTC once put a 06-12 payment on 05-12); anything else keeps the stored date.
        $storedDate = $dayAmountTransaction->getRawOriginal('date') ?: $dayAmountTransaction->getRawOriginal('receipt_date');
        $storedDateOnly = $storedDate ? substr((string) $storedDate, 0, 10) : null;
        $sentDate = trim((string) ($validated['date'] ?? ''));
        unset($validated['date'], $validated['receipt_date']);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $sentDate)) {
            $validated['date'] = $sentDate;
        } elseif ($storedDateOnly) {
            $validated['date'] = $storedDateOnly;
        }

        // An extra-service payment finds its account through the guest service of the same day: move that too
        if (!empty($validated['date']) && $storedDateOnly && $validated['date'] !== $storedDateOnly
            && strtoupper(trim((string) $dayAmountTransaction->adv_type)) === 'EXTRA') {
            $svc = \App\Models\GuestAdditionalService::where('room_number', $dayAmountTransaction->room_number)
                ->where('service_name', $dayAmountTransaction->payment_type)
                ->whereDate('transaction_date', $storedDateOnly)
                ->first();
            if ($svc) {
                $svcTime = $svc->transaction_date ? date('H:i:s', strtotime($svc->transaction_date)) : '00:00:00';
                $svc->update(['transaction_date' => $validated['date'] . ' ' . $svcTime]);
            }
        }

        if (isset($validated['date']) || isset($validated['receipt_date']) || isset($validated['time'])) {
            $d = $validated['date'] ?? $validated['receipt_date'] ?? $storedDate ?? date('Y-m-d');
            $t = $validated['time'] ?? $dayAmountTransaction->time ?? date('H:i:s');

            $dateOnly = explode(' ', trim((string)$d))[0];
            $timeOnly = explode(' ', trim((string)$t))[0];

            if (!empty($timeOnly)) {
                try {
                    $t = \Carbon\Carbon::parse($timeOnly)->format('H:i:s');
                } catch (\Exception $e) {
                    $t = date('H:i:s');
                }
            } else {
                $t = date('H:i:s');
            }

            try {
                $formattedDate = \Carbon\Carbon::parse($dateOnly)->format('Y-m-d');
            } catch (\Exception $e) {
                $formattedDate = date('Y-m-d');
            }

            $validated['date'] = $formattedDate;
            $validated['receipt_date'] = $formattedDate;
            $validated['time'] = $t;
            $validated['created_at'] = $formattedDate . ' ' . $t;
        }

        $dayAmountTransaction->update($validated);

        // --- NEW: SYNC BACK TO GUEST ADDITIONAL SERVICE ---
        if ($dayAmountTransaction->adv_type === 'EXTRA') {
            $service = null;
            // Linked by column (the ADS receipt number is the transaction serial, not the service id)
            if (!empty($dayAmountTransaction->guest_additional_service_id)) {
                $service = GuestAdditionalService::find($dayAmountTransaction->guest_additional_service_id);
            }

            if (!$service) {
                $service = GuestAdditionalService::where('reservation_id', $dayAmountTransaction->reservation_id)
                    ->where('room_number', $dayAmountTransaction->room_number)
                    ->whereRaw('LOWER(service_name) = ?', [strtolower(trim($dayAmountTransaction->payment_type))])
                    ->latest('id')
                    ->first();
            }

            if ($service) {
                $newPaid = ($validated['cash'] ?? $dayAmountTransaction->cash ?? 0)
                         + ($validated['upi'] ?? $dayAmountTransaction->upi ?? 0)
                         + ($validated['card'] ?? $dayAmountTransaction->card ?? 0)
                         + ($validated['credit'] ?? $dayAmountTransaction->credit ?? 0)
                         + ($validated['cheque'] ?? $dayAmountTransaction->cheque ?? 0);
                         
                $payModeInput = strtoupper(trim((string)($validated['old_pay_mode'] ?? $validated['pay_mode'] ?? $dayAmountTransaction->old_pay_mode ?? '')));
                $newMode = 'CASH';
                if (($validated['upi'] ?? $dayAmountTransaction->upi ?? 0) > 0) $newMode = 'UPI';
                elseif (($validated['card'] ?? $dayAmountTransaction->card ?? 0) > 0) $newMode = 'CARD';
                elseif (($validated['cheque'] ?? $dayAmountTransaction->cheque ?? 0) > 0) $newMode = 'CHEQUE';
                elseif (($validated['credit'] ?? $dayAmountTransaction->credit ?? 0) > 0) $newMode = 'CREDIT';
                elseif ($payModeInput === 'BANK' || $payModeInput === 'ONLINE') $newMode = 'BANK';
                elseif (!empty($payModeInput)) $newMode = $payModeInput;

                $newBalance = round((float)($service->total_charges ?? 0) - (float)$newPaid, 2);

                $resolvedAccountName = null;
                if (!empty($validated['bank'])) {
                    if (is_numeric($validated['bank'])) {
                        $acc = \App\Models\AccountName::find((int)$validated['bank']);
                        $resolvedAccountName = $acc ? $acc->account_name : $validated['bank'];
                    } else {
                        $resolvedAccountName = $validated['bank'];
                    }
                }

                $service->update([
                    'present_paid' => $newPaid,
                    'remaining_balance' => $newBalance,
                    'payment_mode' => $newMode,
                    'account_name' => $resolvedAccountName,
                ]);

                // Sync RoomWiseLedger
                if (class_exists('\App\Models\RoomWiseLedger')) {
                    $checkInId = $service->check_in_id;
                    if (!$checkInId && $service->reservation_id) {
                        $ci = \App\Models\CheckIn::where('reservation_id', $service->reservation_id)->first();
                        if ($ci) $checkInId = $ci->id;
                    }
                    if ($checkInId) {
                        \App\Models\RoomWiseLedger::syncFromCheckIn($checkInId);
                    }
                }
            }
        }

        // --- ALWAYS SYNC old_amount, old_pay_mode, AND receipt_no FOR ALL UPDATED TRANSACTIONS ---
        $calcTotalFromBreakdown = ($dayAmountTransaction->cash ?? 0) 
                                + ($dayAmountTransaction->upi ?? 0) 
                                + ($dayAmountTransaction->card ?? 0) 
                                + ($dayAmountTransaction->cheque ?? 0) 
                                + ($dayAmountTransaction->credit ?? 0);

        $newTotal = $calcTotalFromBreakdown;
        if ($newTotal == 0 && ($dayAmountTransaction->old_amount ?? 0) > 0) {
            $newTotal = (float)$dayAmountTransaction->old_amount;
        }

        $payModeInput = strtoupper(trim((string)($validated['old_pay_mode'] ?? $validated['pay_mode'] ?? $dayAmountTransaction->old_pay_mode ?? '')));
        $newMode = 'CASH';
        if (($dayAmountTransaction->upi ?? 0) > 0) $newMode = 'UPI';
        elseif (($dayAmountTransaction->card ?? 0) > 0) $newMode = 'CARD';
        elseif (($dayAmountTransaction->cheque ?? 0) > 0) $newMode = 'CHEQUE';
        elseif (($dayAmountTransaction->credit ?? 0) > 0) $newMode = 'CREDIT';
        elseif ($payModeInput === 'BANK' || $payModeInput === 'ONLINE') $newMode = 'BANK';
        elseif (!empty($payModeInput)) $newMode = $payModeInput;

        $txSyncData = [
            'old_amount'   => $newTotal,
            'old_pay_mode' => $newMode,
        ];
        if (empty($dayAmountTransaction->receipt_no) || preg_match('/Rcp-/i', $dayAmountTransaction->receipt_no)) {
            $txSyncData['receipt_no'] = 'Rcp-' . str_pad($dayAmountTransaction->id, 4, '0', STR_PAD_LEFT) . '-' . $newMode . ' ' . $newTotal . '/-';
        }
        $dayAmountTransaction->update($txSyncData);

        // --- NEW: SYNC BACK TO ADVANCE & RESERVATION ---
        // If this is an advance-related transaction, update the source Advance record
        if ($isAdvance) {
            $linkedAdvance = null;

            if ($origResId) {
                // Rooms of a multi-room reservation have advances of the same amount (e.g. 1000 each for
                // 301 / 302 / 304): look in this row's room first, otherwise editing 301's row changed 304's advance
                $roomScopes = $origRoomNo ? [$origRoomNo, null] : [null];
                foreach ($roomScopes as $scopeRoom) {
                    $scoped = fn () => \App\Models\Advance::where('reservation_id', $origResId)
                        ->when($scopeRoom, fn ($q) => $q->where('room_number', $scopeRoom));

                    // 1. Match exact original date/time (the advance created with this row)
                    if ($origDate) {
                        $linkedAdvance = $scoped()
                            ->where('date', $origDate)
                            ->when($origTime, function($q) use ($origTime) {
                                $q->where('time', $origTime);
                            })
                            ->latest('id')
                            ->first();
                    }

                    // 2. Match exact advance amount for this reservation
                    if (!$linkedAdvance) {
                        $linkedAdvance = $scoped()
                            ->where(function($q) use ($origAmount) {
                                $q->where('advance_amount', $origAmount)
                                  ->orWhere('advance_amount', round((float)$origAmount, 2));
                            })
                            ->latest('id')
                            ->first();
                    }

                    // 3. Fallback to latest advance (of this room when known)
                    if (!$linkedAdvance) {
                        $linkedAdvance = $scoped()->latest('id')->first();
                    }

                    if ($linkedAdvance) {
                        break;
                    }
                }
            }

            if (!$linkedAdvance && $origBookingId) {
                $linkedAdvance = \App\Models\Advance::where('booking_id', $origBookingId)
                    ->where(function($q) use ($origAmount) {
                        $q->where('advance_amount', $origAmount)
                          ->orWhere('advance_amount', round((float)$origAmount, 2));
                    })
                    ->latest('id')
                    ->first();

                if (!$linkedAdvance) {
                    $linkedAdvance = \App\Models\Advance::where('booking_id', $origBookingId)->latest('id')->first();
                }
            }

            if (!$linkedAdvance && $origRoomNo) {
                $linkedAdvance = \App\Models\Advance::where('room_number', $origRoomNo)
                    ->where('date', $origDate ?? date('Y-m-d'))
                    ->latest('id')
                    ->first();
            }

            if ($linkedAdvance) {
                // Sync the existing Advance record (NEVER creating a duplicate)
                $linkedAdvance->update([
                    'advance_amount' => $newTotal,
                    'pay_mode'       => $newMode,
                    'bank'           => $dayAmountTransaction->bank,
                    'advance_type'   => $dayAmountTransaction->adv_type ?? $linkedAdvance->advance_type,
                    'time'           => $dayAmountTransaction->time ?? $linkedAdvance->time,
                    'date'           => $dayAmountTransaction->date ?? $linkedAdvance->date,
                    'user_name'      => $dayAmountTransaction->user_name ?? $linkedAdvance->user_name,
                ]);
            }
        }

        return response()->json($dayAmountTransaction);
    }

    public function destroy(DayAmountTransaction $dayAmountTransaction)
    {
        // Refund voucher: its Refund Report entry goes with the row
        if (strtoupper(trim((string) $dayAmountTransaction->payment_type)) === 'REFUND'
            && preg_match('/^VOC-(\d+)/i', (string) $dayAmountTransaction->receipt_no, $vm)) {
            if (\App\Models\RefundReport::whereKey((int) $vm[1])->exists()) {
                return app(RefundReportController::class)->deleteVoucher((int) $vm[1]);
            }
        }

        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            // A Payment Receipt's row: the receipt goes too (so the Payment Receipts report and DAT stay the same)
            \App\Models\PaymentReceipt::where('day_amount_transaction_id', $dayAmountTransaction->id)->delete();

            // --- SYNC DELETE BACK TO GUEST ADDITIONAL SERVICE (EXTRA) ---
            if ($dayAmountTransaction->adv_type === 'EXTRA') {
                $service = null;
                // Linked by column (the ADS receipt number is the transaction serial, not the service id)
                if (!empty($dayAmountTransaction->guest_additional_service_id)) {
                    $service = \App\Models\GuestAdditionalService::find($dayAmountTransaction->guest_additional_service_id);
                }

                if (!$service) {
                    $service = \App\Models\GuestAdditionalService::where('reservation_id', $dayAmountTransaction->reservation_id)
                        ->where('room_number', $dayAmountTransaction->room_number)
                        ->whereRaw('LOWER(service_name) = ?', [strtolower(trim($dayAmountTransaction->payment_type))])
                        ->latest('id')
                        ->first();
                }

                if ($service) {
                    $resId = $service->reservation_id;
                    $checkInId = $service->check_in_id;
                    
                    $service->delete();
                    
                    // Sync to RoomWiseLedger
                    if (class_exists('\App\Models\RoomWiseLedger')) {
                        if (!$resId && $checkInId) {
                            $ci = \App\Models\CheckIn::find($checkInId);
                            if ($ci) $resId = $ci->reservation_id;
                        }
                        
                        if ($resId) {
                            $checkInsToSync = \App\Models\CheckIn::where('reservation_id', $resId)->get();
                            foreach ($checkInsToSync as $ciSync) {
                                \App\Models\RoomWiseLedger::syncFromCheckIn($ciSync->id);
                            }
                        } elseif ($checkInId) {
                            \App\Models\RoomWiseLedger::syncFromCheckIn($checkInId);
                        }
                    }
                }
            }

            // --- SYNC DELETE BACK TO ADVANCE & RESERVATION ---
            $paymentTypeStr = strtoupper($dayAmountTransaction->payment_type ?? '');
            $advTypeStr = strtoupper($dayAmountTransaction->adv_type ?? '');
            $isAdvance = str_contains($paymentTypeStr, 'ADV') || str_contains($advTypeStr, 'ADV') || $paymentTypeStr === 'ROOM ADVANCE';

            if ($isAdvance) {
                $origResId = $dayAmountTransaction->reservation_id;
                $origBookingId = $dayAmountTransaction->booking_id;
                $origRoomNo = $dayAmountTransaction->room_number;
                $origAmount = $dayAmountTransaction->old_amount ?? (($dayAmountTransaction->cash ?? 0) 
                            + ($dayAmountTransaction->upi ?? 0) 
                            + ($dayAmountTransaction->card ?? 0) 
                            + ($dayAmountTransaction->cheque ?? 0) 
                            + ($dayAmountTransaction->credit ?? 0));

                $linkedAdvance = null;

                if ($origResId) {
                    $linkedAdvance = \App\Models\Advance::where('reservation_id', $origResId)
                        ->where(function($q) use ($origAmount) {
                            $q->where('advance_amount', $origAmount)
                              ->orWhere('advance_amount', round((float)$origAmount, 2));
                        })
                        ->latest('id')
                        ->first();

                    if (!$linkedAdvance) {
                        $linkedAdvance = \App\Models\Advance::where('reservation_id', $origResId)->latest('id')->first();
                    }
                }

                if (!$linkedAdvance && $origBookingId) {
                    $linkedAdvance = \App\Models\Advance::where('booking_id', $origBookingId)->latest('id')->first();
                }

                if (!$linkedAdvance && $origRoomNo) {
                    $linkedAdvance = \App\Models\Advance::where('room_number', $origRoomNo)->latest('id')->first();
                }

                if ($linkedAdvance) {
                    $linkedAdvance->delete();
                }
            }

            // --- SYNC DELETE BACK TO CREDIT CLEARANCE ---
            // A "CREDIT CLEARANCE" row is one booking's allotment of a transfer: deleting it removes that
            // allotment, so its amount goes back to the Trans. No (to allot again) and the booking's
            // credit balance comes back (it can be cleared again)
            \App\Models\CreditClearanceItem::removeForDayAmount($dayAmountTransaction->id);

            $dayAmountTransaction->delete();
            \Illuminate\Support\Facades\DB::commit();
            return response()->json(['message' => 'Transaction deleted successfully']);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json(['error' => 'Failed to delete transaction', 'message' => $e->getMessage()], 500);
        }
    }

    public function summary(Request $request)
    {
        $targetDate = $request->query('date') ?? date('Y-m-d');
        // month_from: the "this_month" block becomes month_from .. date (TOTAL row of a chosen date range)
        $monthFrom = $request->query('month_from');
        $startOfMonth = ($monthFrom && strtotime($monthFrom) && $monthFrom <= $targetDate)
            ? date('Y-m-d', strtotime($monthFrom))
            : date('Y-m-01', strtotime($targetDate));

        $excludedTypes = [
            'STAY EXTENSION', 'CONTINUE CHECK IN', 'CONTINUE', 
            'CHECKIN UPDATE', 'CHECK IN UPDATE', 'CHECK-IN UPDATE',
            'CHECK IN REMOVE', 'CHECKIN REMOVE', 'CHECK-IN REMOVE',
            'RESERVATION SWITCH', 'PRINT BILL YES', 'PRINT BILL NO',
            'ROLLBACK CHECKOUT', 'ROLLBACK EXTEND', 'ROLLBACK-EXTEND', 'ROLLBACK',
            'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)',
            'TARIFF(CHANGE)', 'TARIFF (CHANGE)', 'TARIFF CHANGE', // rate-edit audit rows, not money
            'CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)',
            'CHECKIN(MISTAKE BOOKING)', 'CHECK IN (MISTAKE BOOKING)',
            'CHECKIN (MISTAKE BOOKING)', 'MISTAKE BOOKING',
            'RESERVATION (EDIT)', 'RESERVATION EDIT', 'RESERVATION(EDIT)',
            'RESERVATION UPDATE', 'RESERVATION (UPDATE)',
        ];

        // --- TARGET DATE TOTALS ---
        $todayTotals = DayAmountTransaction::where('date', $targetDate)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), $excludedTypes)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), $excludedTypes)
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%REMOVE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%REMOVE%')
            // Audit-only rows (Check In (Edit), Name/Phone Edit, CH-OUT (Time Update), Guest GST/Company...)
            // carry no money; '(EDIT)' / ' EDIT' patterns so that "CREDIT" is not caught
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%(EDIT)%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '% EDIT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%TIME UPDATE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%PRICE APPROVAL%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%CHECKOUTTIME%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'GUEST (%')
            // "BREAKFAST (TODAY)" / "(SETTLEMENT)" are log rows; a paid BREAKFAST service row is real money
            ->where(function ($q) {
                $q->whereNotNull('guest_additional_service_id')
                  ->orWhere(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'BREAKFAST%');
            })
            ->withoutClearedCredit()
            ->selectRaw('
                SUM(cash) as cash, 
                SUM(upi) as upi, 
                SUM(card) as card, 
                SUM(credit) as credit, 
                SUM(cheque) as cheque,
                (SUM(IFNULL(cash,0)) + SUM(IFNULL(upi,0)) + SUM(IFNULL(card,0)) + SUM(IFNULL(credit,0)) + SUM(IFNULL(cheque,0))) as total
            ')->first();

        // Target Date Refunds (sum of the report's own REFUND rows, so the box always matches the list)
        $todayRefunds = 0;
        try {
            $todayRefunds = \Illuminate\Support\Facades\DB::table('day_amount_transactions')
                ->where('date', $targetDate)
                ->sum('refund');
        } catch (\Exception $e) {}

        // --- YESTERDAY TOTALS ---
        $yesterdayDate = date('Y-m-d', strtotime('-1 day', strtotime($targetDate)));
        $yesterdayTotals = DayAmountTransaction::where('date', $yesterdayDate)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), $excludedTypes)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), $excludedTypes)
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%REMOVE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%REMOVE%')
            // Audit-only rows (Check In (Edit), Name/Phone Edit, CH-OUT (Time Update), Guest GST/Company...)
            // carry no money; '(EDIT)' / ' EDIT' patterns so that "CREDIT" is not caught
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%(EDIT)%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '% EDIT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%TIME UPDATE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%PRICE APPROVAL%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%CHECKOUTTIME%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'GUEST (%')
            // "BREAKFAST (TODAY)" / "(SETTLEMENT)" are log rows; a paid BREAKFAST service row is real money
            ->where(function ($q) {
                $q->whereNotNull('guest_additional_service_id')
                  ->orWhere(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'BREAKFAST%');
            })
            ->withoutClearedCredit()
            ->selectRaw('
                SUM(cash) as cash, 
                SUM(upi) as upi, 
                SUM(card) as card, 
                SUM(credit) as credit, 
                SUM(cheque) as cheque,
                (SUM(IFNULL(cash,0)) + SUM(IFNULL(upi,0)) + SUM(IFNULL(card,0)) + SUM(IFNULL(credit,0)) + SUM(IFNULL(cheque,0))) as total
            ')->first();

        // Yesterday Refunds
        $yesterdayRefunds = 0;
        try {
            $yesterdayRefunds = \Illuminate\Support\Facades\DB::table('day_amount_transactions')
                ->where('date', $yesterdayDate)
                ->sum('refund');
        } catch (\Exception $e) {}

        // --- MONTHLY TOTALS (From 1st of month to Target Date) ---
        $monthTotals = DayAmountTransaction::where('date', '>=', $startOfMonth)
            ->where('date', '<=', $targetDate)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), $excludedTypes)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), $excludedTypes)
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%MISTAKE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%REMOVE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), 'NOT LIKE', '%REMOVE%')
            // Audit-only rows (Check In (Edit), Name/Phone Edit, CH-OUT (Time Update), Guest GST/Company...)
            // carry no money; '(EDIT)' / ' EDIT' patterns so that "CREDIT" is not caught
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%(EDIT)%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '% EDIT%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%TIME UPDATE%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%PRICE APPROVAL%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%CHECKOUTTIME%')
            ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'GUEST (%')
            // "BREAKFAST (TODAY)" / "(SETTLEMENT)" are log rows; a paid BREAKFAST service row is real money
            ->where(function ($q) {
                $q->whereNotNull('guest_additional_service_id')
                  ->orWhere(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', 'BREAKFAST%');
            })
            ->withoutClearedCredit()
            ->selectRaw('
                SUM(cash) as cash, 
                SUM(upi) as upi, 
                SUM(card) as card, 
                SUM(credit) as credit, 
                SUM(cheque) as cheque,
                (SUM(IFNULL(cash,0)) + SUM(IFNULL(upi,0)) + SUM(IFNULL(card,0)) + SUM(IFNULL(credit,0)) + SUM(IFNULL(cheque,0))) as total
            ')->first();

        // Monthly Refunds
        $monthRefunds = 0;
        try {
            $monthRefunds = \Illuminate\Support\Facades\DB::table('day_amount_transactions')
                ->whereBetween('date', [$startOfMonth, $targetDate])
                ->sum('refund');
        } catch (\Exception $e) {}

        // --- ACCOUNTS BREAKDOWN ---
        $getAccounts = function($query) use ($excludedTypes) {
            $accounts = $query->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), $excludedTypes)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(adv_type)'), $excludedTypes)
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), 'NOT LIKE', '%SETTLEMENT%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(adv_type)'), 'NOT LIKE', '%SETTLEMENT%')
                // same audit exclusions as the report rows
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%(EDIT)%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '% EDIT%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%TIME UPDATE%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%MISTAKE%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%REMOVE%')
                ->get()
                ->groupBy(function($item) {
                    return strtoupper(trim($item->account_name ?? ''));
                })
                ->filter(function($group, $key) {
                    return $key !== '';
                })
                ->map(function($group) {
                    // These are the "MARINA UPI / KAMALA UPI" columns: only UPI money lands in the account.
                    // Cash and credit rows also carry the default account name and must not be counted.
                    return number_format($group->sum(fn ($item) => (float)($item->upi ?? 0)), 2, '.', '');
                })
                ->all();

            return empty($accounts) ? (object)[] : $accounts;
        };

        $todayAccounts = $getAccounts(DayAmountTransaction::where('date', $targetDate));
        $yesterdayAccounts = $getAccounts(DayAmountTransaction::where('date', $yesterdayDate));
        $monthAccounts = $getAccounts(DayAmountTransaction::where('date', '>=', $startOfMonth)->where('date', '<=', $targetDate));

        // Beverages UPI: each sale goes to the account chosen in Masters -> Beverages at the time of the sale
        $addBev = function ($accounts, $from, $to) {
            $accounts = (array) $accounts;
            foreach (self::stockSaleRows($from, $to) as $r) {
                $upi = (float) $r['upi'];
                $acc = strtoupper(trim((string) ($r['account_name'] ?? '')));
                if ($upi <= 0 || $acc === '') {
                    continue;
                }
                $accounts[$acc] = number_format((float) ($accounts[$acc] ?? 0) + $upi, 2, '.', '');
            }
            return empty($accounts) ? (object) [] : $accounts;
        };
        $todayAccounts = $addBev($todayAccounts, $targetDate, $targetDate);
        $yesterdayAccounts = $addBev($yesterdayAccounts, $yesterdayDate, $yesterdayDate);
        $monthAccounts = $addBev($monthAccounts, $startOfMonth, $targetDate);

        // Bank money (e.g. Credit Clearance transfers): rows paid in BANK / ONLINE mode keep the amount in
        // old_amount with no cash / upi / card / cheque / credit — the same rule as the rows' Bank column
        $bankSum = function ($from, $to) use ($excludedTypes) {
            return (float) DayAmountTransaction::where('date', '>=', $from)->where('date', '<=', $to)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), $excludedTypes)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), $excludedTypes)
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%MISTAKE%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%REMOVE%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%(EDIT)%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '% EDIT%')
                ->where(function ($q) {
                    $q->whereRaw("UPPER(COALESCE(old_pay_mode, '')) LIKE '%BANK%'")
                      ->orWhereRaw("UPPER(COALESCE(old_pay_mode, '')) = 'ONLINE'");
                })
                ->whereRaw('COALESCE(cash,0) <= 0 AND COALESCE(upi,0) <= 0 AND COALESCE(card,0) <= 0 AND COALESCE(cheque,0) <= 0 AND COALESCE(credit,0) <= 0')
                ->sum('old_amount');
        };

        // The same bank money per account (KAMALA / MARINA ...): used by Expenses Details to show what a
        // BANK account has left. Extra key bank_accounts; the boxes on the page do not use it.
        $bankAccounts = function ($from, $to) use ($excludedTypes) {
            $out = [];
            DayAmountTransaction::where('date', '>=', $from)->where('date', '<=', $to)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), $excludedTypes)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(adv_type, ""))'), $excludedTypes)
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%SETTLEMENT%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%MISTAKE%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%REMOVE%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '%(EDIT)%')
                ->where(\Illuminate\Support\Facades\DB::raw('UPPER(COALESCE(payment_type, ""))'), 'NOT LIKE', '% EDIT%')
                ->where(function ($q) {
                    $q->whereRaw("UPPER(COALESCE(old_pay_mode, '')) LIKE '%BANK%'")
                      ->orWhereRaw("UPPER(COALESCE(old_pay_mode, '')) = 'ONLINE'");
                })
                ->whereRaw('COALESCE(cash,0) <= 0 AND COALESCE(upi,0) <= 0 AND COALESCE(card,0) <= 0 AND COALESCE(cheque,0) <= 0 AND COALESCE(credit,0) <= 0')
                ->get()
                ->each(function ($r) use (&$out) {
                    $acc = strtoupper(trim((string) ($r->account_name ?? '')));
                    if ($acc !== '') {
                        $out[$acc] = ($out[$acc] ?? 0) + (float) $r->old_amount;
                    }
                });
            return $out;
        };
        $todayBankAccounts = $bankAccounts($targetDate, $targetDate);
        $yesterdayBankAccounts = $bankAccounts($yesterdayDate, $yesterdayDate);
        $monthBankAccounts = $bankAccounts($startOfMonth, $targetDate);

        // No Show credit (balance of a No Show with an advance paid) is added to credit and total, as in the rows list
        $noShowCredit = fn ($from, $to) => (float) collect($this->noShowCreditRows($from, $to))->sum(fn ($r) => (float) $r['credit']);
        foreach ([[$todayTotals, $targetDate, $targetDate], [$yesterdayTotals, $yesterdayDate, $yesterdayDate], [$monthTotals, $startOfMonth, $targetDate]] as [$tot, $f, $t]) {
            if ($tot) {
                $ns = $noShowCredit($f, $t);
                $bank = $bankSum($f, $t);
                $tot->credit = (float) ($tot->credit ?? 0) + $ns;
                $tot->bank = $bank;
                // Beverages (stock sales) money, as in the rows list
                $bev = self::stockSaleTotals($f, $t);
                $tot->cash = (float) ($tot->cash ?? 0) + $bev['cash'];
                $tot->upi = (float) ($tot->upi ?? 0) + $bev['upi'];
                $tot->card = (float) ($tot->card ?? 0) + $bev['card'];
                $tot->total = (float) ($tot->total ?? 0) + $ns + $bank + $bev['total'];
            }
        }

        // Expenses Details entries of this hotel are paid out of these boxes: take them off
        // (mode column + TOTAL; UPI ones also from their account box, e.g. KAMALA UPI)
        $takeExpenses = function ($tot, $accounts, $from, $to) {
            $ex = ExpenseController::deductions($from, $to);
            if ($tot) {
                foreach (['cash', 'upi', 'bank', 'card', 'cheque', 'total'] as $k) {
                    $tot->$k = (float) ($tot->$k ?? 0) - $ex[$k];
                }
            }
            $accounts = (array) $accounts;
            foreach ($ex['accounts'] as $acc => $amt) {
                $accounts[$acc] = number_format((float) ($accounts[$acc] ?? 0) - $amt, 2, '.', '');
            }
            return empty($accounts) ? (object) [] : $accounts;
        };
        $todayAccounts = $takeExpenses($todayTotals, $todayAccounts, $targetDate, $targetDate);
        $yesterdayAccounts = $takeExpenses($yesterdayTotals, $yesterdayAccounts, $yesterdayDate, $yesterdayDate);
        $monthAccounts = $takeExpenses($monthTotals, $monthAccounts, $startOfMonth, $targetDate);
        $takeBankExpenses = function ($bankAcc, $from, $to) {
            foreach (ExpenseController::deductions($from, $to)['bank_accounts'] as $acc => $amt) {
                $bankAcc[$acc] = ($bankAcc[$acc] ?? 0) - $amt;
            }
            return empty($bankAcc) ? (object) [] : array_map(fn ($v) => number_format($v, 2, '.', ''), $bankAcc);
        };
        $todayBankAccounts = $takeBankExpenses($todayBankAccounts, $targetDate, $targetDate);
        $yesterdayBankAccounts = $takeBankExpenses($yesterdayBankAccounts, $yesterdayDate, $yesterdayDate);
        $monthBankAccounts = $takeBankExpenses($monthBankAccounts, $startOfMonth, $targetDate);

        return response()->json([
            'target_date' => $targetDate,
            'yesterday_date' => $yesterdayDate,
            'today' => [
                'cash'   => number_format($todayTotals->cash ?? 0, 2, '.', ''),
                'upi'    => number_format($todayTotals->upi ?? 0, 2, '.', ''),
                'card'   => number_format($todayTotals->card ?? 0, 2, '.', ''),
                'credit' => number_format($todayTotals->credit ?? 0, 2, '.', ''),
                'bank'   => number_format($todayTotals->bank ?? 0, 2, '.', ''),
                'cheque' => number_format($todayTotals->cheque ?? 0, 2, '.', ''),
                'total'  => number_format($todayTotals->total ?? 0, 2, '.', ''),
                'refund' => number_format($todayRefunds, 2, '.', ''),
                'accounts' => $todayAccounts,
                'bank_accounts' => $todayBankAccounts
            ],
            'yesterday' => [
                'cash'   => number_format($yesterdayTotals->cash ?? 0, 2, '.', ''),
                'upi'    => number_format($yesterdayTotals->upi ?? 0, 2, '.', ''),
                'card'   => number_format($yesterdayTotals->card ?? 0, 2, '.', ''),
                'credit' => number_format($yesterdayTotals->credit ?? 0, 2, '.', ''),
                'bank'   => number_format($yesterdayTotals->bank ?? 0, 2, '.', ''),
                'cheque' => number_format($yesterdayTotals->cheque ?? 0, 2, '.', ''),
                'total'  => number_format($yesterdayTotals->total ?? 0, 2, '.', ''),
                'refund' => number_format($yesterdayRefunds, 2, '.', ''),
                'accounts' => $yesterdayAccounts,
                'bank_accounts' => $yesterdayBankAccounts
            ],
            'this_month' => [
                'cash'   => number_format($monthTotals->cash ?? 0, 2, '.', ''),
                'upi'    => number_format($monthTotals->upi ?? 0, 2, '.', ''),
                'card'   => number_format($monthTotals->card ?? 0, 2, '.', ''),
                'credit' => number_format($monthTotals->credit ?? 0, 2, '.', ''),
                'bank'   => number_format($monthTotals->bank ?? 0, 2, '.', ''),
                'cheque' => number_format($monthTotals->cheque ?? 0, 2, '.', ''),
                'total'  => number_format($monthTotals->total ?? 0, 2, '.', ''),
                'refund' => number_format($monthRefunds, 2, '.', ''),
                'accounts' => $monthAccounts,
                'bank_accounts' => $monthBankAccounts
            ]
        ]);
    }
}
