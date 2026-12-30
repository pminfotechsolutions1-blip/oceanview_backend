<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

use App\Models\Shift;
use App\Models\ShiftHandover;
use App\Models\DayAmountTransaction;
use App\Models\GuestAdditionalService;
use App\Models\RoomShift;

class ShiftController extends Controller
{
    public function pendingTally()
    {
        // Get the latest Open shift globally
        $shift = Shift::where('status', 'Open')->latest()->first();

        if (!$shift) {
            return response()->json(['requires_tally' => false]);
        }

        $dayAmountTransactions = $this->getShiftTransactionsAndServices($shift);
        $unifiedTransactions = $this->getUnifiedShiftActivity($shift, $dayAmountTransactions);

        $expectedBank = (float) $unifiedTransactions->sum(function ($t) {
            $pm = strtoupper(trim((string) ($t->old_pay_mode ?: $t->adv_type ?: $t->payment_type ?: '')));
            if (in_array($pm, ['BANK', 'ONLINE']) || str_contains($pm, 'BANK') || str_contains(strtoupper((string) ($t->receipt_no ?? '')), 'BANK')) {
                return (float) ($t->old_amount > 0 ? $t->old_amount : 0);
            }
            return 0;
        });

        return response()->json([
            'requires_tally' => true,
            'shift_id' => $shift->id,
            'previous_user' => $shift->user_name,
            'start_time' => $shift->start_time,
            'expected_cash' => (float) $unifiedTransactions->sum(fn($t) => (float) ($t->cash ?? 0)),
            'expected_upi' => (float) $unifiedTransactions->sum(fn($t) => (float) ($t->upi ?? 0)),
            'expected_card' => (float) $unifiedTransactions->sum(fn($t) => (float) ($t->card ?? 0)),
            'expected_bank' => $expectedBank,
            'expected_cheque' => (float) $unifiedTransactions->sum(fn($t) => (float) ($t->cheque ?? 0)),
            'expected_credit' => (float) $unifiedTransactions->sum(fn($t) => (float) ($t->credit ?? 0)),
            'expected_refund' => $this->calculateExpectedRefund($unifiedTransactions, $dayAmountTransactions),
            'expected_balance' => $this->calculateExpectedBalance($unifiedTransactions),
            // History on the login page: the same rows User Shift shows for this shift
            'transactions' => $this->splitBookingAdvance($this->finalizeShiftTransactions($unifiedTransactions)),
        ]);
    }

    public function checkPreviousUser(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
        ]);

        $search = trim($request->username);
        $user = \App\Models\User::where('username', $search)
            ->orWhere('name', $search)
            ->first();

        $shift = Shift::where('status', 'Open')->latest()->first();

        if ($shift) {
            $shiftUserNorm = strtoupper(trim($this->normalizeUserName($shift->user_name)));
            $inputNorm = strtoupper(trim($this->normalizeUserName($search)));
            $userDbNorm = $user ? strtoupper(trim($this->normalizeUserName($user->name))) : '';
            $usernameNorm = $user ? strtoupper(trim($this->normalizeUserName($user->username))) : '';

            $isMatch = ($shiftUserNorm === $inputNorm)
                || ($userDbNorm && $shiftUserNorm === $userDbNorm)
                || ($usernameNorm && $shiftUserNorm === $usernameNorm)
                || (strtoupper(trim($shift->user_name)) === strtoupper($search))
                || ($user && strtoupper(trim($shift->user_name)) === strtoupper(trim($user->name)));

            if ($isMatch) {
                return response()->json([
                    'is_previous_user' => true,
                    'shift_user_name' => $shift->user_name
                ]);
            }
        }

        return response()->json([
            'is_previous_user' => false,
            'shift_user_name' => $shift ? $shift->user_name : null
        ]);
    }

    public function start(Request $request)
    {
        $userName = $request->get('user_name') ?? $request->user()->name;
        if (!$userName) {
            return response()->json(['error' => 'user_name is required'], 400);
        }

        // If a shift is currently Open, return it directly without mutating its start_time
        $activeShift = Shift::where('status', 'Open')->latest()->first();
        if ($activeShift) {
            return response()->json([
                'message' => 'Shift is already open',
                'shift' => $activeShift
            ]);
        }

        // Determine starting time: check if the latest handover was made to this user
        $startTime = now();
        $latestHandover = ShiftHandover::latest()->first();
        if ($latestHandover && !empty($latestHandover->handed_over_to)) {
            $handoverUserNorm = strtoupper(trim($this->normalizeUserName($latestHandover->handed_over_to)));
            $inputNorm = strtoupper(trim($this->normalizeUserName($userName)));

            if ($handoverUserNorm === $inputNorm || strtoupper(trim($latestHandover->handed_over_to)) === strtoupper(trim($userName))) {
                if ($latestHandover->created_at) {
                    $startTime = $latestHandover->created_at;
                }
            }
        }

        $shift = Shift::create([
            'user_name' => $userName,
            'start_time' => $startTime,
            'status' => 'Open',
        ]);

        // Pull all existing Pending Amounts into the new shift and reset status to CHECKED-IN
        // (user_name is kept: it is the user who marked the amount pending)
        \App\Models\PendingAmount::query()->update([
            'shift_id'  => $shift->id,
            'status'    => 'CHECKED-IN',
        ]);

        return response()->json([
            'message' => 'Shift started successfully',
            'shift' => $shift
        ]);
    }

    public function end(Request $request)
    {
        $userName = $request->get('user_name') ?? $request->user()->name;
        if (!$userName) {
            return response()->json(['error' => 'user_name is required'], 400);
        }

        $shift = Shift::where('status', 'Open')
            ->latest()
            ->first();

        if (!$shift) {
            return response()->json(['error' => 'No active shift found'], 404);
        }

        // Do NOT end or close shift on logout. Shift remains Open until explicit tally/handover by next user.
        return response()->json([
            'message' => 'Shift remains open until handover by next user.',
            'shift' => $shift
        ]);
    }

    public function currentTotals(Request $request)
    {
        $userName = $request->get('user_name') ?? $request->user()->name;

        $shift = Shift::where('user_name', $userName)
            ->where('status', 'Open')
            ->latest()
            ->first();

        if (!$shift) {
            return response()->json(['error' => 'No active shift found'], 404);
        }

        $dayAmountTransactions = $this->getShiftTransactionsAndServices($shift);
        $unifiedTransactions = $this->getUnifiedShiftActivity($shift, $dayAmountTransactions);

        // Apply booking_id / room_number / guest_name search filter if present
        $search = $request->query('search') ?: $request->query('booking_id');
        if (!empty($search)) {
            $unifiedTransactions = $unifiedTransactions->filter(function ($tx) use ($search) {
                $bId = (string) ($tx->booking_id ?? '');
                $rNo = (string) ($tx->room_number ?? '');
                $gName = (string) ($tx->guest_name ?? $tx->check_in_guest_name ?? '');
                return (stripos($bId, $search) !== false) || (stripos($rNo, $search) !== false) || (stripos($gName, $search) !== false);
            })->values();
        }

        // Apply status/category filters (Check In, Check Out, Advance, Credit, Balance)
        $unifiedTransactions = $this->applyShiftFilter($request, $unifiedTransactions);

        // Convert all transactions using the exact same final mapping logic as details()
        $finalTransactions = $unifiedTransactions->map(function ($tx) {
            $rawAttributes = $tx->getAttributes();
            $arr = $tx->toArray();

            if (!isset($arr['cheque'])) {
                $arr['cheque'] = '0.00';
            }

            if (isset($rawAttributes['created_at'])) {
                $arr['created_at'] = $rawAttributes['created_at'];
            }

            $ptNorm = strtoupper(trim((string) ($arr['payment_type'] ?? '')));
            $stNorm = strtoupper(trim((string) ($arr['status'] ?? '')));
            $atNorm = strtoupper(trim((string) ($arr['adv_type'] ?? '')));

            if (str_contains($ptNorm, 'MISTAKE') || str_contains($stNorm, 'MISTAKE')) {
                $arr['total_gross']  = '0.00';
                $arr['gross_amount'] = '0.00';
                $arr['old_amount']   = '0.00';
                $arr['cash']         = '0.00';
                $arr['upi']          = '0.00';
                $arr['card']         = '0.00';
                $arr['bank']         = '0.00';
                $arr['cheque']       = '0.00';
                $arr['credit']       = '0.00';
                $arr['payment']      = '0.00';
                $arr['payment_amt']  = '0.00';
                $arr['advance_amt']  = '0.00';
                $arr['advance']      = '0.00';
                $arr['balance_amt']  = '0.00';
                $arr['balance']      = '0.00';
                $arr['single_advance'] = '0.00';
                $arr['pay_mode']     = '';
                $arr['old_pay_mode'] = '';
            }

            if (!empty($arr['payment_type']) && (
                str_contains($ptNorm, 'GUEST') ||
                str_contains($ptNorm, 'EDIT') ||
                str_contains($ptNorm, 'BREAKFAST') ||
                str_contains($ptNorm, 'CANCEL')
            )) {
                $arr['status'] = $arr['payment_type'];
            } else {
                $currentStatus = strtoupper(trim((string) ($arr['status'] ?? '')));
                if ($currentStatus === 'CHECKED-IN' || $currentStatus === 'CHECKED_IN') {
                    $arr['status'] = 'CHECK IN';
                } elseif ($currentStatus === 'CHECKED-OUT' || $currentStatus === 'CHECKED_OUT') {
                    $arr['status'] = 'CHECK OUT';
                }
            }

            $recType = strtoupper(trim((string) ($rawAttributes['record_type'] ?? $arr['record_type'] ?? '')));
            if ($recType === 'CHECKED_OUT') {
                $arr['balance_amt'] = '0.00';
                $arr['balance'] = '0.00';
            }

            // Only Early Check-In rows; "CHECK OUT (EARLY)" also contains EARLY and must not be relabelled
            if (str_contains($ptNorm, 'EARLY CHECK') || str_contains($stNorm, 'EARLY CHECK') || str_contains($atNorm, 'EARLY CHECK')) {
                $isEarlySettlement = str_contains($ptNorm, 'SETTLEMENT') || str_contains($stNorm, 'SETTLEMENT') || str_contains($atNorm, 'SETTLEMENT');

                if ($isEarlySettlement) {
                    // Settled Early Checkin: keep the "(Settlement)" label, use the real paid amount, balance cleared
                    $advVal = (float) ($arr['old_amount'] ?? $arr['advance_amt'] ?? $arr['advance'] ?? 0);
                    if ($advVal < 0) $advVal = 0;
                    $grossVal = (float) ($arr['total_gross'] ?? $arr['gross_amount'] ?? $advVal);
                    if ($grossVal <= 0) $grossVal = $advVal;
                    $balVal = 0;
                } else {
                    // Use the amount actually paid (0 when payment is pending) - no default advance
                    $advVal = (float) ($arr['old_amount'] ?? $arr['advance_amt'] ?? $arr['advance'] ?? 0);
                    if ($advVal < 0) $advVal = 0;
                    $grossVal = (float) ($arr['total_gross'] ?? $arr['gross_amount'] ?? $advVal);
                    if ($grossVal <= 0) $grossVal = $advVal;
                    $balVal = max(0, $grossVal - $advVal);
                }

                $fmtAdv = number_format($advVal, 2, '.', '');
                $fmtGross = number_format($grossVal, 2, '.', '');
                $fmtBal = number_format($balVal, 2, '.', '');

                $earlyLabel = $isEarlySettlement ? 'Early Checkin (Settlement)' : 'Early Checkin';
                $arr['status'] = $earlyLabel;
                $arr['payment_type'] = $earlyLabel;
                $arr['total_gross'] = $fmtGross;
                $arr['gross_amount'] = $fmtGross;
                $arr['payment'] = '0.00';
                $arr['payment_amt'] = '0.00';
                $arr['advance'] = $fmtAdv;
                $arr['advance_amt'] = $fmtAdv;
                $arr['balance'] = $fmtBal;
                $arr['balance_amt'] = $fmtBal;
            }

            // Late checkout is shown as "Check Out (Late Time)" (same as User Date Wise report). A "Late Check Out"
            // additional service is a charge while the guest is still in, not a checkout: "Late Checkout"
            $isServiceRow = !empty($arr['guest_additional_service_id']) || str_starts_with((string) ($arr['id'] ?? ''), 'SRV-')
                || strtoupper((string) ($arr['adv_type'] ?? '')) === 'EXTRA';
            foreach (['status', 'payment_type'] as $lk) {
                $lv = strtoupper(str_replace(['-', '  '], ' ', trim((string) ($arr[$lk] ?? ''))));
                if ($isServiceRow && in_array($lv, ['LATE CHECKOUT (SETTLEMENT)', 'LATE CHECK OUT (SETTLEMENT)'])) {
                    $arr[$lk] = 'Late Checkout (Settlement)'; // same label as User Date Wise
                } elseif (in_array($lv, ['LATE CHECKOUT', 'LATE CHECK OUT'])) {
                    $arr[$lk] = $isServiceRow ? 'Late Checkout' : 'Check Out (Late Time)';
                } elseif (str_contains($lv, 'TIME UPDATE') || str_contains($lv, 'CHECKOUTTIME')) {
                    $arr[$lk] = 'Check Out (Time Update)';
                } elseif (preg_match('/^PRINT ?BILL (YES|NO)$/', $lv, $pb)) {
                    // shown as "Print Bill (Yes)" / "Print Bill (No)"
                    $arr[$lk] = 'Print Bill (' . ucfirst(strtolower($pb[1])) . ')';
                }
            }
            $this->applyStayTypeCheckoutLabel($arr);
            $this->zeroAuditRowMoney($arr);
            $this->fillRoomShiftMoney($arr);

            return $arr;
        })->values();

        $expectedBank = (float) $finalTransactions->sum(function ($t) {
            $pm = strtoupper(trim((string) ($t['old_pay_mode'] ?? $t['adv_type'] ?? $t['payment_type'] ?? '')));
            if (in_array($pm, ['BANK', 'ONLINE']) || str_contains($pm, 'BANK') || str_contains(strtoupper((string) ($t['receipt_no'] ?? '')), 'BANK')) {
                return (float) ($t['old_amount'] > 0 ? $t['old_amount'] : 0);
            }
            return 0;
        });

        return response()->json([
            'shift_id' => $shift->id,
            'start_time' => $shift->start_time,
            'expected_cash' => (float) $finalTransactions->sum(fn($t) => (float) ($t['cash'] ?? 0)),
            'expected_upi' => (float) $finalTransactions->sum(fn($t) => (float) ($t['upi'] ?? 0)),
            'expected_card' => (float) $finalTransactions->sum(fn($t) => (float) ($t['card'] ?? 0)),
            'expected_bank' => $expectedBank,
            'expected_cheque' => (float) $finalTransactions->sum(fn($t) => (float) ($t['cheque'] ?? 0)),
            'expected_credit' => (float) $finalTransactions->sum(fn($t) => (float) ($t['credit'] ?? 0)),
            'expected_refund' => $this->calculateExpectedRefund($unifiedTransactions, $dayAmountTransactions),
            'expected_balance' => (float) $finalTransactions->sum(fn($t) => (float) ($t['balance'] ?? $t['balance_amt'] ?? 0)),
            'expected_beverages' => $this->beveragesTotal($dayAmountTransactions),
            'transactions' => $this->splitBookingAdvance($finalTransactions),
        ]);
    }

    public function handover(Request $request)
    {
        $validated = $request->validate([
            'shift_id' => 'required|exists:shifts,id',
            'actual_cash' => 'required|numeric',
            'actual_upi' => 'required|numeric',
            'actual_card' => 'required|numeric',
            'handed_over_to' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $shift = Shift::findOrFail($validated['shift_id']);

        if ($shift->status === 'Closed') {
            return response()->json(['error' => 'Shift is already closed'], 400);
        }

        $transactions = $this->getShiftTransactionsAndServices($shift);

        $expectedCash = $transactions->sum('cash');
        $expectedUpi = $transactions->sum('upi');
        $expectedCard = $transactions->sum('card');

        $differenceAmount = ($validated['actual_cash'] + $validated['actual_upi'] + $validated['actual_card'])
            - ($expectedCash + $expectedUpi + $expectedCard);

        // Find the next open shift (excluding the one we are currently closing)
        $openShift = Shift::where('status', 'Open')
            ->where('id', '!=', $shift->id)
            ->latest()
            ->first();

        \DB::transaction(function () use ($shift, $validated, $expectedCash, $expectedUpi, $expectedCard, $differenceAmount, $openShift) {
            $shift->update([
                'end_time' => $shift->end_time ?? now(),
                'status' => 'Closed',
            ]);

            $newUser = $validated['handed_over_to'];
            $oldUser = $shift->user_name;
            $combinedUserName = $newUser . ' (' . $oldUser . ')';

            // Add 1 second to make sure it is strictly inside the new shift
            $forwardTime = $openShift ? \Carbon\Carbon::parse($openShift->start_time)->addSecond() : now();

            // Do not mutate historical created_at on handover so historical check-in records are preserved in previous shifts

            $handoverTime = now();
            ShiftHandover::create([
                'shift_id' => $shift->id,
                'handed_over_to' => $validated['handed_over_to'],
                'expected_cash' => $expectedCash,
                'actual_cash' => $validated['actual_cash'],
                'expected_upi' => $expectedUpi,
                'actual_upi' => $validated['actual_upi'],
                'expected_card' => $expectedCard,
                'actual_card' => $validated['actual_card'],
                'difference_amount' => $differenceAmount,
                'notes' => $validated['notes'],
                'created_at' => $handoverTime,
                'updated_at' => $handoverTime,
            ]);

            if (!empty($validated['handed_over_to'])) {
                $recipient = trim($validated['handed_over_to']);
                $existingOpen = Shift::where('status', 'Open')->where('id', '!=', $shift->id)->first();
                if (!$existingOpen) {
                    $newShift = Shift::create([
                        'user_name' => $recipient,
                        'start_time' => $handoverTime,
                        'status' => 'Open',
                    ]);
                    $targetShiftId = $newShift->id;
                } else {
                    $targetShiftId = $existingOpen->id;
                }

                \App\Models\PendingAmount::query()->update([
                    'shift_id'  => $targetShiftId,
                    'status'    => 'CHECKED-IN',
                ]);
            }
        });

        return response()->json([
            'message' => 'Shift closed and handover completed successfully'
        ]);
    }

    public function history(Request $request)
    {
        $adminUserNames = \App\Models\User::whereIn(\DB::raw('LOWER(role)'), ['superadmin', 'admin', 'super_admin'])
            ->pluck('name')
            ->map(fn($n) => strtoupper(trim($n)))
            ->toArray();
        $adminUserNames = array_unique(array_merge($adminUserNames, ['PRABHU', 'PRUBHU', 'SESHU', 'RAMESH']));

        $shifts = Shift::with('handover')
            ->whereNotIn(\DB::raw('UPPER(user_name)'), $adminUserNames)
            ->orderBy('id', 'desc')
            ->paginate(50);

        return response()->json($shifts);
    }

    public function details(Request $request, $id)
    {
        $shift = Shift::with('handover')->findOrFail($id);

        $dayAmountTransactions = $this->getShiftTransactionsAndServices($shift)->sortBy('created_at');
        $unifiedTransactions = $this->getUnifiedShiftActivity($shift, $dayAmountTransactions);
        
        \Illuminate\Support\Facades\Log::info("SHIFT_DETAILS_DEBUG_LOG", [
            'shift_id' => $id,
            'total_tx_count' => $unifiedTransactions->count()
        ]);

        // Apply booking_id / room_number / guest_name search filter if present
        $search = $request->query('search') ?: $request->query('booking_id');
        if (!empty($search)) {
            $unifiedTransactions = $unifiedTransactions->filter(function ($tx) use ($search) {
                $bId = (string) ($tx->booking_id ?? '');
                $rNo = (string) ($tx->room_number ?? '');
                $gName = (string) ($tx->guest_name ?? $tx->check_in_guest_name ?? '');
                return (stripos($bId, $search) !== false) || (stripos($rNo, $search) !== false) || (stripos($gName, $search) !== false);
            })->values();
        }

        // Apply status/category filters (Check In, Check Out, Advance, Credit, Balance)
        $unifiedTransactions = $this->applyShiftFilter($request, $unifiedTransactions);

        $finalTransactions = $this->finalizeShiftTransactions($unifiedTransactions);

        $summary = [
            'expected_cash' => (float) $finalTransactions->sum(fn($t) => (float) ($t['cash'] ?? 0)),
            'expected_upi' => (float) $finalTransactions->sum(fn($t) => (float) ($t['upi'] ?? 0)),
            'expected_card' => (float) $finalTransactions->sum(fn($t) => (float) ($t['card'] ?? 0)),
            'expected_bank' => (float) $finalTransactions->sum(fn($t) => (float) ($t['bank'] ?? 0)),
            'expected_cheque' => (float) $finalTransactions->sum(fn($t) => (float) ($t['cheque'] ?? 0)),
            'expected_credit' => (float) $finalTransactions->sum(fn($t) => (float) ($t['credit'] ?? 0)),
            'expected_refund' => $this->calculateExpectedRefund($unifiedTransactions, $dayAmountTransactions),
            'expected_balance' => (float) $finalTransactions->sum(fn($t) => (float) ($t['balance'] ?? $t['balance_amt'] ?? 0)),
            // Beverages (stock sales) total of the shift, any pay mode
            'expected_beverages' => $this->beveragesTotal($dayAmountTransactions),
            'total_transactions_count' => $finalTransactions->count(),
        ];

        return response()->json([
            'shift' => $shift,
            'summary' => $summary,
            'transactions' => $this->splitBookingAdvance($finalTransactions)
        ]);
    }

    /**
     * Shift rows as User Shift shows them (arrays with labels / amounts fixed). Also used by the login
     * page History, so both list the same rows.
     */
    private function finalizeShiftTransactions($unifiedTransactions)
    {
        // Convert all transactions to arrays, forcefully fixing status for mock records.
        // This is the final override — no model accessor can interfere after this step.
        return $unifiedTransactions->map(function ($tx) {
            $rawAttributes = $tx->getAttributes();
            $arr = $tx->toArray();

            if (!isset($arr['cheque'])) {
                $arr['cheque'] = '0.00';
            }

            if (isset($rawAttributes['created_at'])) {
                $arr['created_at'] = $rawAttributes['created_at'];
            }

            // Beverages with pay mode PENDING: not paid yet, the whole amount is balance
            if (str_starts_with((string) ($arr['id'] ?? ''), 'STK-')) {
                $bevBal = strtoupper((string) ($arr['pay_mode'] ?? '')) === 'PENDING'
                    ? number_format((float) ($arr['gross_amount'] ?? 0), 2, '.', '') : '0.00';
                $arr['balance'] = $bevBal;
                $arr['balance_amt'] = $bevBal;
            }

            // ── Final override: force all financials to 0 for Mistake Booking records ──
            $ptNorm = strtoupper(trim((string) ($arr['payment_type'] ?? '')));
            $stNorm = strtoupper(trim((string) ($arr['status'] ?? '')));
            if (str_contains($ptNorm, 'MISTAKE') || str_contains($stNorm, 'MISTAKE')) {
                $arr['total_gross']  = '0.00';
                $arr['gross_amount'] = '0.00';
                $arr['old_amount']   = '0.00';
                $arr['cash']         = '0.00';
                $arr['upi']          = '0.00';
                $arr['card']         = '0.00';
                $arr['bank']         = '0.00';
                $arr['cheque']       = '0.00';
                $arr['credit']       = '0.00';
                $arr['payment']      = '0.00';
                $arr['payment_amt']  = '0.00';
                $arr['advance_amt']  = '0.00';
                $arr['advance']      = '0.00';
                $arr['balance_amt']  = '0.00';
                $arr['balance']      = '0.00';
                $arr['single_advance'] = '0.00';
                $arr['pay_mode']     = '';
                $arr['old_pay_mode'] = '';
            }
            // ─────────────────────────────────────────────────────────────────────────

            $pType = strtoupper(trim((string) ($arr['payment_type'] ?? '')));
            if (!empty($arr['payment_type']) && (
                str_contains($pType, 'GUEST') ||
                str_contains($pType, 'EDIT') ||
                str_contains($pType, 'BREAKFAST') ||
                str_contains($pType, 'CANCEL')
            )) {
                $arr['status'] = $arr['payment_type'];
            } else {
                $currentStatus = strtoupper(trim((string) ($arr['status'] ?? '')));
                if ($currentStatus === 'CHECKED-IN' || $currentStatus === 'CHECKED_IN') {
                    $arr['status'] = 'CHECK IN';
                } elseif ($currentStatus === 'CHECKED-OUT' || $currentStatus === 'CHECKED_OUT') {
                    $arr['status'] = 'CHECK OUT';
                }
            }

            // Override balance for CHECK_IN_CREATED activity records so stay tariff balance is not counted as payment transaction balance
            $recType = strtoupper(trim((string) ($rawAttributes['record_type'] ?? $arr['record_type'] ?? '')));
            if ($recType === 'CHECKED_OUT') {
                $arr['balance_amt'] = '0.00';
                $arr['balance'] = '0.00';
            }

            // Override financials for Early Check-In Charges to match User Date Wise Entry Report: Payment=0.00, Advance=400.00, Balance=400.00
            $ptNorm = strtoupper(trim((string) ($arr['payment_type'] ?? '')));
            $stNorm = strtoupper(trim((string) ($arr['status'] ?? '')));
            $atNorm = strtoupper(trim((string) ($arr['adv_type'] ?? '')));
            // Only Early Check-In rows; "CHECK OUT (EARLY)" also contains EARLY and must not be relabelled
            if (str_contains($ptNorm, 'EARLY CHECK') || str_contains($stNorm, 'EARLY CHECK') || str_contains($atNorm, 'EARLY CHECK')) {
                $isEarlySettlement = str_contains($ptNorm, 'SETTLEMENT') || str_contains($stNorm, 'SETTLEMENT') || str_contains($atNorm, 'SETTLEMENT');

                if ($isEarlySettlement) {
                    // Settled Early Checkin: keep the "(Settlement)" label, use the real paid amount, balance cleared
                    $advVal = (float) ($arr['old_amount'] ?? $arr['advance_amt'] ?? $arr['advance'] ?? 0);
                    if ($advVal < 0) $advVal = 0;
                    $grossVal = (float) ($arr['total_gross'] ?? $arr['gross_amount'] ?? $advVal);
                    if ($grossVal <= 0) $grossVal = $advVal;
                    $balVal = 0;
                } else {
                    // Use the amount actually paid (0 when payment is pending) - no default advance
                    $advVal = (float) ($arr['old_amount'] ?? $arr['advance_amt'] ?? $arr['advance'] ?? 0);
                    if ($advVal < 0) $advVal = 0;
                    $grossVal = (float) ($arr['total_gross'] ?? $arr['gross_amount'] ?? $advVal);
                    if ($grossVal <= 0) $grossVal = $advVal;
                    $balVal = max(0, $grossVal - $advVal);
                }

                $fmtAdv = number_format($advVal, 2, '.', '');
                $fmtGross = number_format($grossVal, 2, '.', '');
                $fmtBal = number_format($balVal, 2, '.', '');

                $earlyLabel = $isEarlySettlement ? 'Early Checkin (Settlement)' : 'Early Checkin';
                $arr['status'] = $earlyLabel;
                $arr['payment_type'] = $earlyLabel;
                $arr['total_gross'] = $fmtGross;
                $arr['gross_amount'] = $fmtGross;
                $arr['payment'] = '0.00';
                $arr['payment_amt'] = '0.00';
                $arr['advance'] = $fmtAdv;
                $arr['advance_amt'] = $fmtAdv;
                $arr['balance'] = $fmtBal;
                $arr['balance_amt'] = $fmtBal;
            }

            // Late checkout is shown as "Check Out (Late Time)" (same as User Date Wise report). A "Late Check Out"
            // additional service is a charge while the guest is still in, not a checkout: "Late Checkout"
            $isServiceRow = !empty($arr['guest_additional_service_id']) || str_starts_with((string) ($arr['id'] ?? ''), 'SRV-')
                || strtoupper((string) ($arr['adv_type'] ?? '')) === 'EXTRA';
            foreach (['status', 'payment_type'] as $lk) {
                $lv = strtoupper(str_replace(['-', '  '], ' ', trim((string) ($arr[$lk] ?? ''))));
                if ($isServiceRow && in_array($lv, ['LATE CHECKOUT (SETTLEMENT)', 'LATE CHECK OUT (SETTLEMENT)'])) {
                    $arr[$lk] = 'Late Checkout (Settlement)'; // same label as User Date Wise
                } elseif (in_array($lv, ['LATE CHECKOUT', 'LATE CHECK OUT'])) {
                    $arr[$lk] = $isServiceRow ? 'Late Checkout' : 'Check Out (Late Time)';
                } elseif (str_contains($lv, 'TIME UPDATE') || str_contains($lv, 'CHECKOUTTIME')) {
                    $arr[$lk] = 'Check Out (Time Update)';
                } elseif (preg_match('/^PRINT ?BILL (YES|NO)$/', $lv, $pb)) {
                    // shown as "Print Bill (Yes)" / "Print Bill (No)"
                    $arr[$lk] = 'Print Bill (' . ucfirst(strtolower($pb[1])) . ')';
                }
            }
            $this->applyStayTypeCheckoutLabel($arr);
            $this->zeroAuditRowMoney($arr);
            $this->fillRoomShiftMoney($arr);

            return $arr;
        })->values();
    }

    public function getShiftEndTimeLimit($shift)
    {
        $nextShiftStartTime = Shift::where('start_time', '>', $shift->start_time)
            ->orderBy('start_time', 'asc')
            ->value('start_time');

        // If a next shift exists, limit this shift up to the next shift's start time
        if ($nextShiftStartTime) {
            return $nextShiftStartTime;
        }

        // If no next shift exists yet, do not cut off transactions
        return null;
    }

    public function getShiftWindowStart($shift)
    {
        $prevShiftEndTime = Shift::where('id', '<', $shift->id)
            ->whereNotNull('end_time')
            ->orderBy('id', 'desc')
            ->value('end_time');

        if ($prevShiftEndTime) {
            $shiftWindowStart = $prevShiftEndTime;
            if ($shift->start_time && \Carbon\Carbon::parse($shift->start_time)->lt(\Carbon\Carbon::parse($shiftWindowStart))) {
                $shiftWindowStart = $shift->start_time;
            }
            return $shiftWindowStart;
        }

        if ($shift && $shift->start_time) {
            return $shift->start_time;
        }

        return null;
    }

    public function getUnifiedShiftActivity($shift, $dayAmountTransactions)
    {
        $endTimeLimit = $this->getShiftEndTimeLimit($shift);
        $shiftWindowStart = $this->getShiftWindowStart($shift);

        $isClosedShift = !isset($shift->status) || strtoupper(trim($shift->status)) !== 'OPEN' || !empty($shift->end_time);

        $shiftUserNorm = strtolower(trim($shift->user_name ?? ''));

        $createdCheckInsQuery = \App\Models\CheckIn::query();
        if ($shiftWindowStart) {
            $createdCheckInsQuery->where('created_at', '>=', $shiftWindowStart);
        }

        $updatedCheckInsQuery = \App\Models\CheckIn::whereRaw('TIMESTAMPDIFF(SECOND, created_at, updated_at) >= 2')
            ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'checked-out', 'CHECKED-OUT']);
        if ($shiftWindowStart) {
            $updatedCheckInsQuery->where('updated_at', '>=', $shiftWindowStart);
        }

        $checkedOutQuery = \App\Models\CheckIn::whereIn('status', ['Checked-Out', 'Checked-out', 'checked-out', 'CHECKED-OUT']);
        if ($shiftWindowStart) {
            $checkedOutQuery->where('updated_at', '>=', $shiftWindowStart);
        }

        $roomShiftsQuery = RoomShift::query();
        if ($shiftWindowStart) {
            $roomShiftsQuery->where('created_at', '>=', $shiftWindowStart);
        }

        // Maintenance CREATED during this shift
        $maintenanceCreatedQuery = \App\Models\Maintenance::whereColumn('created_at', '=', 'updated_at');
        if ($shiftWindowStart) {
            $maintenanceCreatedQuery->where('created_at', '>=', $shiftWindowStart);
        }

        // Maintenance UPDATED during this shift (excluding exact moment of creation)
        $maintenanceUpdatedQuery = \App\Models\Maintenance::whereColumn('updated_at', '>', 'created_at');
        if ($shiftWindowStart) {
            $maintenanceUpdatedQuery->where('updated_at', '>=', $shiftWindowStart);
        }

        if ($endTimeLimit) {
            $createdCheckInsQuery->where('created_at', '<=', $endTimeLimit);
            $updatedCheckInsQuery->where('updated_at', '<=', $endTimeLimit);
            $checkedOutQuery->where('updated_at', '<=', $endTimeLimit);
            $roomShiftsQuery->where('created_at', '<=', $endTimeLimit);
            $maintenanceCreatedQuery->where('created_at', '<=', $endTimeLimit);
            $maintenanceUpdatedQuery->where('updated_at', '<=', $endTimeLimit);
        }

        $mappedTransactions = $dayAmountTransactions->map(function ($item) {
            $item->record_type = 'DAY_AMOUNT_TRANSACTION';

            if (!empty($item->date)) {
                $dateOnly = explode(' ', trim($item->date))[0];
                $timeOnly = !empty($item->time) ? trim(explode(' ', trim($item->time))[0]) : '';
                if (empty($timeOnly) || $timeOnly === '00:00:00' || $timeOnly === '00:00') {
                    if (!empty($item->created_at)) {
                        $timeOnly = \Carbon\Carbon::parse($item->created_at)->setTimezone('Asia/Kolkata')->format('H:i:s');
                    } else {
                        $timeOnly = '00:00:00';
                    }
                }
                try {
                    $cObj = \Carbon\Carbon::parse($dateOnly . ' ' . $timeOnly);
                    $item->action_time = \Carbon\Carbon::parse($item->created_at)->setTimezone('Asia/Kolkata');
                } catch (\Exception $e) {
                    $item->action_time = \Carbon\Carbon::parse($item->created_at)->setTimezone('Asia/Kolkata');
                }
            } else {
                $item->action_time = \Carbon\Carbon::parse($item->created_at)->setTimezone('Asia/Kolkata');
            }

            // Ensure ROOM ADVANCE taken at check-in time has action_time slightly after CHECK_IN_CREATED
            $pType = strtoupper($item->payment_type ?? '');
            $aType = strtoupper($item->adv_type ?? '');
            if (in_array($pType, ['ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE']) || in_array($aType, ['ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE'])) {
                if (!empty($item->reservation_id)) {
                    $ciTime = \App\Models\CheckIn::where('reservation_id', $item->reservation_id)->value('created_at');
                    if ($ciTime) {
                        $ciCarbon = \Carbon\Carbon::parse($ciTime)->setTimezone('Asia/Kolkata');
                        // Only an advance saved together with the check-in (within a minute) is aligned to it;
                        // a Room Advance taken minutes later keeps its own time.
                        if ($item->action_time->isSameDay($ciCarbon) && abs($item->action_time->diffInSeconds($ciCarbon)) <= 60) {
                            $item->action_time = (clone $ciCarbon)->addSeconds(2);
                            $item->setAttribute('created_at', $item->action_time->toDateTimeString());
                        }
                    }
                }
            }

            $item->unique_key = 'DAY_TX_' . $item->id;

            $pType = strtoupper($item->payment_type ?? '');
            $aType = strtoupper($item->adv_type ?? '');

            if ($pType === 'REFUND' || $aType === 'REFUND') {
                $refundAmt = (float) ($item->refund > 0 ? $item->refund : ($item->old_amount ?? 0));
                $formattedRefund = number_format($refundAmt, 2, '.', '');
                $payModeVal = strtoupper($item->bank ?? $item->pay_mode ?? $item->old_pay_mode ?? 'CASH');

                $item->setAttribute('status', 'REFUND');
                $item->setAttribute('old_amount', $formattedRefund);
                $item->setAttribute('payment', $formattedRefund);
                $item->setAttribute('old_pay_mode', $payModeVal);
                $item->setAttribute('pay_mode', $payModeVal);
                $item->setAttribute('total_gross', '0.00');
                $item->setAttribute('gross_amount', '0.00');
                $item->setAttribute('balance', '0.00');
                $item->setAttribute('balance_amt', '0.00');
                $item->setAttribute('credit', '0.00');
                $item->setAttribute('refund', $formattedRefund);
            } else {
                // Determine full gross & no_of_nights from linked CheckIn or Reservation if available
                $fullGross = null;
                $noOfNights = null;
                $isExtraService = ($aType === 'EXTRA') || (str_starts_with((string)($item->id ?? ''), 'SRV-'))
                    // beverages keep their own sale amount as gross, not the room's check-in total
                    || str_starts_with((string)($item->id ?? ''), 'STK-');
                $isAdvType = in_array($pType, ['RESERVATION', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE'])
                    || in_array($aType, ['RESERVATION', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE'])
                    || str_contains($pType, 'RESERVATION') || str_contains($aType, 'RESERVATION')
                    || str_contains($pType, 'ROOM ADVANCE') || str_contains($aType, 'ROOM ADVANCE')
                    || str_contains($pType, 'ADVANCE') || str_contains($aType, 'ADVANCE');

                if (!$isExtraService) {
                    if ($item->reservation_id) {
                        $ciObj = \App\Models\CheckIn::where('reservation_id', $item->reservation_id)
                            ->when($item->room_number, function($q, $rn) { $q->where('room_number', $rn); })
                            ->first();
                        if ($ciObj) {
                            $fullGross = $ciObj->total_gross;
                            $noOfNights = $ciObj->no_of_nights;
                        }
                        if (!$fullGross || (float)$fullGross <= 0) {
                            $resObj = \App\Models\Reservation::where('id', $item->reservation_id)->first();
                            if ($resObj) {
                                $fullGross = $resObj->total_gross_amt;
                                if (is_null($noOfNights)) $noOfNights = $resObj->no_of_nights;
                            }
                        }
                    }
                    if ((!$fullGross || (float)$fullGross <= 0) && $item->booking_id) {
                        $ciObj = \App\Models\CheckIn::where('booking_id', $item->booking_id)
                            ->when($item->room_number, function($q, $rn) { $q->where('room_number', $rn); })
                            ->first();
                        if ($ciObj) {
                            $fullGross = $ciObj->total_gross;
                            $noOfNights = $ciObj->no_of_nights;
                        }
                        if (!$fullGross || (float)$fullGross <= 0) {
                            $resObj = \App\Models\Reservation::where('booking_id', $item->booking_id)->first();
                            if ($resObj) {
                                $fullGross = $resObj->total_gross_amt;
                                if (is_null($noOfNights)) $noOfNights = $resObj->no_of_nights;
                            }
                        }
                    }
                    if ((!$fullGross || (float)$fullGross <= 0) && $item->room_number) {
                        $ciObj = \App\Models\CheckIn::where('room_number', $item->room_number)
                            ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'checked-out', 'CHECKED-OUT'])
                            ->latest('id')
                            ->first();
                        if ($ciObj) {
                            $fullGross = $ciObj->total_gross;
                            $noOfNights = $ciObj->no_of_nights;
                        }
                    }
                }

                $item->setAttribute('no_of_nights', $noOfNights ?? 1);

                if ($fullGross && (float)$fullGross > 0) {
                    $formattedGross = number_format((float)$fullGross, 2, '.', '');
                    $item->setAttribute('total_gross', $formattedGross);
                    $item->setAttribute('gross_amount', $formattedGross);
                } else {
                    $totalGross = $item->getAttribute('total_gross');
                    if (is_null($totalGross) || (string) $totalGross === '' || (float) $totalGross == 0) {
                        $item->setAttribute('total_gross', $item->old_amount);
                        $item->setAttribute('gross_amount', $item->old_amount);
                    }
                }

                $payAmt = (float) ($item->old_amount ?? $item->payment ?? 0);
                $payModeVal = strtoupper(trim((string) ($item->old_pay_mode ?: $item->pay_mode ?: $item->payment_mode ?: $item->adv_type ?: $item->payment_type ?: '')));

                $hasExplicit = ((float) ($item->cash ?? 0) > 0) || ((float) ($item->upi ?? 0) > 0)
                    || ((float) ($item->card ?? 0) > 0) || ((float) ($item->credit ?? 0) > 0)
                    || ((float) ($item->cheque ?? 0) > 0);

                $isAuditType = in_array($pType, ['GUEST (COMPANY NAME)', 'GUEST (GST NO)', 'GUEST (GST NO & COMPANY NAME)', 'BREAKFAST (TODAY)', 'BREAKFAST(TODAY)', 'CHECKOUT (TIME UPDATE)', 'CHECKOUT (TTIME UPDATE)', 'CHECKOUTTIME(UPDATE)', 'CH-OUT (TIME UPDATE)', 'CH-OUT(TIME UPDATE)', 'CHECK IN (EDIT)', 'CHECKIN (EDIT)', 'CHECK-IN (EDIT)', 'CHECK IN EDIT', 'CHECK IN (NAME EDIT)', 'CHECK IN (PHONE EDIT)', 'CHECK IN UPDATE', 'CHECKIN UPDATE', 'CHECK-IN UPDATE', 'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)', 'CHECK IN (COMPANY CREDIT)', 'CHECKIN (COMPANY CREDIT)', 'CHECK-IN (COMPANY CREDIT)', 'CONTINUE', 'STAY EXTENSION', 'PRINT BILL YES', 'PRINT BILL NO'])
                    || in_array($aType, ['GUEST (COMPANY NAME)', 'GUEST (GST NO)', 'GUEST (GST NO & COMPANY NAME)', 'BREAKFAST (TODAY)', 'BREAKFAST(TODAY)', 'CHECKOUT (TIME UPDATE)', 'CHECKOUT (TTIME UPDATE)', 'CHECKOUTTIME(UPDATE)', 'CH-OUT (TIME UPDATE)', 'CH-OUT(TIME UPDATE)', 'CHECK IN (EDIT)', 'CHECKIN (EDIT)', 'CHECK-IN (EDIT)', 'CHECK IN EDIT', 'CHECK IN (NAME EDIT)', 'CHECK IN (PHONE EDIT)', 'CHECK IN UPDATE', 'CHECKIN UPDATE', 'CHECK-IN UPDATE', 'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)', 'CHECK IN (COMPANY CREDIT)', 'CHECKIN (COMPANY CREDIT)', 'CHECK-IN (COMPANY CREDIT)', 'CONTINUE', 'STAY EXTENSION', 'PRINT BILL YES', 'PRINT BILL NO'])
                    // whole word: "CREDIT" (e.g. CREDIT CLEARANCE) contains "EDIT" but is not an edit
                    || preg_match('/\bEDIT\b/', $pType) || preg_match('/\bEDIT\b/', $aType)
                    || str_contains($pType, 'GUEST') || str_contains($aType, 'GUEST')
                    || str_contains($pType, 'TIME UPDATE') || str_contains($aType, 'TIME UPDATE')
                    || str_contains($pType, 'CHECKOUTTIME') || str_contains($aType, 'CHECKOUTTIME');

                if (in_array($pType, ['CHECK IN (EDIT)', 'CHECKIN (EDIT)', 'CHECK-IN (EDIT)', 'CHECK IN EDIT']) || in_array($aType, ['CHECK IN (EDIT)', 'CHECKIN (EDIT)', 'CHECK-IN (EDIT)', 'CHECK IN EDIT'])) {
                    $item->setAttribute('status', 'CHECK IN (EDIT)');
                    $item->setAttribute('payment_type', 'CHECK IN (EDIT)');
                    $item->setAttribute('credit', '0.00');
                    $paidSum = (float)($item->cash ?? 0) + (float)($item->upi ?? 0) + (float)($item->card ?? 0) + (float)($item->bank ?? 0) + (float)($item->cheque ?? 0) + (float)($item->advance_amt ?? 0);
                    $totGrossVal = (float) ($item->total_gross ?? $item->gross_amount ?? 0);
                    $calcBal = ($totGrossVal > $paidSum) ? number_format($totGrossVal - $paidSum, 2, '.', '') : '0.00';
                    $item->setAttribute('balance_amt', $calcBal);
                    $item->setAttribute('balance', $calcBal);
                } elseif (in_array($pType, ['CHECK IN UPDATE', 'CHECKIN UPDATE', 'CHECK-IN UPDATE', 'CHECK IN CONTINUE'])) {
                    // Stay extension keeps its own label "Check In Continue"; otherwise handled as an update
                    $updLabel = $pType === 'CHECK IN CONTINUE' ? 'Check In Continue' : 'CHECK IN UPDATE';
                    $item->setAttribute('status', $updLabel);
                    $item->setAttribute('payment_type', $updLabel);
                    $item->setAttribute('credit', '0.00');
                    $isCheckInCredit = false;
                    if (!empty($item->reservation_id)) {
                        $ciObj = \App\Models\CheckIn::where('reservation_id', $item->reservation_id)->first();
                        if ($ciObj) {
                            $isCheckInCredit = (bool)($ciObj->is_credit) || strtoupper($ciObj->pay_mode ?? '') === 'CREDIT' || ((float)($ciObj->credit ?? 0)) > 0;
                        }
                    } elseif (!empty($item->room_number)) {
                        $ciObj = \App\Models\CheckIn::where('room_number', $item->room_number)->latest('id')->first();
                        if ($ciObj) {
                            $isCheckInCredit = (bool)($ciObj->is_credit) || strtoupper($ciObj->pay_mode ?? '') === 'CREDIT' || ((float)($ciObj->credit ?? 0)) > 0;
                        }
                    }
                    if ($isCheckInCredit) {
                        $calcBal = '0.00';
                    } else {
                        $paidSum = (float)($item->cash ?? 0) + (float)($item->upi ?? 0) + (float)($item->card ?? 0) + (float)($item->bank ?? 0) + (float)($item->cheque ?? 0) + (float)($item->advance_amt ?? 0);
                        $totGrossVal = (float) ($item->total_gross ?? $item->gross_amount ?? 0);
                        $calcBal = ($totGrossVal > $paidSum) ? number_format($totGrossVal - $paidSum, 2, '.', '') : '0.00';
                    }
                    $item->setAttribute('balance_amt', $calcBal);
                    $item->setAttribute('balance', $calcBal);
                } elseif (in_array($pType, ['CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)'])
                    || in_array($aType, ['CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)'])) {
                    $item->setAttribute('status', 'CHECK IN (TARIFF)');
                    $item->setAttribute('payment_type', 'CHECK IN (TARIFF)');
                    $item->setAttribute('credit', '0.00');
                    $paidSum = (float)($item->cash ?? 0) + (float)($item->upi ?? 0) + (float)($item->card ?? 0) + (float)($item->bank ?? 0) + (float)($item->cheque ?? 0) + (float)($item->advance_amt ?? 0);
                    $totGrossVal = (float) ($item->total_gross ?? $item->gross_amount ?? 0);
                    $calcBal = ($totGrossVal > $paidSum) ? number_format($totGrossVal - $paidSum, 2, '.', '') : '0.00';
                    $item->setAttribute('balance_amt', $calcBal);
                    $item->setAttribute('balance', $calcBal);
                } elseif (in_array($pType, ['RESERVATION SWITCH', 'RESERVATION_SWITCH', 'RESERVATIONSWITCH', 'SWITCH RESERVATION', 'CHECKIN(MISTAKE BOOKING)', 'CHECK IN (MISTAKE BOOKING)', 'MISTAKE BOOKING', 'CHECKIN (MISTAKE BOOKING)']) || in_array($aType, ['RESERVATION SWITCH', 'RESERVATION_SWITCH', 'RESERVATIONSWITCH', 'SWITCH RESERVATION', 'CHECKIN(MISTAKE BOOKING)', 'CHECK IN (MISTAKE BOOKING)', 'MISTAKE BOOKING', 'CHECKIN (MISTAKE BOOKING)']) || str_contains($pType, 'RESERVATION SWITCH') || str_contains($aType, 'RESERVATION SWITCH') || str_contains($pType, 'MISTAKE BOOKING') || str_contains($aType, 'MISTAKE BOOKING')) {
                    $mbGuest = $this->formatMistakeBookingGuestName($item->guest_name ?: $item->check_in_guest_name, $item->room_number, $item->created_at, $item->reservation_id);
                    $item->setAttribute('guest_name', $mbGuest);
                    $item->setAttribute('check_in_guest_name', $mbGuest);
                    $item->setAttribute('status', 'Checkin(Mistake Booking)');
                    $item->setAttribute('payment_type', 'Checkin(Mistake Booking)');
                    $item->setAttribute('total_gross', '0.00');
                    $item->setAttribute('gross_amount', '0.00');
                    $item->setAttribute('old_amount', '0.00');
                    $item->setAttribute('cash', '0.00');
                    $item->setAttribute('upi', '0.00');
                    $item->setAttribute('card', '0.00');
                    $item->setAttribute('bank', '0.00');
                    $item->setAttribute('cheque', '0.00');
                    $item->setAttribute('credit', '0.00');
                    $item->setAttribute('payment', '0.00');
                    $item->setAttribute('payment_amt', '0.00');
                    $item->setAttribute('advance_amt', '0.00');
                    $item->setAttribute('advance', '0.00');
                    $item->setAttribute('balance_amt', '0.00');
                    $item->setAttribute('balance', '0.00');
                    $item->setAttribute('pay_mode', '');
                    $item->setAttribute('old_pay_mode', '');
                } elseif (!empty($item->credit_company) || in_array($pType, ['CHECK IN (COMPANY CREDIT)', 'CHECKIN (COMPANY CREDIT)', 'CHECK-IN (COMPANY CREDIT)']) || in_array($aType, ['CHECK IN (COMPANY CREDIT)', 'CHECKIN (COMPANY CREDIT)', 'CHECK-IN (COMPANY CREDIT)'])) {
                    $item->setAttribute('status', 'CHECK IN (COMPANY CREDIT)');
                    $item->setAttribute('payment_type', 'CHECK IN (COMPANY CREDIT)');
                    $item->setAttribute('cash', '0.00');
                    $item->setAttribute('upi', '0.00');
                    $item->setAttribute('card', '0.00');
                    $item->setAttribute('bank', '0.00');
                    $item->setAttribute('cheque', '0.00');
                    $item->setAttribute('credit', '0.00');
                    $item->setAttribute('payment', '0.00');
                    $item->setAttribute('advance_amt', '0.00');
                    $item->setAttribute('balance_amt', '0.00');
                    $item->setAttribute('balance', '0.00');
                    $item->setAttribute('pay_mode', '');
                    $item->setAttribute('old_pay_mode', '');
                } elseif ((bool)($item->is_credit ?? false) || strtoupper($item->pay_mode ?? '') === 'CREDIT' || in_array($pType, ['CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)']) || in_array($aType, ['CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)'])) {
                    $targetStatus = !empty($item->credit_company) ? 'CHECK IN (COMPANY CREDIT)' : 'CHECK IN (CREDIT)';
                    $item->setAttribute('status', $targetStatus);
                    $item->setAttribute('payment_type', $targetStatus);
                    $item->setAttribute('cash', '0.00');
                    $item->setAttribute('upi', '0.00');
                    $item->setAttribute('card', '0.00');
                    $item->setAttribute('bank', '0.00');
                    $item->setAttribute('cheque', '0.00');
                    $item->setAttribute('credit', '0.00');
                    $item->setAttribute('payment', '0.00');
                    $item->setAttribute('advance_amt', '0.00');
                    $item->setAttribute('balance_amt', '0.00');
                    $item->setAttribute('balance', '0.00');
                    $item->setAttribute('pay_mode', '');
                    $item->setAttribute('old_pay_mode', '');
                } elseif (in_array($pType, ['CHECK OUT', 'CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT (EARLY)', 'CHECKOUT (EARLY)', 'CHECK OUT(EARLY)'])
                    || in_array($aType, ['CHECK OUT', 'CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT (EARLY)', 'CHECKOUT (EARLY)', 'CHECK OUT(EARLY)'])) {
                    
                    $isEarlyCko = false;
                    $ciObj = null;
                    if (!empty($item->reservation_id)) {
                        $ciObj = \App\Models\CheckIn::where('reservation_id', $item->reservation_id)
                            ->when(!empty($item->room_number), fn ($q) => $q->where('room_number', (string) $item->room_number))
                            ->first() ?: \App\Models\CheckIn::where('reservation_id', $item->reservation_id)->first();
                    } elseif (!empty($item->booking_id)) {
                        $ciObj = \App\Models\CheckIn::where('booking_id', $item->booking_id)->first();
                    } elseif (!empty($item->room_number)) {
                        $ciObj = \App\Models\CheckIn::where('room_number', (string)$item->room_number)->latest('id')->first();
                    }
                    // Check-out time was updated (guest agreed a new time): a normal Check Out, never Early
                    $ckoTimeUpdated = $ciObj && $ciObj->hasCheckoutTimeUpdate();
                    if ($ckoTimeUpdated) {
                        $isEarlyCko = false;
                    } elseif (str_contains($pType, 'EARLY') || str_contains($aType, 'EARLY')) {
                        $isEarlyCko = true;
                    } else {
                        if ($ciObj) {
                            $actualCkoDate = \Carbon\Carbon::parse($item->created_at)->setTimezone('Asia/Kolkata')->format('Y-m-d');
                            $schedCkoDate = null;
                            if (!empty($ciObj->original_check_out_date)) {
                                $schedCkoDate = \Carbon\Carbon::parse($ciObj->original_check_out_date)->format('Y-m-d');
                            } elseif (!empty($ciObj->check_out_date)) {
                                $schedCkoDate = \Carbon\Carbon::parse($ciObj->check_out_date)->format('Y-m-d');
                            } elseif (!empty($ciObj->check_in_date) && !empty($ciObj->no_of_nights)) {
                                $schedCkoDate = \Carbon\Carbon::parse($ciObj->stayStartDate())->addDays((int)$ciObj->no_of_nights)->format('Y-m-d');
                            }
                            if ($schedCkoDate && $actualCkoDate < $schedCkoDate) {
                                $isEarlyCko = true;
                            }
                        }
                    }

                    // Check-out time was updated: shown as a late checkout
                    $statusText = $isEarlyCko ? 'Check Out (Early)' : ($ckoTimeUpdated ? 'Check Out (Late Time)' : 'Check Out');
                    $item->setAttribute('status', $statusText);
                    $item->setAttribute('payment_type', $statusText);
                    if (str_contains($payModeVal, 'CREDIT')) {
                        $creditVal = (float) ($item->credit > 0 ? $item->credit : ($item->old_amount > 0 ? $item->old_amount : ($item->total_gross > 0 ? $item->total_gross : 0)));
                        $item->setAttribute('credit', number_format($creditVal, 2, '.', ''));
                        $item->setAttribute('pay_mode', 'CREDIT');
                        $item->setAttribute('old_pay_mode', 'CREDIT');
                    }
                    $item->setAttribute('balance_amt', '0.00');
                    $item->setAttribute('balance', '0.00');
                }

                if ($isAuditType) {
                    $item->setAttribute('cash', '0.00');
                    $item->setAttribute('upi', '0.00');
                    $item->setAttribute('card', '0.00');
                    $item->setAttribute('credit', '0.00');
                    $item->setAttribute('cheque', '0.00');
                    $item->setAttribute('bank', '0.00');
                    $item->setAttribute('payment', '0.00');
                    $item->setAttribute('balance_amt', '0.00');
                    $item->setAttribute('balance', '0.00');
                    $item->setAttribute('pay_mode', '');
                    $item->setAttribute('old_pay_mode', '');
                } elseif (!$hasExplicit && $payAmt > 0) {
                    $formattedAmt = number_format($payAmt, 2, '.', '');
                    if (str_contains($payModeVal, 'UPI')) {
                        $item->setAttribute('upi', $formattedAmt);
                    } elseif (str_contains($payModeVal, 'CARD')) {
                        $item->setAttribute('card', $formattedAmt);
                    } elseif (str_contains($payModeVal, 'CREDIT')) {
                        $item->setAttribute('credit', $formattedAmt);
                    } elseif (str_contains($payModeVal, 'CHEQUE')) {
                        $item->setAttribute('cheque', $formattedAmt);
                    } elseif (in_array($payModeVal, ['BANK', 'ONLINE']) || str_contains($payModeVal, 'BANK') || str_contains(strtoupper((string) ($item->receipt_no ?? '')), 'BANK')) {
                        $item->setAttribute('bank', $formattedAmt);
                    } elseif (str_contains($payModeVal, 'CASH') || in_array($payModeVal, ['CLEAR', 'ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE', 'CHECKOUT PAY', 'CHECKOUT'])) {
                        $item->setAttribute('cash', $formattedAmt);
                    }
                }

                $isBankMode = in_array($payModeVal, ['BANK', 'ONLINE']) || str_contains($payModeVal, 'BANK') || str_contains(strtoupper((string) ($item->receipt_no ?? '')), 'BANK');
                if (!$isBankMode) {
                    $item->setAttribute('bank', '0.00');
                }

                $isEarlyCheckin = str_contains($pType, 'EARLY CHECK') || str_contains($aType, 'EARLY CHECK');

                $isAdvanceType = !$isEarlyCheckin && (
                    in_array($pType, ['RESERVATION', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE'])
                    || in_array($aType, ['RESERVATION', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'ROOM ADVANCE', 'ADVANCE', 'CHECKIN ADVANCE'])
                    || str_contains($pType, 'RESERVATION') || str_contains($aType, 'RESERVATION')
                    || str_contains($pType, 'ROOM ADVANCE') || str_contains($aType, 'ROOM ADVANCE')
                    || str_contains($pType, 'ADVANCE') || str_contains($aType, 'ADVANCE')
                );

                $isSwitchType = in_array($pType, ['RESERVATION SWITCH', 'RESERVATION_SWITCH', 'RESERVATIONSWITCH', 'SWITCH RESERVATION', 'CHECKIN(MISTAKE BOOKING)', 'CHECK IN (MISTAKE BOOKING)', 'MISTAKE BOOKING', 'CHECKIN (MISTAKE BOOKING)'])
                    || in_array($aType, ['RESERVATION SWITCH', 'RESERVATION_SWITCH', 'RESERVATIONSWITCH', 'SWITCH RESERVATION', 'CHECKIN(MISTAKE BOOKING)', 'CHECK IN (MISTAKE BOOKING)', 'MISTAKE BOOKING', 'CHECKIN (MISTAKE BOOKING)'])
                    || str_contains($pType, 'RESERVATION SWITCH') || str_contains($aType, 'RESERVATION SWITCH')
                    || str_contains($pType, 'MISTAKE') || str_contains($aType, 'MISTAKE');

                if ($isEarlyCheckin) {
                    $isEarlySettlement = str_contains($pType, 'SETTLEMENT') || str_contains($aType, 'SETTLEMENT');
                    if ($isEarlySettlement) {
                        // Settled Early Checkin: use the real paid amount (no 400 default) and clear the balance
                        $advVal = (float) ($item->old_amount > 0 ? $item->old_amount : ($item->advance_amt > 0 ? $item->advance_amt : 0));
                        $grossVal = (float) ($item->total_gross > 0 ? $item->total_gross : $advVal);
                        $balVal = 0;
                    } else {
                        // Actual paid amount; 0 when the early check-in payment is pending
                        $advVal = (float) ($item->old_amount > 0 ? $item->old_amount : ($item->advance_amt > 0 ? $item->advance_amt : 0));
                        $grossVal = (float) ($item->total_gross > 0 ? $item->total_gross : $advVal);
                        $balVal = max(0, $grossVal - $advVal);
                    }

                    $fmtAdv = number_format($advVal, 2, '.', '');
                    $fmtGross = number_format($grossVal, 2, '.', '');
                    $fmtBal = number_format($balVal, 2, '.', '');

                    $item->setAttribute('total_gross', $fmtGross);
                    $item->setAttribute('gross_amount', $fmtGross);
                    $item->setAttribute('payment', '0.00');
                    $item->setAttribute('payment_amt', '0.00');
                    $item->setAttribute('advance_amt', $fmtAdv);
                    $item->setAttribute('advance', $fmtAdv);
                    $item->setAttribute('balance_amt', $fmtBal);
                    $item->setAttribute('balance', $fmtBal);

                    $pm = strtoupper(trim((string) ($item->old_pay_mode ?: $item->pay_mode ?: $item->adv_type ?: 'UPI')));
                    if (str_contains($pm, 'UPI')) {
                        $item->setAttribute('upi', $fmtAdv);
                        $item->setAttribute('cash', '0.00');
                    } elseif (str_contains($pm, 'CARD')) {
                        $item->setAttribute('card', $fmtAdv);
                        $item->setAttribute('cash', '0.00');
                    } else {
                        $item->setAttribute('cash', $fmtAdv);
                    }
                    $item->setAttribute('pay_mode', $pm);
                    $item->setAttribute('old_pay_mode', $pm);
                } elseif ($isAdvanceType || $isSwitchType) {
                    $item->setAttribute('balance_amt', '0.00');
                    $item->setAttribute('balance', '0.00');
                } else {
                    $totGrossVal = (float) ($item->total_gross ?? $item->gross_amount ?? 0);
                    if ($totGrossVal > 0 && !$isAuditType && !in_array($pType, ['REFUND', 'CHECK OUT', 'CHECKOUT', 'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK IN UPDATE', 'CHECKIN UPDATE', 'CHECK IN CONTINUE'])) {
                        $paidSum = (float)($item->cash ?? 0) + (float)($item->upi ?? 0) + (float)($item->card ?? 0) + (float)($item->bank ?? 0) + (float)($item->cheque ?? 0);
                        $resAdvSum = (float)\App\Models\DayAmountTransaction::where(function($query) use ($item) {
                            $hasRef = false;
                            if (!empty($item->reservation_id)) { $query->orWhere('reservation_id', $item->reservation_id); $hasRef = true; }
                            if (!empty($item->booking_id)) { $query->orWhere('booking_id', $item->booking_id); $hasRef = true; }
                            if (!$hasRef) { $query->whereRaw('1 = 0'); }
                        })->where(function($q) {
                            $q->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), ['CHECKIN ADVANCE', 'ADVANCE', 'ROOM ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'RESERVATION', 'ADV'])
                              ->orWhereIn(\Illuminate\Support\Facades\DB::raw('UPPER(adv_type)'), ['CHECKIN ADVANCE', 'ADVANCE', 'ROOM ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'RESERVATION', 'ADV']);
                        })->sum('old_amount');

                        if ($resAdvSum <= 0 && !empty($item->reservation_id)) {
                            $resObj = \App\Models\Reservation::find($item->reservation_id);
                            if ($resObj && (float)($resObj->advance_amt ?? 0) > 0) {
                                $resAdvSum = (float)$resObj->advance_amt;
                            }
                        }
                        $totDeduction = $paidSum + $resAdvSum;
                        $calcBal = number_format(max(0, $totGrossVal - $totDeduction), 2, '.', '');
                        $item->setAttribute('balance_amt', $calcBal);
                        $item->setAttribute('balance', $calcBal);
                    }
                }
                // ── Final safety override: any DAT with ADVANCE in type must never show a balance ──
                if (!$isEarlyCheckin && (str_contains($pType, 'ADVANCE') || str_contains($aType, 'ADVANCE'))) {
                    $item->setAttribute('balance_amt', '0.00');
                    $item->setAttribute('balance', '0.00');
                }
            }

            return $item;
        })->reject(function ($item) {
            $pType = strtoupper(trim((string) ($item->payment_type ?? '')));
            $aType = strtoupper(trim((string) ($item->adv_type ?? '')));
            $status = strtoupper(trim((string) ($item->status ?? '')));
            
            if (in_array($pType, ['ROLLBACK CHECKOUT', 'ROLLBACK EXTEND', 'ROLLBACK-EXTEND', 'ROLLBACK', 'CHECK OUT (ROLL BACK)', 'CHECK IN REMOVE', 'CHECKIN REMOVE', 'CH-IN (REMOVE)'])
                || in_array($aType, ['ROLLBACK CHECKOUT', 'ROLLBACK EXTEND', 'ROLLBACK-EXTEND', 'ROLLBACK', 'CHECK OUT (ROLL BACK)', 'CHECK IN REMOVE', 'CHECKIN REMOVE', 'CH-IN (REMOVE)'])
                || str_contains($pType, 'ROLLBACK') || str_contains($aType, 'ROLLBACK') || str_contains($status, 'ROLLBACK')
                || str_contains($pType, 'REMOVE') || str_contains($aType, 'REMOVE') || str_contains($status, 'REMOVE')) {
                return true;
            }

            if (str_contains($pType, 'RESERVATION (EDIT)') || str_contains($pType, 'RESERVATION EDIT')
                || str_contains($aType, 'RESERVATION (EDIT)') || str_contains($aType, 'RESERVATION EDIT')
                || str_contains($status, 'RESERVATION (EDIT)') || str_contains($status, 'RESERVATION EDIT')) {
                return true;
            }

            if (in_array($pType, ['CONTINUE', 'CONTINUE CHECK IN', 'STAY EXTENSION'])
                || in_array($aType, ['CONTINUE', 'CONTINUE CHECK IN', 'STAY EXTENSION'])) {
                return true;
            }
            // Checkout payment rows are shown by the checkout record itself. An additional service named
            // "Late Check Out" is a charge paid while the guest is still in: keep it, or its payment drops out
            $isServiceRow = str_starts_with((string) ($item->id ?? ''), 'SRV-') || !empty($item->guest_additional_service_id) || $aType === 'EXTRA';
            if (!$isServiceRow && (in_array($pType, ['CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT', 'CHECK OUT (EARLY)', 'CHECKOUT (EARLY)'])
                || in_array($aType, ['CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT', 'CHECK OUT (EARLY)', 'CHECKOUT (EARLY)'])
                || str_contains($pType, 'CHECKOUT') || str_contains($aType, 'CHECKOUT')
                || str_contains($pType, 'CHECK OUT') || str_contains($aType, 'CHECK OUT'))) {
                return true;
            }

            if (in_array($pType, ['CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)', 'CHECK IN', 'CHECKIN', 'CHECK-IN', 'CHECK IN UPDATE', 'CHECKIN UPDATE'])
                || in_array($aType, ['CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)', 'CHECK IN', 'CHECKIN', 'CHECK-IN', 'CHECK IN UPDATE', 'CHECKIN UPDATE'])) {
                $ciObj = null;
                if (!empty($item->reservation_id)) {
                    $ciObj = \App\Models\CheckIn::where('reservation_id', $item->reservation_id)->first();
                } elseif (!empty($item->booking_id)) {
                    $ciObj = \App\Models\CheckIn::where('booking_id', $item->booking_id)->first();
                } elseif (!empty($item->room_number)) {
                    $ciObj = \App\Models\CheckIn::where('room_number', (string)$item->room_number)
                        ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'checked-out', 'CHECKED-OUT'])
                        ->latest('id')
                        ->first();
                }
                if ($ciObj) {
                    // The CHECK_IN_UPDATED row stands in for the credit entry only while the guest is checked in
                    // (that query skips checked-out check-ins), so keep the credit transaction after checkout.
                    // A real "Check In (Credit)" transaction is always kept; the synthetic updated-check-in
                    // credit row skips itself when this transaction exists (see $hasCreditTx below)
                    $isCreditTx = str_contains($pType, 'CREDIT') || str_contains($aType, 'CREDIT');
                    if ($isCreditTx) {
                        return false;
                    }
                    return true;
                }
            }
            return false;
        });

        $updatedCheckInIdsQuery = \App\Models\CheckIn::whereRaw('TIMESTAMPDIFF(SECOND, created_at, updated_at) >= 2')
            ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'checked-out', 'CHECKED-OUT']);
        if ($shiftWindowStart) {
            $updatedCheckInIdsQuery->where('updated_at', '>=', $shiftWindowStart);
        }
        $updatedCheckInIds = $updatedCheckInIdsQuery->pluck('id')->map(function ($id) { return (string) $id; })->toArray();

        $txUpdatedResIdsQuery = \App\Models\DayAmountTransaction::whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), [
                'CONTINUE',
                'CHECK IN UPDATE',
                'CHECK IN CONTINUE',
                'CHECKIN UPDATE',
                'CHECK-IN UPDATE',
                'CHECK IN (CREDIT)',
                'CHECKIN (CREDIT)',
                'CHECK IN (TARIFF)',
                'CHECKIN (TARIFF)',
                'CHECKOUT (TIME UPDATE)',
                'CHECKOUT (TTIME UPDATE)',
                'CHECKOUTTIME(UPDATE)',
                'CH-OUT (TIME UPDATE)',
                'CH-OUT(TIME UPDATE)',
                'CH OUT (TIME UPDATE)',
                'CHECKOUT TIME UPDATE',
                'CHECK OUT TIME UPDATE',
                'PRINT BILL YES',
                'PRINT BILL NO',
                'STAY EXTENSION',
                'CONTINUE CHECK IN',
                'ROOM ADVANCE',
                'ADVANCE',
                'CHECKIN ADVANCE',
                'CHECK IN ADVANCE'
            ]);
        if ($shiftWindowStart) {
            $txUpdatedResIdsQuery->where('created_at', '>=', $shiftWindowStart);
        }
        $txUpdatedResIds = $txUpdatedResIdsQuery->pluck('reservation_id')->filter()->toArray();

        if (!empty($txUpdatedResIds)) {
            $extraCiIds = \App\Models\CheckIn::whereIn('reservation_id', $txUpdatedResIds)
                ->pluck('id')
                ->map(function ($id) {
                    return (string) $id; })
                ->toArray();
            $updatedCheckInIds = array_values(array_unique(array_merge($updatedCheckInIds, $extraCiIds)));
        }

        $createdCheckIns = $createdCheckInsQuery->get()->map(function ($item) use ($shift, $isClosedShift, $updatedCheckInIds) {
            $item->record_type = 'CHECK_IN_CREATED';
            $item->action_time = \Carbon\Carbon::parse($item->created_at)->setTimezone('Asia/Kolkata');
            
            $isDayBefore = false;
            $createdDateStr = \Carbon\Carbon::parse($item->created_at)->setTimezone('Asia/Kolkata')->format('Y-m-d');
            $scheduledCheckInDate = null;
            if (!empty($item->reservation_id)) {
                $res = \App\Models\Reservation::find($item->reservation_id);
                if ($res && !empty($res->check_in_date)) {
                    $scheduledCheckInDate = \Carbon\Carbon::parse($res->check_in_date)->format('Y-m-d');
                }
            }
            if (!$scheduledCheckInDate && !empty($item->check_in_date)) {
                $scheduledCheckInDate = \Carbon\Carbon::parse($item->check_in_date)->format('Y-m-d');
            }
            $ciGuestUpper = strtoupper(($item->check_in_guest_name ?? '') . ' ' . ($item->remarks ?? ''));

            if (($scheduledCheckInDate && $scheduledCheckInDate < $createdDateStr) || str_contains($ciGuestUpper, 'DAY BEFORE') || str_contains($ciGuestUpper, 'DAYBEFORE')) {
                $isDayBefore = true;
            }

            $isCredit = (bool)($item->is_credit) || strtoupper($item->pay_mode ?? '') === 'CREDIT' || ((float)($item->credit ?? 0)) > 0;

            // ── Mistake Booking detection ──────────────────────────────────────────
            // If a related DAT has payment_type/adv_type containing 'MISTAKE',
            // AND that DAT was created BEFORE (or at the same time as) this check-in,
            // then this check-in is a mistake booking → zero out all financials.
            // NOTE: If the MISTAKE DAT was created AFTER the check-in, the check-in
            // was already completed legitimately and must NOT be re-labelled.
            $isMistakeBooking = \App\Models\DayAmountTransaction::where(function($q) use ($item) {
                if (!empty($item->reservation_id)) $q->orWhere('reservation_id', $item->reservation_id);
                if (!empty($item->booking_id))     $q->orWhere('booking_id', $item->booking_id);
            })->where(function($q) {
                $q->whereRaw("UPPER(payment_type) LIKE '%MISTAKE%'")
                  ->orWhereRaw("UPPER(adv_type) LIKE '%MISTAKE%'");
            })->where('created_at', '<=', $item->created_at)->exists();

            if ($isMistakeBooking) {
                $mbGuest = $this->formatMistakeBookingGuestName($item->check_in_guest_name ?: $item->guest_name, $item->room_number, $item->created_at, $item->reservation_id);
                $item->guest_name = $mbGuest;
                $item->check_in_guest_name = $mbGuest;
                $item->status = 'Checkin(Mistake Booking)';
                $item->setAttribute('payment_type', 'Checkin(Mistake Booking)');
                $item->setAttribute('total_gross', '0.00');
                $item->setAttribute('gross_amount', '0.00');
                $item->setAttribute('cash', '0.00');
                $item->setAttribute('upi', '0.00');
                $item->setAttribute('card', '0.00');
                $item->setAttribute('bank', '0.00');
                $item->setAttribute('cheque', '0.00');
                $item->setAttribute('credit', '0.00');
                $item->setAttribute('payment', '0.00');
                $item->setAttribute('old_amount', '0.00');
                $item->setAttribute('payment_amt', '0.00');
                $item->setAttribute('advance_amt', '0.00');
                $item->setAttribute('advance', '0.00');
                $item->setAttribute('balance_amt', '0.00');
                $item->setAttribute('balance', '0.00');
                $item->setAttribute('pay_mode', '');
                $item->setAttribute('old_pay_mode', '');
                $actualUser = $item->tariff_by ?: $shift->user_name;
                $item->user_name = $actualUser;
                $item->tariff_by = $actualUser;
                $item->unique_key = 'CHK_IN_' . $item->id;
                return $item;
            }
            // ──────────────────────────────────────────────────────────────────────

            $item->status = $isDayBefore ? 'CHECK IN (DAY BEFORE)' : 'CHECK IN';
            if ((bool)($item->low_price_approved ?? false)) {
                $item->status = 'CHECK IN (LOW PRICE)';
            }
            $actualUser = $item->tariff_by ?: $shift->user_name;
            $item->user_name = $actualUser;
            $item->tariff_by = $actualUser;
            $item->unique_key = 'CHK_IN_' . $item->id;
            
            if ($isCredit) {
                $item->setAttribute('credit', '0.00');
                $item->setAttribute('pay_mode', '');
            } else {
                $item->setAttribute('credit', '0.00');
            }

            $item->setAttribute('cash', '0.00');
            $item->setAttribute('upi', '0.00');
            $item->setAttribute('card', '0.00');
            $item->setAttribute('bank', '0.00');
            $item->setAttribute('cheque', '0.00');
            $item->setAttribute('payment', '0.00');
            $item->setAttribute('old_amount', '0.00');

            if (!$isCredit) {
                $advDats = \App\Models\DayAmountTransaction::where(function($q) use ($item) {
                    $hasRef = false;
                    if (!empty($item->reservation_id)) { $q->orWhere('reservation_id', $item->reservation_id); $hasRef = true; }
                    if (!empty($item->booking_id)) { $q->orWhere('booking_id', $item->booking_id); $hasRef = true; }
                    if (!$hasRef) { $q->whereRaw('1 = 0'); }
                })->where(function($q) {
                    $q->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), ['CHECKIN ADVANCE', 'ADVANCE', 'ROOM ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'RESERVATION', 'ADV'])
                      ->orWhereIn(\Illuminate\Support\Facades\DB::raw('UPPER(adv_type)'), ['CHECKIN ADVANCE', 'ADVANCE', 'ROOM ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'RESERVATION', 'ADV']);
                })->get();

                $resAdvSum = (float)$advDats->sum('old_amount');

                if ($resAdvSum <= 0 && !empty($item->reservation_id)) {
                    $resObj = \App\Models\Reservation::find($item->reservation_id);
                    if ($resObj && (float)($resObj->advance_amt ?? 0) > 0) {
                        $resAdvSum = (float)$resObj->advance_amt;
                    }
                }

                $cCash = (float)($item->cash ?? 0);
                $cUpi = (float)($item->upi ?? 0);
                $cCard = (float)($item->card ?? 0);
                $cBank = (float)($item->bank ?? 0);
                $cCheque = (float)($item->cheque ?? 0);
                $explicitSum = $cCash + $cUpi + $cCard + $cBank + $cCheque;

                $directPay = 0.0;
                $directPm = '';
                if ($explicitSum > 0) {
                    if ($resAdvSum > 0 && ($explicitSum <= $resAdvSum || abs($explicitSum - $resAdvSum) < 0.01)) {
                        $directPay = 0.0;
                        $directPm = '';
                    } else {
                        $directPay = ($resAdvSum > 0 && $explicitSum > $resAdvSum) ? ($explicitSum - $resAdvSum) : $explicitSum;
                        if ($cUpi > 0) $directPm = 'UPI';
                        elseif ($cCard > 0) $directPm = 'CARD';
                        elseif ($cBank > 0) $directPm = 'BANK';
                        elseif ($cCheque > 0) $directPm = 'CHEQUE';
                        else $directPm = 'CASH';
                    }
                }

                $totalCumulativePay = $resAdvSum + $directPay;
                if ($totalCumulativePay <= 0) {
                    $rawPay = (float)($item->advance_amt ?? $item->payment ?? $item->old_amount ?? 0);
                    if ($rawPay > 0) {
                        $totalCumulativePay = $rawPay;
                    }
                }

                $item->advance_amt = '0.00';
                $item->advance = '0.00';
                $item->single_advance = '0.00';
                $item->setAttribute('advance_amt', '0.00');
                $item->setAttribute('advance', '0.00');
                $item->setAttribute('single_advance', '0.00');

                if ($totalCumulativePay > 0) {
                    $fmtPayment = number_format($totalCumulativePay, 2, '.', '');
                    $item->payment = $fmtPayment;
                    $item->payment_amt = $fmtPayment;
                    $item->old_amount = $fmtPayment;
                    $item->setAttribute('payment', $fmtPayment);
                    $item->setAttribute('payment_amt', $fmtPayment);
                    $item->setAttribute('old_amount', $fmtPayment);

                    $payModeToSet = $directPm;

                    $item->pay_mode = $payModeToSet;
                    $item->old_pay_mode = $payModeToSet;
                    $item->setAttribute('pay_mode', $payModeToSet);
                    $item->setAttribute('old_pay_mode', $payModeToSet);
                } else {
                    $item->payment = '0.00';
                    $item->payment_amt = '0.00';
                    $item->old_amount = '0.00';
                    $item->pay_mode = '';
                    $item->old_pay_mode = '';
                    $item->setAttribute('payment', '0.00');
                    $item->setAttribute('payment_amt', '0.00');
                    $item->setAttribute('old_amount', '0.00');
                    $item->setAttribute('pay_mode', '');
                    $item->setAttribute('old_pay_mode', '');
                }

                $grossVal = (float)($item->total_gross > 0 ? $item->total_gross : ($item->total_charges > 0 ? $item->total_charges : ($item->room_charges > 0 ? $item->room_charges : ($item->gross_amount > 0 ? $item->gross_amount : 0))));
                if ($grossVal <= 0 && !empty($item->reservation_id)) {
                    $resObj = \App\Models\Reservation::find($item->reservation_id);
                    if ($resObj && (float)($resObj->total_gross_amt ?? 0) > 0) {
                        $grossVal = (float)$resObj->total_gross_amt;
                        $item->setAttribute('total_gross', number_format($grossVal, 2, '.', ''));
                    }
                }
                $calcBal = max(0, $grossVal - $totalCumulativePay);
                $item->balance = number_format($calcBal, 2, '.', '');
                $item->balance_amt = number_format($calcBal, 2, '.', '');
                $item->setAttribute('balance', number_format($calcBal, 2, '.', ''));
                $item->setAttribute('balance_amt', number_format($calcBal, 2, '.', ''));
            } else {
                $item->advance_amt = '0.00';
                $item->advance = '0.00';
                $item->single_advance = '0.00';
                $item->payment = '0.00';
                $item->payment_amt = '0.00';
                $item->setAttribute('advance_amt', '0.00');
                $item->setAttribute('advance', '0.00');
                $item->setAttribute('single_advance', '0.00');
                $item->setAttribute('payment', '0.00');
                $item->setAttribute('payment_amt', '0.00');
                $item->setAttribute('pay_mode', '');
                $item->setAttribute('old_pay_mode', '');
                $item->setAttribute('balance_amt', '0.00');
                $item->setAttribute('balance', '0.00');
            }
            return $item;
        });

        $checkedOutRecords = $checkedOutQuery->get()->map(function ($item) use ($shift) {
            $item->record_type = 'CHECKED_OUT';

            $isEarlyCko = false;
            $actualCkoDate = \Carbon\Carbon::parse($item->updated_at)->format('Y-m-d');
            $schedCkoDate = null;
            // Use check_in_date + no_of_nights as the primary indicator (never updated on checkout)
            if (!empty($item->check_in_date) && !empty($item->no_of_nights) && (int)$item->no_of_nights > 0) {
                $schedCkoDate = \Carbon\Carbon::parse($item->stayStartDate())->addDays((int)$item->no_of_nights)->format('Y-m-d');
            } elseif (!empty($item->original_check_out_date)) {
                $candDate = \Carbon\Carbon::parse($item->original_check_out_date)->format('Y-m-d');
                // only use if it differs from actual (if same, it was already updated during checkout)
                if ($candDate !== $actualCkoDate) {
                    $schedCkoDate = $candDate;
                }
            }

            // Check-out time was updated (guest agreed a new time): checking out by it is a normal Check Out
            if ($schedCkoDate && $actualCkoDate < $schedCkoDate && !$item->hasCheckoutTimeUpdate()) {
                $isEarlyCko = true;
            }

            // Late checkout: a "Late Checkout" transaction exists for this stay (same rule as User Date Wise)
            // or the check-out time was updated (guest agreed a later time)
            $isLateCko = !$isEarlyCko && ($item->hasCheckoutTimeUpdate() || (!empty($item->reservation_id)
                && \App\Models\DayAmountTransaction::where('reservation_id', $item->reservation_id)
                    ->where('room_number', (string) $item->room_number)
                    ->where(function ($q) {
                        $q->whereRaw("UPPER(payment_type) LIKE '%LATE CHECK%'")->orWhereRaw("UPPER(adv_type) LIKE '%LATE CHECK%'");
                    })->exists()));

            $item->status = $isEarlyCko ? 'Check Out (Early)' : ($isLateCko ? 'Check Out (Late Time)' : 'CHECK OUT');
            $cOutTime = \Carbon\Carbon::parse($item->updated_at)->setTimezone('Asia/Kolkata')->addSecond();
            $item->action_time = $cOutTime;
            $item->setAttribute('created_at', $cOutTime->toIso8601String());

            // Find linked checkout payment transaction if available
            $ckoTx = \App\Models\DayAmountTransaction::where(function($q) use ($item) {
                if (!empty($item->reservation_id)) $q->orWhere('reservation_id', $item->reservation_id);
                if (!empty($item->booking_id))     $q->orWhere('booking_id', $item->booking_id);
            })->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), ['CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT', 'CHECK OUT (EARLY)', 'CHECKOUT (EARLY)'])
              // A reservation can hold several rooms: take only this room's checkout payment
              ->when(!empty($item->room_number), fn ($q) => $q->where('room_number', (string) $item->room_number))
              ->latest()
              ->first();

            // A credit flag alone is not credit: when the advances already cover the gross (e.g. checked in on
            // credit, then paid fully by UPI) nothing is due, so the checkout is not a CREDIT checkout
            $ckoGross = (float) ($item->total_gross ?? 0);
            $ckoDue = (float) ($item->credit ?? 0) > 0
                ? (float) $item->credit
                : max(0, round($ckoGross - (float) ($item->getOriginal('advance_amt') ?? 0), 2));
            $isCredit = ($item->is_credit || strtoupper($item->pay_mode ?? '') === 'CREDIT' || ($item->credit ?? 0) > 0)
                && $ckoDue > 0.009;

            if ($isCredit) {
                $payModeToUse = 'CREDIT';
                $creditAmt = $ckoDue;
                $formattedCredit = number_format($creditAmt, 2, '.', '');
                $item->setAttribute('credit', $formattedCredit);
                $item->setAttribute('cash', '0.00');
                $item->setAttribute('upi', '0.00');
                $item->setAttribute('card', '0.00');
                $item->setAttribute('cheque', '0.00');
                $item->setAttribute('bank', '0.00');
                $item->setAttribute('advance_amt', '0.00');
                $item->setAttribute('payment', '0.00');
                $item->setAttribute('old_amount', '0.00');
            } else {
                $payModeToUse = null;
                if (!empty($item->pay_mode) && !in_array(strtoupper($item->pay_mode), ['N/A', 'CLEAR'])) {
                    $payModeToUse = strtoupper($item->pay_mode);
                } elseif ($ckoTx && (!empty($ckoTx->old_pay_mode) || !empty($ckoTx->pay_mode))) {
                    $payModeToUse = strtoupper($ckoTx->old_pay_mode ?? $ckoTx->pay_mode);
                } else {
                    $payModeToUse = 'CASH';
                }
                $item->setAttribute('credit', '0.00');

                // Determine actual payment made for/at checkout
                // No checkout payment transaction = nothing was paid at checkout (balance already cleared
                // by advances): no amount, no pay mode. Never fall back to the stay's advance / gross.
                $ckoPayAmt = 0.0;
                // A CREDIT checkout payment is not money received: never count it as cash
                if ($ckoTx && !str_contains(strtoupper((string) ($ckoTx->old_pay_mode ?? $ckoTx->pay_mode ?? '')), 'CREDIT')) {
                    $ckoPayAmt = (float) ($ckoTx->old_amount > 0 ? $ckoTx->old_amount : ((float) ($ckoTx->cash ?? 0) + (float) ($ckoTx->upi ?? 0) + (float) ($ckoTx->card ?? 0) + (float) ($ckoTx->credit ?? 0) + (float) ($ckoTx->cheque ?? 0) + (float) ($ckoTx->bank ?? 0)));
                }
                if ($ckoPayAmt <= 0) {
                    $payModeToUse = '';
                }

                $formattedCkoPay = number_format($ckoPayAmt, 2, '.', '');
                $item->setAttribute('advance_amt', $formattedCkoPay);
                $item->setAttribute('advance', $formattedCkoPay);
                // Payment = total paid for the stay when nothing was paid at checkout (as in User Date Wise)
                $item->setAttribute('payment', $ckoPayAmt > 0 ? $formattedCkoPay : number_format((float) ($item->getOriginal('advance_amt') ?? 0), 2, '.', ''));
                $item->setAttribute('old_amount', $formattedCkoPay);

                $item->setAttribute('cash', '0.00');
                $item->setAttribute('upi', '0.00');
                $item->setAttribute('card', '0.00');
                $item->setAttribute('cheque', '0.00');
                $item->setAttribute('bank', '0.00');

                if ($ckoPayAmt > 0) {
                    if (str_contains($payModeToUse, 'UPI')) {
                        $item->setAttribute('upi', $formattedCkoPay);
                    } elseif (str_contains($payModeToUse, 'CARD')) {
                        $item->setAttribute('card', $formattedCkoPay);
                    } elseif (str_contains($payModeToUse, 'CHEQUE')) {
                        $item->setAttribute('cheque', $formattedCkoPay);
                    } elseif (str_contains($payModeToUse, 'BANK') || str_contains($payModeToUse, 'ONLINE')) {
                        $item->setAttribute('bank', $formattedCkoPay);
                    } else {
                        $item->setAttribute('cash', $formattedCkoPay);
                    }
                }
            }

            $item->setAttribute('pay_mode', $payModeToUse);
            $item->setAttribute('old_pay_mode', $payModeToUse);
            $item->setAttribute('balance_amt', '0.00');
            $item->setAttribute('balance', '0.00');

            // Use actual user from ckoTx or tariff_by or shift user_name
            $actualUser = ($ckoTx && $ckoTx->user_name) ? $ckoTx->user_name : ($item->tariff_by ?: $shift->user_name);
            $item->user_name = $actualUser;
            $item->tariff_by = $actualUser;
            $item->unique_key = 'CHK_OUT_' . $item->id;

            return $item;
        });

        $roomShifts = $roomShiftsQuery->get()->reject(function ($item) {
            // Check if this RoomShift belongs to a check-in/reservation that was deleted/removed
            if ($item->reservation_id) {
                $hasCI = \App\Models\CheckIn::where('reservation_id', $item->reservation_id)->exists();
                $hasRes = \App\Models\Reservation::where('id', $item->reservation_id)->exists();
                if (!$hasCI && !$hasRes) {
                    return true;
                }
            } else {
                $hasCI = \App\Models\CheckIn::where(function ($q) use ($item) {
                    $q->where('room_number', $item->new_room_number)
                        ->orWhere('room_number', $item->old_room_number);
                })->where('check_in_guest_name', $item->guest_name)->exists();
                if (!$hasCI) {
                    return true;
                }
            }
            return false;
        })->map(function ($item) use ($shift) {
            // Resolve booking_id, phone_number & company_name
            $bookingId = null;
            $phoneNo = null;
            $companyName = $item->company_name;
            if ($item->reservation_id) {
                $res = \App\Models\Reservation::find($item->reservation_id);
                if ($res) {
                    $bookingId = $res->booking_id;
                    $phoneNo = $res->phone_no;
                    if (!$companyName) {
                        $companyName = $res->company_name;
                    }
                }
            }

            // Map each RoomShift to a mock DayAmountTransaction instance to display as a transaction record
            $tx = new DayAmountTransaction();
            $tx->incrementing = false;
            $tx->exists = true;

            $tx->setAttribute('id', 'SF-' . $item->id);
            $tx->setAttribute('reservation_id', $item->reservation_id);
            $tx->setAttribute('booking_id', $bookingId);
            $tx->setAttribute('room_number', $item->new_room_number);
            $tx->setAttribute('shifted_from', $item->old_room_number);
            $tx->setAttribute('company_name', $companyName);
            $tx->setAttribute('guest_name', $item->guest_name);
            $tx->setAttribute('guest_phone_no', $phoneNo);
            $tx->setAttribute('phone_number', $phoneNo);
            $tx->setAttribute('booking_type', $item->booking_type);
            $tx->setAttribute('room_type', $item->room_type);
            $tx->setAttribute('check_in_guest_name', $item->guest_name);
            $upperDept = strtoupper($item->department_name ?? '');
            $upperCat = strtoupper($item->category ?? '');
            $upperIssue = strtoupper($item->issue_type ?? '');
            $upperRem = strtoupper($item->remarks ?? '');
            if (str_contains($upperDept, 'MISTAKE') || str_contains($upperCat, 'MISTAKE') || str_contains($upperIssue, 'MISTAKE') || str_contains($upperRem, 'MISTAKE')) {
                // wrong room corrected (everything of the stay moved), not a real room shift
                $shiftLabel = 'Mistake Shift';
            } else {
                $shiftLabel = 'Room Shift';
            }
            $tx->setAttribute('payment_type', $shiftLabel . ' (' . $item->old_room_number . ' -> ' . $item->new_room_number . ')');
            $tx->setAttribute('cash', null);
            $tx->setAttribute('upi', null);
            $tx->setAttribute('bank', null);
            $tx->setAttribute('card', null);
            $tx->setAttribute('credit', null);
            $tx->setAttribute('cheque', null);
            $tx->setAttribute('refund', '0.00');
            $tx->setAttribute('old_amount', null);
            $tx->setAttribute('old_pay_mode', null);
            $ci = \App\Models\CheckIn::where('reservation_id', $item->reservation_id)->first();
            $shiftUser = $item->user_name ?: $item->tariff_by ?: $ci?->tariff_by ?: $ci?->user_name ?: $shift->user_name;

            $tx->setAttribute('tariff_by', $shiftUser);
            $tx->setAttribute('user_name', $shiftUser);
            $tx->setAttribute('date', $item->shift_date);
            $tx->setAttribute('time', $item->shift_time);
            $tx->setAttribute('receipt_no', 'SF-' . str_pad($item->id, 4, '0', STR_PAD_LEFT));
            $tx->setAttribute('created_at', $item->created_at);
            $tx->setAttribute('updated_at', $item->updated_at);

            // amounts of the stay, for display only (see fillRoomShiftMoney)
            $stay = $item->reservation_id
                ? \App\Models\CheckIn::where('reservation_id', $item->reservation_id)
                    ->orderByRaw('room_number = ? DESC', [(string) $item->new_room_number])->latest('id')->first()
                : null;
            $tx->setAttribute('stay_gross', (float) ($stay->total_gross ?? 0));
            $tx->setAttribute('stay_paid', (float) ($stay->advance_amt ?? 0));
            $tx->setAttribute('no_of_nights', $stay->no_of_nights ?? 1);

            $isMistakeShift = ($shiftLabel !== 'Room Shift');
            // Required properties for unified list sorting and filtering:
            $tx->setAttribute('record_type', $isMistakeShift ? 'MISTAKE_SHIFT' : 'ROOM_SHIFT');
            $tx->setAttribute('action_time', $item->created_at);
            $tx->setAttribute('status', $isMistakeShift ? 'MISTAKE SHIFT' : 'ROOM SHIFT');
            $tx->setAttribute('unique_key', 'ROOM_SHIFT_' . $item->id);

            // Dynamically remove 'status' from appends so the accessor doesn't overwrite it
            $tx->setAppends(['account_name']);

            return $tx;
        });

        $maintenanceCreatedRecords = $maintenanceCreatedQuery->get()->map(function ($item) {
            return $this->buildMaintenanceTx($item, 'MAINTENANCE_CREATED', $item->created_at);
        });

        $maintenanceUpdatedRecords = $maintenanceUpdatedQuery->get()->map(function ($item) {
            $isCleared = in_array(strtoupper($item->status ?? ''), ['CLEARED', 'COMPLETED']);
            $recType = $isCleared ? 'MAINTENANCE_CLEARED' : 'MAINTENANCE_UPDATED';
            return $this->buildMaintenanceTx($item, $recType, $item->updated_at);
        });

        $pendingAmountsDb = \App\Models\PendingAmount::where('shift_id', $shift->id)->get();
        if ($pendingAmountsDb->isEmpty()) {
            $pendingAmountsDb = \App\Models\PendingAmount::all();
        }
        // beverages marked pending ("STK-" records) are carried from the sale itself, not from a room balance
        $pendingAmountsDb = $pendingAmountsDb->reject(fn ($pa) => str_starts_with((string) $pa->original_id, 'STK-'))->values();
        if ($endTimeLimit) {
            $pendingAmountsDb = $pendingAmountsDb->filter(function($pa) use ($endTimeLimit) {
                return \Carbon\Carbon::parse($pa->created_at)->lte(\Carbon\Carbon::parse($endTimeLimit));
            });
        }
        // Each pending record is tied to its live stay (found by booking first: the saved room goes stale after a
        // room shift, e.g. marked in 301, guest now in 303); only stays still owing money are kept
        $pendingAmountsDb = $pendingAmountsDb->map(function ($pa) {
            $pa->live_ci = $this->liveCheckInForPending($pa);
            return $pa;
        })->filter(fn ($pa) => $pa->live_ci && (float) $pa->live_ci->balance_amt > 0);
        $pendingAmountsDb = $pendingAmountsDb->unique(fn ($pa) => $pa->live_ci->id)->values();

        // Every other stay checked in BEFORE this shift that still owes an unpaid (non-credit) balance is carried
        // forward the same way, so a balance (e.g. room 206) never drops out just because nobody marked it pending.
        // A stay checked in during the shift already shows its balance on its own Check In row (no second row).
        $markedStayIds = $pendingAmountsDb->map(fn ($pa) => $pa->live_ci->id)->flip();
        $carriedAt = $shift->start_time ?: $shift->created_at;
        $carriedBefore = $shiftWindowStart ?: $carriedAt;
        // Only stays an admin marked as Pending Amount are shown as Pending Amount rows; an unmarked stay with a
        // balance is no longer carried forward on its own (it showed as pending under the shift user's name)
        $openBalanceStays = collect();
        foreach ($openBalanceStays as $openCi) {
            // plain object, not a PendingAmount model: the model would cast this id to an integer
            $pendingAmountsDb->push((object) [
                'id'           => 'C' . $openCi->id,
                'booking_id'   => $openCi->booking_id,
                'room_number'  => $openCi->room_number,
                'company_name' => $openCi->company_name,
                'guest_name'   => $openCi->check_in_guest_name ?: $openCi->booking_guest_name,
                'user_name'    => $shift->user_name,
                'status'       => 'PENDING AMOUNT',
                'created_at'   => $carriedAt,
                'updated_at'   => $carriedAt,
                'live_ci'      => $openCi,
            ]);
        }

        // a Pending Amount row keeps the date / time it was marked pending (and the user who marked it), so it
        // stays in its own place in the list - not the live time, which pushed it to the top every time
        $pendingAmountRecords = $pendingAmountsDb->map(function ($pa) use ($isClosedShift) {
            $ci = $pa->live_ci;
            $pendingShownAt = \Carbon\Carbon::parse($pa->created_at);
            $tx = new DayAmountTransaction();
            $tx->incrementing = false;
            $tx->exists = true;

            $tx->setAttribute('id', 'PA-' . $pa->id);
            $tx->setAttribute('reservation_id', $ci->reservation_id);
            $tx->setAttribute('booking_id', $pa->booking_id ?: $ci->booking_id);
            $tx->setAttribute('room_number', $ci->room_number); // current room
            $tx->setAttribute('shifted_from', null);
            $tx->setAttribute('company_name', $pa->company_name);
            $tx->setAttribute('guest_name', $pa->guest_name);
            $tx->setAttribute('guest_phone_no', null);
            $tx->setAttribute('phone_number', null);
            $tx->setAttribute('booking_type', null);
            $tx->setAttribute('room_type', null);
            $tx->setAttribute('check_in_guest_name', null);
            $tx->setAttribute('payment_type', 'PENDING AMOUNT');
            $tx->setAttribute('cash', null);
            $tx->setAttribute('upi', null);
            $tx->setAttribute('bank', null);
            $tx->setAttribute('card', null);
            $tx->setAttribute('credit', null);
            $tx->setAttribute('cheque', null);
            $tx->setAttribute('refund', null);
            $tx->setAttribute('old_amount', null);
            $tx->setAttribute('old_pay_mode', null);
            $tx->setAttribute('adv_type', 'PENDING');
            $tx->setAttribute('tariff_by', $pa->user_name);
            $tx->setAttribute('user_name', $pa->user_name);
            $tx->setAttribute('date', $pendingShownAt->toDateString());
            $tx->setAttribute('time', $pendingShownAt->toTimeString());
            $tx->setAttribute('receipt_no', 'PA-' . str_pad($pa->id, 4, '0', STR_PAD_LEFT));
            $tx->setAttribute('created_at', $pendingShownAt->toDateTimeString());
            $tx->setAttribute('updated_at', $pendingShownAt->toDateTimeString());
            $tx->setAttribute('record_type', 'PENDING_AMOUNT');
            $tx->setAttribute('action_time', $pendingShownAt->toDateTimeString());
            $tx->setAttribute('no_of_nights', (int) ($ci->no_of_nights ?: 1));

            // what the guest still owes NOW (the saved figure is from when it was marked)
            $displayBalance = number_format((float) $ci->balance_amt, 2, '.', '');

            $tx->setAttribute('total_gross', $ci->total_gross);
            $tx->setAttribute('gross_amount', $ci->total_gross);
            $tx->setAttribute('balance', $displayBalance);
            $tx->setAttribute('balance_amt', $displayBalance);

            $tx->setAttribute('status', strtoupper($pa->status ?? 'PENDING AMOUNT'));
            $tx->setAttribute('unique_key', 'PA_' . $pa->id);

            $tx->setAppends(['account_name']);

            return $tx;
        });

        // PENDING beverages sold before this shift and not paid yet: carried forward as Pending Amount rows
        // (the amount is balance) until they are paid (pay mode CASH / UPI) - same as a room balance
        if ($carriedBefore) {
            $pendingBev = \App\Models\StockSale::where('pay_mode', 'PENDING')
                ->where('created_at', '<', $carriedBefore)
                ->when($endTimeLimit, fn ($q) => $q->where('created_at', '<=', $endTimeLimit))
                ->get();
            foreach ($pendingBev as $s) {
                $tx = self::stockSaleTx($s);
                $tx->setAttribute('id', 'PA-STK-' . $s->id);
                $tx->setAttribute('payment_type', 'PENDING AMOUNT');
                $tx->setAttribute('status', $s->reportLabel(true)); // "Pending Beverages (Maaza x1)"
                $tx->setAttribute('adv_type', 'PENDING');
                $tx->setAttribute('record_type', 'PENDING_AMOUNT');
                $tx->setAttribute('balance', number_format((float) $s->amount, 2, '.', ''));
                $tx->setAttribute('balance_amt', number_format((float) $s->amount, 2, '.', ''));
                $tx->setAttribute('created_at', $carriedAt);
                $tx->setAttribute('action_time', $carriedAt);
                $tx->setAttribute('unique_key', 'PA_STK_' . $s->id);
                $pendingAmountRecords->push($tx);
            }
        }

        $updatedCheckIns = $updatedCheckInsQuery->get()->map(function ($item) use ($shift, $shiftWindowStart) {
            $item->record_type = 'CHECK_IN_UPDATED';
            $item->action_time = \Carbon\Carbon::parse($item->updated_at)->setTimezone('Asia/Kolkata');
            
            $isCredit = (bool)($item->is_credit) || strtoupper($item->pay_mode ?? '') === 'CREDIT' || ((float)($item->credit ?? 0)) > 0;
            
            $lastTariffTx = \App\Models\DayAmountTransaction::where(function($q) use ($item) {
                    if ($item->reservation_id) {
                        $q->where('reservation_id', $item->reservation_id);
                    }
                    $q->orWhere('room_number', (string)$item->room_number);
                })
                ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), ['CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CHECK-IN (TARIFF)', 'TARIFF(CHANGE)', 'TARIFF (CHANGE)'])
                ->when($shiftWindowStart, fn($q) => $q->where('created_at', '>=', $shiftWindowStart))
                ->exists();

            $isCreditCompany = !empty($item->credit_company);
            $hasCreditTx = \App\Models\DayAmountTransaction::where(function($q) use ($item) {
                    if ($item->reservation_id) {
                        $q->where('reservation_id', $item->reservation_id);
                    }
                    $q->orWhere('room_number', (string)$item->room_number);
                })
                ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), ['CHECK IN (CREDIT)', 'CHECKIN (CREDIT)', 'CHECK-IN (CREDIT)', 'CHECK IN (COMPANY CREDIT)', 'CHECKIN (COMPANY CREDIT)', 'CHECK-IN (COMPANY CREDIT)'])
                ->when($shiftWindowStart, fn($q) => $q->where('created_at', '>=', $shiftWindowStart))
                ->exists();

            $statusLabel = $lastTariffTx ? 'Tariff(change)' : ($isCreditCompany ? 'CHECK IN (COMPANY CREDIT)' : ($isCredit ? 'CHECK IN (CREDIT)' : 'CHECK IN UPDATE'));
            
            $createdBeforeShift = $shiftWindowStart && \Carbon\Carbon::parse($item->created_at)->lt(\Carbon\Carbon::parse($shiftWindowStart));

            if ($statusLabel === 'CHECK IN UPDATE' || $statusLabel === 'Tariff(change)' || $statusLabel === 'CHECK IN (TARIFF)') {
                return null;
            }
            // The credit transaction itself is shown in this shift, so this synthetic credit row would duplicate it
            if ($hasCreditTx && in_array($statusLabel, ['CHECK IN (CREDIT)', 'CHECK IN (COMPANY CREDIT)'])) {
                return null;
            }

            $item->status = $statusLabel;

            $actualUser = $item->tariff_by ?: $shift->user_name;
            $item->user_name = $actualUser;
            $item->tariff_by = $actualUser;
            $item->unique_key = 'CHK_IN_UPD_' . $item->id;
            
            $item->setAttribute('credit', '0.00');
            $item->setAttribute('cash', '0.00');
            $item->setAttribute('upi', '0.00');
            $item->setAttribute('card', '0.00');
            $item->setAttribute('bank', '0.00');
            $item->setAttribute('cheque', '0.00');
            $item->setAttribute('payment', '0.00');
            $item->setAttribute('old_amount', '0.00');
            $item->setAttribute('advance_amt', '0.00');
            $item->setAttribute('balance_amt', '0.00');
            $item->setAttribute('balance', '0.00');

            return $item;
        })->filter()->values();

        // NO SHOW Reservations during this shift window
        $noShowReservationsQuery = \App\Models\Reservation::whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['NO SHOW', 'NOSHOW']);
        // The No Show row is shown at the time it was marked (updated_at), so both ends of the window
        // must be checked on that time; checking created_at let a later No Show leak into an earlier shift
        // no_show_at (when it was marked) is used when saved; older No Shows fall back to updated_at
        $noShowTimeSql = \Illuminate\Support\Facades\DB::raw('COALESCE(no_show_at, updated_at)');
        if ($shiftWindowStart) {
            $noShowReservationsQuery->where($noShowTimeSql, '>=', $shiftWindowStart);
        }
        if ($endTimeLimit) {
            $noShowReservationsQuery->where($noShowTimeSql, '<=', $endTimeLimit);
        }

        $noShowRecords = $noShowReservationsQuery->get()->map(function ($res) use ($shift) {
            $tx = new DayAmountTransaction();
            $tx->incrementing = false;
            $tx->exists = true;

            // Shown at the time it was marked No Show (not when the booking was made)
            $actionTime = \Carbon\Carbon::parse($res->no_show_at ?? $res->updated_at ?? $res->created_at)->setTimezone('Asia/Kolkata');

            $rawRoomNo = (string) ($res->room_number ?? $res->room_no ?? '');
            if (empty($rawRoomNo) && !empty($res->summary['rooms_list'])) {
                $rawRoomNo = (string) $res->summary['rooms_list'];
            }
            if (empty($rawRoomNo) && !empty($res->summary['reserved_rooms_list'])) {
                $rawRoomNo = (string) $res->summary['reserved_rooms_list'];
            }

            $gross = (float) ($res->total_gross_amt ?? 0);
            if ($gross <= 0) {
                $gross = (float) ($res->total_gross ?? $res->gross_amount ?? $res->advance_amt ?? 0);
            }

            // No Show: the unpaid part of the booking (gross - advance already paid) goes to credit
            $noShowAdv = max(
                (float) ($res->advance_amt ?? 0),
                (float) \App\Models\Advance::where('reservation_id', $res->id)->sum('advance_amount')
            );
            // balance goes to credit only when an advance was paid
            $noShowCredit = \App\Models\Reservation::noShowCredit($res, $gross);

            $tx->setAttribute('id', 'RES-NOSHOW-' . $res->id);
            $tx->setAttribute('reservation_id', $res->id);
            $tx->setAttribute('booking_id', $res->booking_id);
            $tx->setAttribute('room_number', ''); // guest never arrived, so no room on this row
            $tx->setAttribute('company_name', $res->company_name ?? 'WALKIN');
            $tx->setAttribute('guest_name', $res->guest_name ?? $res->booking_guest_name ?? '');
            $tx->setAttribute('payment_type', 'BOOKING (NO SHOW)');
            $tx->setAttribute('adv_type', 'NO SHOW');
            $tx->setAttribute('status', 'BOOKING (NO SHOW)');
            $tx->setAttribute('cash', '0.00');
            $tx->setAttribute('upi', '0.00');
            $tx->setAttribute('bank', '0.00');
            $tx->setAttribute('card', '0.00');
            $tx->setAttribute('credit', number_format($noShowCredit, 2, '.', ''));
            $tx->setAttribute('cheque', '0.00');
            $tx->setAttribute('refund', '0.00');
            $tx->setAttribute('payment', '0.00');
            $tx->setAttribute('old_amount', '0.00');
            $tx->setAttribute('advance_amt', '0.00');
            $tx->setAttribute('balance_amt', '0.00');
            $tx->setAttribute('balance', '0.00');
            $tx->setAttribute('total_gross', number_format($gross, 2, '.', ''));
            $tx->setAttribute('gross_amount', number_format($gross, 2, '.', ''));
            $tx->setAttribute('no_of_nights', (int) ($res->no_of_nights ?: 1));

            // The user who marked No Show (no_show_by); older rows fall back to the booking user
            $actualUser = $res->no_show_by ?: $res->tariff_by ?: $res->user_name ?: $shift->user_name;
            $tx->setAttribute('tariff_by', $actualUser);
            $tx->setAttribute('user_name', $actualUser);
            $tx->setAttribute('date', $actionTime->toDateString());
            $tx->setAttribute('time', $actionTime->toTimeString());
            $tx->setAttribute('receipt_no', 'RES-' . str_pad($res->id, 4, '0', STR_PAD_LEFT));
            // The page shows / sorts by created_at: use the No Show time, not the booking time
            $tx->setAttribute('created_at', $actionTime->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'));
            $tx->setAttribute('updated_at', $res->updated_at);
            $tx->setAttribute('record_type', 'RESERVATION_NO_SHOW');
            $tx->setAttribute('action_time', $actionTime);
            $tx->setAttribute('unique_key', 'RES_NOSHOW_' . $res->id);

            $tx->setAppends(['account_name']);

            // Multi-room No Show: one row per room with its share of gross / credit (same as Total Summary);
            // the last room takes the rounding remainder. unique_key RES_NOSHOW_{id}-{room} still edits the
            // reservation ({id} is read as an int).
            $rooms = array_values(array_filter(array_map('trim', explode(',', $rawRoomNo))));
            if (count($rooms) <= 1) {
                return collect([$tx]);
            }
            $n = count($rooms);
            return collect($rooms)->values()->map(function ($roomNo, $i) use ($tx, $n, $gross, $noShowCredit, $res) {
                $row = clone $tx;
                $split = fn ($total) => number_format($i === $n - 1 ? $total - round($total / $n, 2) * ($n - 1) : round($total / $n, 2), 2, '.', '');
                $row->setAttribute('total_gross', $split($gross));
                $row->setAttribute('gross_amount', $split($gross));
                $row->setAttribute('credit', $split($noShowCredit));
                $row->setAttribute('id', 'RES-NOSHOW-' . $res->id . '-' . $roomNo);
                $row->setAttribute('unique_key', 'RES_NOSHOW_' . $res->id . '-' . $roomNo);
                $row->setAppends(['account_name']);
                return $row;
            });
        })->flatten(1);

        // CANCELLED Reservations during this shift window
        $cancelledReservationsQuery = \App\Models\Reservation::whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CANCELLED', 'CANCEL', 'RESERVATION CANCELLED']);
        if ($shiftWindowStart) {
            $cancelledReservationsQuery->where(function ($q) use ($shiftWindowStart) {
                $q->where('updated_at', '>=', $shiftWindowStart)
                    ->orWhere('created_at', '>=', $shiftWindowStart);
            });
        }
        if ($endTimeLimit) {
            $cancelledReservationsQuery->where('created_at', '<=', $endTimeLimit);
        }

        $cancelledRecords = $cancelledReservationsQuery->get()->map(function ($res) use ($shift) {
            $tx = new DayAmountTransaction();
            $tx->incrementing = false;
            $tx->exists = true;

            $actionTime = \Carbon\Carbon::parse($res->updated_at ?? $res->created_at)->setTimezone('Asia/Kolkata');

            $rawRoomNo = (string) ($res->room_number ?? $res->room_no ?? '');
            if (empty($rawRoomNo) && !empty($res->summary['rooms_list'])) {
                $rawRoomNo = (string) $res->summary['rooms_list'];
            }
            if (empty($rawRoomNo) && !empty($res->summary['reserved_rooms_list'])) {
                $rawRoomNo = (string) $res->summary['reserved_rooms_list'];
            }

            $gross = (float) ($res->total_gross_amt ?? 0);
            if ($gross <= 0) {
                $gross = (float) ($res->total_gross ?? $res->gross_amount ?? $res->advance_amt ?? 0);
            }

            $tx->setAttribute('id', 'RES-CANCEL-' . $res->id);
            $tx->setAttribute('reservation_id', $res->id);
            $tx->setAttribute('booking_id', $res->booking_id);
            // A cancelled reservation never occupied a room: no room number (like No Show)
            $tx->setAttribute('room_number', '');
            $tx->setAttribute('company_name', $res->company_name ?? 'WALKIN');
            $tx->setAttribute('guest_name', $res->guest_name ?? $res->booking_guest_name ?? '');
            $tx->setAttribute('payment_type', 'RESERVATION (CANCEL)');
            $tx->setAttribute('adv_type', 'CANCEL');
            $tx->setAttribute('status', 'RESERVATION (CANCEL)');
            $tx->setAttribute('cash', '0.00');
            $tx->setAttribute('upi', '0.00');
            $tx->setAttribute('bank', '0.00');
            $tx->setAttribute('card', '0.00');
            $tx->setAttribute('credit', '0.00');
            $tx->setAttribute('cheque', '0.00');
            $tx->setAttribute('refund', '0.00');
            $tx->setAttribute('payment', '0.00');
            $tx->setAttribute('old_amount', '0.00');
            $tx->setAttribute('advance_amt', '0.00');
            $tx->setAttribute('balance_amt', '0.00');
            $tx->setAttribute('balance', '0.00');
            $tx->setAttribute('total_gross', number_format($gross, 2, '.', ''));
            $tx->setAttribute('gross_amount', number_format($gross, 2, '.', ''));
            $tx->setAttribute('no_of_nights', (int) ($res->no_of_nights ?: 1));

            $actualUser = $res->tariff_by ?: $res->user_name ?: $shift->user_name;
            $tx->setAttribute('tariff_by', $actualUser);
            $tx->setAttribute('user_name', $actualUser);
            $tx->setAttribute('date', $actionTime->toDateString());
            $tx->setAttribute('time', $actionTime->toTimeString());
            $tx->setAttribute('receipt_no', 'RES-' . str_pad($res->id, 4, '0', STR_PAD_LEFT));
            $tx->setAttribute('created_at', $res->created_at);
            $tx->setAttribute('updated_at', $res->updated_at);
            $tx->setAttribute('record_type', 'RESERVATION_CANCEL');
            $tx->setAttribute('action_time', $actionTime);
            $tx->setAttribute('unique_key', 'RES_CANCEL_' . $res->id);

            $tx->setAppends(['account_name']);

            return $tx;
        });

        $allUnified = $createdCheckIns
            ->concat($mappedTransactions)
            ->concat($updatedCheckIns)
            ->concat($checkedOutRecords)
            ->concat($roomShifts)
            ->concat($maintenanceCreatedRecords)
            ->concat($maintenanceUpdatedRecords)
            ->concat($pendingAmountRecords)
            ->concat($noShowRecords)
            ->concat($cancelledRecords)
            ->reject(function ($item) {
                $pType = strtoupper(trim((string)($item->payment_type ?? '')));
                $aType = strtoupper(trim((string)($item->adv_type ?? '')));
                $status = strtoupper(trim((string)($item->status ?? '')));
                $srvName = strtoupper(trim((string)($item->service_name ?? '')));
                
                if (str_contains($pType, 'RESERVATION (EDIT)') || str_contains($pType, 'RESERVATION EDIT')
                    || str_contains($aType, 'RESERVATION (EDIT)') || str_contains($aType, 'RESERVATION EDIT')
                    || str_contains($status, 'RESERVATION (EDIT)') || str_contains($status, 'RESERVATION EDIT')) {
                    return true;
                }

                if (str_contains($pType, 'CHECK IN (EDIT)') || str_contains($pType, 'CHECKIN (EDIT)') || str_contains($pType, 'CHECK-IN (EDIT)') || str_contains($pType, 'CHECK IN EDIT')
                    || str_contains($aType, 'CHECK IN (EDIT)') || str_contains($aType, 'CHECKIN (EDIT)') || str_contains($aType, 'CHECK-IN (EDIT)') || str_contains($aType, 'CHECK IN EDIT')
                    || str_contains($status, 'CHECK IN (EDIT)') || str_contains($status, 'CHECKIN (EDIT)') || str_contains($status, 'CHECK-IN (EDIT)') || str_contains($status, 'CHECK IN EDIT')) {
                    return true;
                }

                return in_array($pType, ['SETTLEMENT', 'SETTLEMENT PAY', 'CHECKOUT SETTLEMENT', 'CHECK OUT SETTLEMENT']) 
                    || in_array($aType, ['SETTLEMENT', 'SETTLEMENT PAY', 'CHECKOUT SETTLEMENT', 'CHECK OUT SETTLEMENT']) 
                    || in_array($status, ['SETTLEMENT', 'SETTLEMENT PAY', 'CHECKOUT SETTLEMENT', 'CHECK OUT SETTLEMENT'])
                    || str_contains($srvName, 'SETTLEMENT');
            })
            ->sortByDesc(function ($item) {
                $time = \Carbon\Carbon::parse($item->action_time)->timestamp;
                $typePriority = match ($item->record_type ?? '') {
                    'DAY_AMOUNT_TRANSACTION' => 2,
                    'CHECK_IN_CREATED' => 1,
                    default => 0,
                };
                return ($time * 10) + $typePriority;
            })
            ->values();

        // Assign active balance ONCE to the latest transaction record per room/reservation
        $latestRecordKeys = [];
        $checkInBalances = [];

        foreach ($allUnified as $tx) {
            $pType = strtoupper(trim((string) ($tx->payment_type ?? $tx->status ?? '')));
            $aType = strtoupper(trim((string) ($tx->adv_type ?? '')));

            if (in_array($pType, ['CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT', 'CHECKED-OUT', 'CHECKED OUT', 'REFUND']) 
                || in_array($aType, ['CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT', 'REFUND', 'EXTRA']) 
                || str_contains($pType, 'ADVANCE') 
                || str_contains($aType, 'ADVANCE')
                || str_contains($pType, 'RESERVATION') 
                || str_contains($aType, 'RESERVATION')
                || !empty($tx->guest_additional_service_id)
                || str_starts_with((string)($tx->id ?? ''), 'SRV-')
                || str_contains((string)($tx->id ?? ''), 'STK-')) { // beverages, also carried "PA-STK-" rows
                continue;
            }

            $resId = $tx->reservation_id ?? null;
            $roomNo = $tx->room_number ?? $tx->room_no ?? null;
            $groupKey = $roomNo ? ($resId ? ('RM_' . $roomNo . '_RES_' . $resId) : ('RM_' . $roomNo)) : ($resId ? ('RES_' . $resId) : null);

            if ($groupKey && !isset($latestRecordKeys[$groupKey])) {
                $latestRecordKeys[$groupKey] = $tx->unique_key ?? null;

                if (!isset($checkInBalances[$groupKey])) {
                    $ci = null;
                    if ($roomNo) {
                        $ciQuery = \App\Models\CheckIn::where('room_number', $roomNo)
                            ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'checked-out', 'CHECKED-OUT', 'CHECK OUT']);
                        if ($resId) {
                            $ciQuery->where('reservation_id', $resId);
                        }
                        $ci = $ciQuery->latest('id')->first();
                    } elseif ($resId) {
                        $ci = \App\Models\CheckIn::where('reservation_id', $resId)
                            ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'checked-out', 'CHECKED-OUT', 'CHECK OUT'])
                            ->latest('id')->first();
                    }

                    $balVal = 0.0;
                    if ($ci) {
                        $balVal = (float) $ci->balance_amt;
                        // Credit stays have balance 0 because the amount moved to credit; do not rebuild it from gross
                        $ciIsCredit = (bool) $ci->is_credit || strtoupper((string) $ci->pay_mode) === 'CREDIT' || (float) $ci->credit > 0;
                        if ($balVal <= 0 && (float)$ci->total_gross > 0 && !$ciIsCredit) {
                            $paidSoFar = \App\Models\DayAmountTransaction::where(function($q) use ($resId, $roomNo) {
                                if ($resId) $q->where('reservation_id', $resId);
                                elseif ($roomNo) $q->where('room_number', $roomNo);
                            })->whereNotIn('payment_type', ['REFUND', 'CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT'])->sum('old_amount');
                            $balVal = max(0, (float)$ci->total_gross - $paidSoFar);
                        }
                    } else {
                        // CheckIn does not exist yet (Reservation only) -> balance should be 0.00
                        $balVal = 0.0;
                    }

                    $checkInBalances[$groupKey] = number_format(max(0, $balVal), 2, '.', '');
                }
            }
        }

        // Stays shown by a Pending Amount row: that row carries the live balance, the stay's other rows none
        $pendingBookingKeys = $allUnified->filter(fn ($t) => ($t->record_type ?? '') === 'PENDING_AMOUNT'
                && !str_contains((string) ($t->id ?? ''), 'STK-')) // a pending beverage is not the room's balance
            ->map(fn ($t) => strtoupper(trim((string) $t->booking_id)) . '|' . (string) $t->room_number)->flip();

        foreach ($allUnified as $tx) {
            $pType = strtoupper(trim((string) ($tx->payment_type ?? $tx->status ?? '')));
            $aType = strtoupper(trim((string) ($tx->adv_type ?? '')));
            $recType = $tx->record_type ?? '';

            if ($recType === 'PENDING_AMOUNT') {
                continue; // keeps its live balance
            }
            // beverages keep their own balance (the amount when PENDING, else 0), never the room's balance
            if (str_starts_with((string) ($tx->id ?? ''), 'STK-')) {
                continue;
            }
            if (isset($pendingBookingKeys[strtoupper(trim((string) ($tx->booking_id ?? ''))) . '|' . (string) ($tx->room_number ?? '')])) {
                $tx->setAttribute('balance', '0.00');
                $tx->setAttribute('balance_amt', '0.00');
                continue;
            }

            if (in_array($pType, ['CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT', 'CHECKED-OUT', 'CHECKED OUT', 'REFUND'])
                || in_array($aType, ['CHECKOUT PAY', 'CHECKOUT', 'CHECK OUT', 'REFUND'])
                || str_contains($pType, 'RESERVATION') 
                || str_contains($aType, 'RESERVATION')) {
                $tx->setAttribute('balance', '0.00');
                $tx->setAttribute('balance_amt', '0.00');
                continue;
            }

            if ($aType === 'EXTRA' || !empty($tx->guest_additional_service_id) || str_starts_with((string)($tx->id ?? ''), 'SRV-')) {
                $tGross = (float) ($tx->total_charges ?? $tx->total_gross ?? $tx->gross_amount ?? 0);
                $tPaid = (float) ($tx->present_paid ?? ((float)($tx->cash ?? 0) + (float)($tx->upi ?? 0) + (float)($tx->card ?? 0) + (float)($tx->cheque ?? 0) + (float)($tx->bank ?? 0)));
                if ($tPaid <= 0) {
                    $tPaid = (float) ($tx->old_amount ?? 0);
                }
                $remBal = (float) ($tx->remaining_balance ?? 0);

                if ($tGross > $tPaid) {
                    $extraBal = number_format($tGross - $tPaid, 2, '.', '');
                    $tx->setAttribute('balance', $extraBal);
                    $tx->setAttribute('balance_amt', $extraBal);
                } elseif ($remBal > 0) {
                    $extraBal = number_format($remBal, 2, '.', '');
                    $tx->setAttribute('balance', $extraBal);
                    $tx->setAttribute('balance_amt', $extraBal);
                } else {
                    $tx->setAttribute('balance', '0.00');
                    $tx->setAttribute('balance_amt', '0.00');
                }
                continue;
            }

            $resId = $tx->reservation_id ?? null;
            $roomNo = $tx->room_number ?? $tx->room_no ?? null;
            $groupKey = $roomNo ? ($resId ? ('RM_' . $roomNo . '_RES_' . $resId) : ('RM_' . $roomNo)) : ($resId ? ('RES_' . $resId) : null);

            // Assign balance ONLY to the single latest transaction record per room/reservation
            if ($groupKey && isset($checkInBalances[$groupKey]) && isset($latestRecordKeys[$groupKey]) && $tx->unique_key === $latestRecordKeys[$groupKey]) {
                $balToSet = $checkInBalances[$groupKey];
                $tx->setAttribute('balance', $balToSet);
                $tx->setAttribute('balance_amt', $balToSet);
            } else {
                $tx->setAttribute('balance', '0.00');
                $tx->setAttribute('balance_amt', '0.00');
            }
        }

        foreach ($allUnified as $tx) {
            $rawUser = $tx->user_name ?? $tx->tariff_by ?? $shift->user_name ?? '';
            $cleanUser = $this->normalizeUserName($rawUser);
            $tx->user_name = $cleanUser;
            $tx->tariff_by = $cleanUser;

            $pTypeUpper = strtoupper(trim((string) ($tx->payment_type ?? $tx->status ?? '')));
            $aTypeUpper = strtoupper(trim((string) ($tx->adv_type ?? '')));

            $isAdvanceTx = str_contains($pTypeUpper, 'ADVANCE') || str_contains($aTypeUpper, 'ADVANCE') || in_array($pTypeUpper, ['ROOM ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'CHECKIN ADVANCE']);
            
            $existingAdv = (float)($tx->getAttributes()['advance_amt'] ?? $tx->getAttributes()['advance'] ?? 0);
            if ($existingAdv > 0) {
                $formattedAdv = number_format($existingAdv, 2, '.', '');
            } elseif ($isAdvanceTx) {
                $paySum = (float)($tx->old_amount > 0 ? $tx->old_amount : ((float)($tx->cash ?? 0) + (float)($tx->upi ?? 0) + (float)($tx->card ?? 0) + (float)($tx->bank ?? 0) + (float)($tx->cheque ?? 0)));
                $formattedAdv = number_format($paySum, 2, '.', '');
            } else {
                $formattedAdv = '0.00';
            }
            $tx->setAttribute('advance_amt', $formattedAdv);
            $tx->setAttribute('advance', $formattedAdv);
        }

        // Group transactions by reservation/booking to calculate cumulative payment & advance
        $groupedByBooking = [];
        foreach ($allUnified as $tx) {
            // beverages are paid on their own: not part of the stay's running payment
            if (str_contains((string) ($tx->id ?? ''), 'STK-')) {
                continue;
            }
            $key = $tx->booking_id ?: ($tx->reservation_id ? 'RES_' . $tx->reservation_id : ($tx->room_number ? 'RM_' . $tx->room_number : null));
            if ($key) {
                $groupedByBooking[$key][] = $tx;
            }
        }

        foreach ($groupedByBooking as $key => $txList) {
            // Sort chronological (oldest action_time first)
            usort($txList, function ($a, $b) {
                return strtotime($a->action_time ?? $a->created_at ?? 0) <=> strtotime($b->action_time ?? $b->created_at ?? 0);
            });

            // Find the latest non-empty guest_name and company_name for this booking/room
            $latestGuestName = null;
            $latestCompanyName = null;

            $sampleTx = $txList[0];
            $bId = $sampleTx->booking_id ?? null;
            $resId = $sampleTx->reservation_id ?? null;
            $rNo = $sampleTx->room_number ?? $sampleTx->room_no ?? null;

            $ci = null;
            if ($bId) {
                $ci = \App\Models\CheckIn::where('booking_id', $bId)->latest('id')->first();
            }
            if (!$ci && $rNo) {
                $ci = \App\Models\CheckIn::where('room_number', $rNo)
                    ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'checked-out', 'CHECKED-OUT', 'CHECK OUT'])
                    ->latest('id')->first();
            }
            if (!$ci && $resId) {
                $ci = \App\Models\CheckIn::where('reservation_id', $resId)->latest('id')->first();
            }

            if ($ci) {
                if (!empty($ci->guest_name)) $latestGuestName = $ci->guest_name;
                if (!empty($ci->company_name)) $latestCompanyName = $ci->company_name;
            } elseif ($resId) {
                $res = \App\Models\Reservation::find($resId);
                if ($res) {
                    if (!empty($res->guest_name)) $latestGuestName = $res->guest_name;
                    if (!empty($res->company_name)) $latestCompanyName = $res->company_name;
                }
            }

            foreach (array_reverse($txList) as $tItem) {
                $gName = trim((string)($tItem->check_in_guest_name ?? $tItem->guest_name ?? ''));
                $cName = trim((string)($tItem->company_name ?? ''));
                if (!$latestGuestName && !empty($gName)) {
                    $latestGuestName = $gName;
                }
                if (!$latestCompanyName && !empty($cName)) {
                    $latestCompanyName = $cName;
                }
            }

            // A multi-room booking shares one booking id: each room keeps its own guest (401 APPARAO,
            // 402 VINOD KUMAR), not the name of the booking's latest check-in
            $roomGuestNames = [];
            if ($bId) {
                $roomsInGroup = collect($txList)->pluck('room_number')->filter()->map(fn ($r) => (string) $r)->unique();
                if ($roomsInGroup->count() > 1) {
                    foreach ($roomsInGroup as $rm) {
                        $rci = \App\Models\CheckIn::where('booking_id', $bId)->where('room_number', $rm)->latest('id')->first();
                        $nm = $rci ? trim((string) ($rci->check_in_guest_name ?: $rci->booking_guest_name)) : '';
                        if ($nm !== '') {
                            $roomGuestNames[$rm] = $nm;
                        }
                    }
                }
            }

            // Multi-room booking: each room's Payment is its own running total (402 must not add 401's money)
            $multiRoomGroup = collect($txList)->pluck('room_number')->filter()->map(fn ($r) => (string) $r)->unique()->count() > 1;
            $runningPaidByRoom = [];
            foreach ($txList as $tx) {
                $runKey = $multiRoomGroup ? (string) ($tx->room_number ?? '') : '_';
                $runningPaid = $runningPaidByRoom[$runKey] ?? 0.0;
                $rowGuestName = $roomGuestNames[(string) ($tx->room_number ?? '')] ?? $latestGuestName;
                if ($rowGuestName) {
                    $tx->guest_name = $rowGuestName;
                    $tx->check_in_guest_name = $rowGuestName;
                }
                if ($latestCompanyName) {
                    $tx->company_name = $latestCompanyName;
                }

                // Per transaction (these were left over from the previous loop's LAST transaction, so one
                // "CHECK IN (CREDIT)" at the end of a shift made every row an audit row with 0 money)
                $pTypeUpper = strtoupper(trim((string) ($tx->payment_type ?? $tx->status ?? '')));
                $aTypeUpper = strtoupper(trim((string) ($tx->adv_type ?? '')));
                $statusUpper = strtoupper(trim((string)($tx->status ?? $tx->payment_type ?? '')));
                $isCheckInRecord = ($tx->record_type ?? '') === 'CHECK_IN_CREATED'
                    || in_array($statusUpper, ['CHECK IN', 'CHECKIN', 'CHECK-IN', 'CHECK IN (DAY BEFORE)']);

                $isAudit = !$isCheckInRecord && (in_array($pTypeUpper, ['GUEST (COMPANY NAME)', 'GUEST (GST NO)', 'GUEST (GST NO & COMPANY NAME)', 'BREAKFAST (TODAY)', 'BREAKFAST(TODAY)', 'CHECKOUT (TIME UPDATE)', 'CHECKOUT (TTIME UPDATE)', 'CHECKOUTTIME(UPDATE)', 'CH-OUT (TIME UPDATE)', 'CH-OUT(TIME UPDATE)', 'CHECK IN (EDIT)', 'CHECKIN (EDIT)', 'CHECK-IN (EDIT)', 'CHECK IN EDIT', 'CHECK IN (NAME EDIT)', 'CHECK IN (PHONE EDIT)', 'CHECK IN UPDATE', 'CHECKIN UPDATE', 'CHECK-IN UPDATE', 'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CONTINUE', 'STAY EXTENSION', 'PRINT BILL YES', 'PRINT BILL NO'])
                    || in_array($aTypeUpper, ['GUEST (COMPANY NAME)', 'GUEST (GST NO)', 'GUEST (GST NO & COMPANY NAME)', 'BREAKFAST (TODAY)', 'BREAKFAST(TODAY)', 'CHECKOUT (TIME UPDATE)', 'CHECKOUT (TTIME UPDATE)', 'CHECKOUTTIME(UPDATE)', 'CH-OUT (TIME UPDATE)', 'CH-OUT(TIME UPDATE)', 'CHECK IN (EDIT)', 'CHECKIN (EDIT)', 'CHECK-IN (EDIT)', 'CHECK IN EDIT', 'CHECK IN (NAME EDIT)', 'CHECK IN (PHONE EDIT)', 'CHECK IN UPDATE', 'CHECKIN UPDATE', 'CHECK-IN UPDATE', 'CHECK IN (TARIFF)', 'CHECKIN (TARIFF)', 'CONTINUE', 'STAY EXTENSION', 'PRINT BILL YES', 'PRINT BILL NO'])
                    // whole word: "CREDIT" contains "EDIT" but is not an edit
                    || preg_match('/\bEDIT\b/', $pTypeUpper) || preg_match('/\bEDIT\b/', $aTypeUpper)
                    // Check In (Credit) / (Company Credit) rows carry no money in the shift (as before)
                    || preg_match('/CHECK[\s-]?IN\s*\((COMPANY )?CREDIT\)/', $pTypeUpper) || preg_match('/CHECK[\s-]?IN\s*\((COMPANY )?CREDIT\)/', $aTypeUpper)
                    || str_contains($pTypeUpper, 'GUEST') || str_contains($aTypeUpper, 'GUEST')
                    // BREAKFAST (TODAY) / (SETTLEMENT) logs carry no money, but a BREAKFAST additional service is a real payment
                    || ((str_contains($pTypeUpper, 'BREAKFAST') || str_contains($aTypeUpper, 'BREAKFAST'))
                        && !str_starts_with((string) $tx->id, 'SRV-') && empty($tx->guest_additional_service_id))
                    || str_contains($pTypeUpper, 'TIME UPDATE') || str_contains($aTypeUpper, 'TIME UPDATE')
                    || str_contains($pTypeUpper, 'CHECKOUTTIME') || str_contains($aTypeUpper, 'CHECKOUTTIME'));

                if ($isCheckInRecord) {
                    $explicitPay = (float)($tx->cash ?? 0) + (float)($tx->upi ?? 0) + (float)($tx->card ?? 0) + (float)($tx->bank ?? 0) + (float)($tx->cheque ?? 0);
                } else {
                    $explicitPay = (float)($tx->cash ?? 0) + (float)($tx->upi ?? 0) + (float)($tx->card ?? 0) + (float)($tx->bank ?? 0) + (float)($tx->cheque ?? 0);
                    if ($explicitPay <= 0) {
                        $explicitPay = (float)($tx->old_amount ?? $tx->payment ?? 0);
                    }
                }

                if (!$isAudit && $explicitPay > 0 && $pTypeUpper !== 'REFUND' && $aTypeUpper !== 'REFUND') {
                    $runningPaid += $explicitPay;
                }
                $runningPaidByRoom[$runKey] = $runningPaid;

                $formattedCum = number_format($runningPaid, 2, '.', '');
                $tx->setAttribute('cumulative_payment', $formattedCum);
                $tx->setAttribute('cumulative_advance', $formattedCum);

                if ($isAudit) {
                    $tx->setAttribute('payment', '0.00');
                    $tx->setAttribute('payment_amt', '0.00');
                    $tx->setAttribute('advance_amt', '0.00');
                    $tx->setAttribute('advance', '0.00');
                    $tx->setAttribute('balance_amt', '0.00');
                    $tx->setAttribute('balance', '0.00');
                    $tx->setAttribute('credit', '0.00');
                    $tx->setAttribute('cash', '0.00');
                    $tx->setAttribute('upi', '0.00');
                    $tx->setAttribute('card', '0.00');
                    $tx->setAttribute('bank', '0.00');
                    $tx->setAttribute('cheque', '0.00');
                } elseif ($isCheckInRecord) {
                    $totAdvForBooking = (float)\App\Models\DayAmountTransaction::where(function($query) use ($tx) {
                        $hasRef = false;
                        if (!empty($tx->booking_id)) { $query->orWhere('booking_id', $tx->booking_id); $hasRef = true; }
                        if (!empty($tx->reservation_id)) { $query->orWhere('reservation_id', $tx->reservation_id); $hasRef = true; }
                        if (!$hasRef) { $query->whereRaw('1 = 0'); }
                    })->where(function($q) {
                        $q->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(payment_type)'), ['CHECKIN ADVANCE', 'ADVANCE', 'ROOM ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'RESERVATION', 'ADV'])
                          ->orWhereIn(\Illuminate\Support\Facades\DB::raw('UPPER(adv_type)'), ['CHECKIN ADVANCE', 'ADVANCE', 'ROOM ADVANCE', 'RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE', 'RESERVATION', 'ADV']);
                    })->sum('old_amount');

                    if ($totAdvForBooking <= 0 && !empty($tx->reservation_id)) {
                        $resObj = \App\Models\Reservation::find($tx->reservation_id);
                        if ($resObj && (float)($resObj->advance_amt ?? 0) > 0) {
                            $totAdvForBooking = (float)$resObj->advance_amt;
                        }
                    }

                    $grossAmt = (float)($tx->total_gross > 0 ? $tx->total_gross : ($tx->gross_amount > 0 ? $tx->gross_amount : 1500));
                    $payToSet = number_format($totAdvForBooking, 2, '.', '');
                    // Credit stay: the amount moved to credit, nothing is pending as balance
                    $txIsCredit = (bool) ($tx->is_credit ?? false) || !empty($tx->credit_company)
                        || str_contains($pTypeUpper, 'CREDIT') || str_contains($statusUpper, 'CREDIT');
                    $balToSet = $txIsCredit ? '0.00' : number_format(max(0, $grossAmt - $totAdvForBooking), 2, '.', '');
                    // Balance = what is still pending NOW (same as User Date Wise): live stay balance,
                    // 0 once checked out / credit
                    if (!$txIsCredit && ($tx->record_type ?? '') === 'CHECK_IN_CREATED') {
                        $liveCi = \App\Models\CheckIn::find($tx->id);
                        if ($liveCi) {
                            $ciClosed = in_array(strtoupper((string) $liveCi->status), ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED']);
                            $balToSet = ($ciClosed || $liveCi->is_credit) ? '0.00' : number_format(max(0, (float) $liveCi->balance_amt), 2, '.', '');
                        }
                    }
                    // Balance moved to a Pending Amount row: that row shows it, not the Check In row (else counted twice)
                    if (isset($pendingBookingKeys[strtoupper(trim((string) ($tx->booking_id ?? ''))) . '|' . (string) ($tx->room_number ?? '')])) {
                        $balToSet = '0.00';
                    }

                    $tx->setAttribute('payment', $payToSet);
                    $tx->setAttribute('payment_amt', $payToSet);
                    $tx->setAttribute('balance', $balToSet);
                    $tx->setAttribute('balance_amt', $balToSet);
                    $tx->setAttribute('pay_mode', '');
                    $tx->setAttribute('old_pay_mode', '');
                    $tx->setAttribute('single_advance', '0.00');
                    $tx->setAttribute('advance_amt', '0.00');
                    $tx->setAttribute('advance', '0.00');
                } elseif ($explicitPay > 0) {
                    $formattedSingle = number_format($explicitPay, 2, '.', '');
                    $isExtraService = (str_starts_with((string)($tx->id ?? ''), 'SRV-'))
                        || ($aTypeUpper === 'EXTRA')
                        || in_array($pTypeUpper, ['EXTRA PERSON', 'EXTRA', 'EXTRA_PERSON', 'EARLY CHECKIN', 'EARLY CHECK-IN', 'EARLY CHECK-IN CHARGES', 'FOOD', 'LOCK DAMAGE', 'LAUNDRY', 'ADDITIONAL SERVICE'])
                        || str_contains($pTypeUpper, 'EARLY CHECK')
                        || str_contains($pTypeUpper, 'EXTRA')
                        || str_contains($pTypeUpper, 'FOOD')
                        || str_contains($pTypeUpper, 'LOCK DAMAGE');

                    if ($isExtraService) {
                        $tx->setAttribute('payment', '0.00');
                        $tx->setAttribute('payment_amt', '0.00');
                    } else {
                        $tx->setAttribute('payment', $formattedCum);
                    }
                    $tx->setAttribute('single_advance', $formattedSingle);
                    $tx->setAttribute('advance_amt', $formattedSingle);
                    $tx->setAttribute('advance', $formattedSingle);

                    $isAdvTypeRec = str_contains($pTypeUpper, 'ADVANCE') || str_contains($aTypeUpper, 'ADVANCE')
                        || str_contains($pTypeUpper, 'RESERVATION') || str_contains($aTypeUpper, 'RESERVATION');
                    if ($isAdvTypeRec && !str_contains($pTypeUpper, 'CHECK IN') && !str_contains($pTypeUpper, 'CHECKIN')) {
                        $tx->setAttribute('payment', $formattedSingle);
                        $tx->setAttribute('balance_amt', '0.00');
                        $tx->setAttribute('balance', '0.00');
                    }
                }
            }
        }

        foreach ($allUnified as $tx) {
            $status = $tx->status ?? $tx->payment_type ?? '';
            $cleaned = $this->cleanGuestNameForDisplay(
                $tx->guest_name ?: $tx->check_in_guest_name,
                $status,
                $tx->room_number,
                $tx->created_at,
                $tx->reservation_id
            );
            $tx->guest_name = $cleaned;
            $tx->check_in_guest_name = $cleaned;
        }

        return $allUnified->sortByDesc('action_time')->values();
    }

    private function applyShiftFilter(Request $request, $unifiedTransactions)
    {
        $statusParam = strtolower(trim((string) $request->query('status', '')));
        $statusValues = array_filter(array_map('trim', explode(',', $statusParam)));

        $checkInFilter = $request->boolean('check_in') || $request->boolean('checkin') 
            || in_array('checkin', $statusValues) || in_array('check_in', $statusValues) || in_array('check in', $statusValues);

        $checkOutFilter = $request->boolean('check_out') || $request->boolean('checkout') 
            || in_array('checkout', $statusValues) || in_array('check_out', $statusValues) || in_array('check out', $statusValues);

        $advanceFilter = $request->boolean('advance') 
            || in_array('advance', $statusValues);

        $creditFilter = $request->boolean('credit') 
            || in_array('credit', $statusValues);

        $balanceFilter = $request->boolean('balance') 
            || in_array('balance', $statusValues);

        $hasFilter = $checkInFilter || $checkOutFilter || $advanceFilter || $creditFilter || $balanceFilter;

        // Beverages: only stock sale rows (water bottles, cool drinks...)
        if ($request->boolean('beverages') || in_array('beverages', $statusValues)) {
            return $unifiedTransactions->filter(fn ($tx) => str_contains((string) ($tx->id ?? ''), 'STK-'))->values();
        }

        if (!$hasFilter) {
            return $unifiedTransactions;
        }

        return $unifiedTransactions->filter(function ($tx) use ($checkInFilter, $checkOutFilter, $advanceFilter, $creditFilter, $balanceFilter) {
            $st = strtoupper(trim((string) ($tx->status ?? '')));
            $pt = strtoupper(trim((string) ($tx->payment_type ?? '')));
            $at = strtoupper(trim((string) ($tx->adv_type ?? '')));
            $pm = strtoupper(trim((string) ($tx->pay_mode ?? $tx->old_pay_mode ?? '')));

            $advAmt = (float) ($tx->advance_amt ?? $tx->advance ?? $tx->single_advance ?? 0);
            $credAmt = (float) ($tx->credit ?? 0);
            $balAmt = (float) ($tx->balance_amt ?? $tx->balance ?? 0);
            $recType = strtoupper(trim((string) ($tx->record_type ?? '')));

            if ($checkInFilter) {
                // "Check In (Credit)" rows belong to the Credit filter, not Check In
                $isCreditCheckIn = str_contains($st, 'CREDIT') || str_contains($pt, 'CREDIT') || str_contains($at, 'CREDIT')
                    || str_contains($st, 'UPDATE') || str_contains($pt, 'UPDATE'); // Check In Update is an edit
                if (!$isCreditCheckIn && (str_contains($st, 'CHECK IN') || str_contains($st, 'CHECKIN')
                    || str_contains($pt, 'CHECK IN') || str_contains($pt, 'CHECKIN')
                    || str_contains($at, 'CHECK IN') || str_contains($at, 'CHECKIN')
                    || $recType === 'CHECK_IN_CREATED' || $recType === 'CHECK_IN_UPDATED')) {
                    return true;
                }
            }

            if ($checkOutFilter) {
                // a "Late Check Out" additional service is a charge, not a checkout
                $isServiceRow = str_starts_with((string) ($tx->id ?? ''), 'SRV-') || !empty($tx->guest_additional_service_id) || $at === 'EXTRA';
                if (!$isServiceRow && (str_contains($st, 'CHECK OUT') || str_contains($st, 'CHECKOUT')
                    || str_contains($pt, 'CHECK OUT') || str_contains($pt, 'CHECKOUT')
                    || str_contains($at, 'CHECK OUT') || str_contains($at, 'CHECKOUT')
                    || $recType === 'CHECKED_OUT')) {
                    return true;
                }
            }

            if ($advanceFilter) {
                if ($advAmt > 0
                    || str_contains($st, 'ADVANCE') || str_contains($st, 'ADV')
                    || str_contains($pt, 'ADVANCE') || str_contains($pt, 'ADV')
                    || str_contains($at, 'ADVANCE') || str_contains($at, 'ADV')) {
                    return true;
                }
            }

            if ($creditFilter) {
                // Only rows that actually carry a credit amount (checkout to credit, no-show...);
                // "Check In (Credit)" labels have credit 0 and are not credit entries
                if ($credAmt > 0) {
                    return true;
                }
            }

            if ($balanceFilter) {
                if ($balAmt > 0
                    || str_contains($st, 'PENDING') || str_contains($pt, 'PENDING') || str_contains($at, 'PENDING')) {
                    return true;
                }
            }

            return false;
        })->values();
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

    public function buildMaintenanceTx($item, string $recordType, $actionTime)
    {
        $tx = new DayAmountTransaction();
        $tx->incrementing = false;
        $tx->setAttribute('unique_key', $recordType . '_' . $item->id);
        $tx->exists = true;

        $suffix = 'C';
        if ($recordType === 'MAINTENANCE_UPDATED')
            $suffix = 'U';
        elseif ($recordType === 'MAINTENANCE_CLEARED')
            $suffix = 'CL';

        $tx->setAttribute('id', 'MNT-' . $item->id . '-' . $suffix);
        $tx->setAttribute('reservation_id', null);
        $tx->setAttribute('booking_id', null);
        $tx->setAttribute('room_number', $item->room_number);
        $tx->setAttribute('shifted_from', null);
        $tx->setAttribute('company_name', null);
        $tx->setAttribute('guest_name', $item->remark ?? $item->issue_type ?? 'Maintenance');
        $tx->setAttribute('guest_phone_no', null);
        $tx->setAttribute('phone_number', null);
        $tx->setAttribute('booking_type', null);
        $tx->setAttribute('room_type', null);
        $tx->setAttribute('check_in_guest_name', null);
        $tx->setAttribute('payment_type', ($item->department_name ?? 'MAINTENANCE') . ' - ' . ($item->category ?? $item->issue_type ?? $item->status));
        $tx->setAttribute('cash', null);
        $tx->setAttribute('upi', null);
        $tx->setAttribute('bank', null);
        $tx->setAttribute('card', null);
        $tx->setAttribute('credit', null);
        $tx->setAttribute('cheque', null);
        $tx->setAttribute('refund', null);
        $tx->setAttribute('old_amount', null);
        $tx->setAttribute('old_pay_mode', null);
        $tx->setAttribute('adv_type', 'MAINTENANCE');
        $tx->setAttribute('tariff_by', $item->user_name);
        $tx->setAttribute('user_name', $item->user_name);
        $tx->setAttribute('date', $item->date);
        $tx->setAttribute('time', $item->issue_time ? substr($item->issue_time, 11) : null);
        $tx->setAttribute('receipt_no', 'MNT-' . str_pad($item->id, 4, '0', STR_PAD_LEFT));
        $tx->setAttribute('created_at', $item->created_at);
        $tx->setAttribute('updated_at', $item->updated_at);
        $tx->setAttribute('record_type', $recordType);
        $tx->setAttribute('action_time', $actionTime);

        // Map all specific maintenance fields directly so the frontend has full context
        $tx->setAttribute('department_name', $item->department_name);
        $tx->setAttribute('category', $item->category);
        $tx->setAttribute('remark', $item->remark);
        $tx->setAttribute('issue_type', $item->issue_type);
        $tx->setAttribute('current_condition', $item->current_condition);
        $tx->setAttribute('maintenance_amount', $item->amount);
        $tx->setAttribute('maintenance_payment_mode', $item->payment_mode);
        $tx->setAttribute('payment_remarks', $item->payment_remarks);
        $tx->setAttribute('issue_time', $item->issue_time);

        // Set status based on DB value
        $tx->setAttribute('status', strtoupper($item->status ?? 'MAINTENANCE'));

        // Preserve original status for created records
        if ($recordType === 'MAINTENANCE_CREATED') {
            $tx->setAttribute('status', 'MAINTENANCE');
        }

        // Dynamically remove 'status' from appends so the accessor doesn't overwrite it
        $tx->setAppends(['account_name']);

        return $tx;
    }

    public function getShiftTransactionsQuery($shift)
    {
        $endTimeLimit = $this->getShiftEndTimeLimit($shift);
        $shiftWindowStart = $this->getShiftWindowStart($shift);

        $query = DayAmountTransaction::where(function ($q) {
            $q->whereNull('adv_type')
                ->orWhere('adv_type', '!=', 'EXTRA');
        })->where(function ($q) {
            // Additional-service payments are shown from the service itself (linked by column)
            $q->whereNull('guest_additional_service_id');
        })->where(function ($q) {
            $q->whereNull('payment_type')
                ->orWhereRaw("UPPER(payment_type) NOT LIKE '%SETTLEMENT%'");
        })->where(function ($q) {
            $q->whereNull('adv_type')
                ->orWhereRaw("UPPER(adv_type) NOT LIKE '%SETTLEMENT%'");
        })->where(function ($q) {
            $q->whereNull('payment_type')
                ->orWhereRaw("UPPER(payment_type) NOT LIKE '%RESERVATION%EDIT%'");
        })->where(function ($q) {
            $q->whereNull('adv_type')
                ->orWhereRaw("UPPER(adv_type) NOT LIKE '%RESERVATION%EDIT%'");
        })->where(function ($q) {
            // Reservation (Price Approval) is an edit audit row like Reservation (Edit)
            $q->whereNull('payment_type')
                ->orWhereRaw("UPPER(payment_type) NOT LIKE '%PRICE APPROVAL%'");
        })->where(function ($q) {
            // "CHECK IN (CREDIT)" also matches '%CHECK IN%EDIT%' (cr-EDIT), so keep credit entries
            $q->whereNull('payment_type')
                ->orWhereRaw("UPPER(payment_type) NOT LIKE '%CHECK IN%EDIT%'")
                ->orWhereRaw("UPPER(payment_type) LIKE '%CREDIT%'");
        })->where(function ($q) {
            $q->whereNull('adv_type')
                ->orWhereRaw("UPPER(adv_type) NOT LIKE '%CHECK IN%EDIT%'")
                ->orWhereRaw("UPPER(adv_type) LIKE '%CREDIT%'");
        })->where(function ($q) {
            $q->whereNull('payment_type')
                ->orWhereRaw("UPPER(payment_type) NOT LIKE '%TARIFF%CHANGE%'");
        })->where(function ($q) {
            $q->whereNull('adv_type')
                ->orWhereRaw("UPPER(adv_type) NOT LIKE '%TARIFF%CHANGE%'");
        })->where(function ($q) {
            $q->whereNull('payment_type')
                ->orWhereRaw("UPPER(payment_type) NOT LIKE '%CHECK IN%TARIFF%'");
        })->where(function ($q) {
            $q->whereNull('adv_type')
                ->orWhereRaw("UPPER(adv_type) NOT LIKE '%CHECK IN%TARIFF%'");
        });

        if ($shiftWindowStart) {
            $query->where('created_at', '>=', $shiftWindowStart);
        }

        if ($endTimeLimit) {
            $query->where('created_at', '<=', $endTimeLimit);
        }

        return $query;
    }

    public function getShiftTransactionsAndServices($shift)
    {
        // 1. Get standard day amount transactions (excluding EXTRA)
        $dayTransactions = $this->getShiftTransactionsQuery($shift)->get();

        $endTimeLimit = $this->getShiftEndTimeLimit($shift);
        $shiftWindowStart = $this->getShiftWindowStart($shift);

        // Find service IDs and user names from DayAmountTransaction logged during the shift window
        $extraTransactionsQuery = DayAmountTransaction::where('adv_type', 'EXTRA');
        if ($shiftWindowStart) {
            $extraTransactionsQuery->where('created_at', '>=', $shiftWindowStart);
        }
        $extraTransactions = $extraTransactionsQuery->when($endTimeLimit, function ($q) use ($endTimeLimit) {
            $q->where('created_at', '<=', $endTimeLimit);
        })->get();

        $serviceUserNames = [];
        $serviceIds = [];
        $serviceReceipts = [];
        foreach ($extraTransactions as $tx) {
            // Linked by column (the ADS receipt number is the transaction serial, not the service id)
            if (!empty($tx->guest_additional_service_id)) {
                $srvId = (int) $tx->guest_additional_service_id;
                $serviceIds[] = $srvId;
                $serviceUserNames[$srvId] = $tx->user_name;
                $serviceReceipts[$srvId] = $tx->receipt_no;
            }
        }

        // Also include services created directly within the shift window
        $directServicesQuery = GuestAdditionalService::query();
        if ($shiftWindowStart) {
            $directServicesQuery->where('created_at', '>=', $shiftWindowStart);
        }
        $directServices = $directServicesQuery->when($endTimeLimit, function ($q) use ($endTimeLimit) {
            $q->where('created_at', '<=', $endTimeLimit);
        })->pluck('id')->toArray();

        $allServiceIds = array_values(array_unique(array_merge($serviceIds, $directServices)));
        $services = GuestAdditionalService::whereIn('id', $allServiceIds)
            ->where(function($q) {
                $q->whereNull('service_name')
                  ->orWhereRaw("UPPER(service_name) NOT LIKE '%SETTLEMENT%'");
            })
            ->get();

        // 3. Map each GuestAdditionalService record to a mock DayAmountTransaction object
        $mappedServices = $services->map(function ($service) use ($serviceUserNames, $serviceReceipts) {
            $payMode = strtoupper($service->payment_mode ?? 'CASH');

            $cash = null;
            $upi = null;
            $card = null;
            $credit = null;
            $cheque = null;
            $bank = null;
            $refund = 0.00;

            if ($service->present_paid > 0) {
                $servicePaid = number_format((float) $service->present_paid, 2, '.', '');
                if ($payMode === 'CASH') {
                    $cash = $servicePaid;
                } elseif ($payMode === 'UPI') {
                    $upi = $servicePaid;
                } elseif ($payMode === 'CARD') {
                    $card = $servicePaid;
                } elseif ($payMode === 'CREDIT') {
                    $credit = $servicePaid;
                } elseif ($payMode === 'CHEQUE') {
                    $cheque = $servicePaid;
                } elseif ($payMode === 'BANK') {
                    $bank = $servicePaid;
                }
            }

            // Resolve booking_id
            $bookingId = $service->booking_id ?? null;
            if (!$bookingId) {
                if ($service->check_in_id) {
                    $ci = \App\Models\CheckIn::find($service->check_in_id);
                    if ($ci)
                        $bookingId = $ci->booking_id;
                } elseif ($service->reservation_id) {
                    $res = \App\Models\Reservation::find($service->reservation_id);
                    if ($res)
                        $bookingId = $res->booking_id;
                }
            }

            $tx = new DayAmountTransaction();
            $tx->incrementing = false;
            $tx->exists = true;
            $tx->setAttribute('id', 'SRV-' . $service->id);
            $tx->setAttribute('reservation_id', $service->reservation_id);
            $tx->setAttribute('booking_id', $bookingId);
            $tx->setAttribute('room_number', $service->room_number);
            $tx->setAttribute('guest_name', $service->guest_name);
            $tx->setAttribute('check_in_guest_name', $service->check_in_guest_name ?? $service->guest_name);
            $tx->setAttribute('guest_phone_no', $service->guest_phone_no ?? $service->phone_number);
            $tx->setAttribute('phone_number', $service->phone_number);
            $tx->setAttribute('company_name', $service->company_name);
            $tx->setAttribute('room_type', $service->room_type);
            $tx->setAttribute('booking_type', $service->booking_type);

            $srvName = $service->service_name ?? 'Additional Service';
            $isSettled = (strtoupper($service->payment_status ?? '') === 'SETTLED')
                || ((float)($service->remaining_balance ?? 0) <= 0)
                || \App\Models\DayAmountTransaction::where(function($q) use ($service) {
                        // day_amount_transactions has no check_in_id; match by reservation/room only
                        $q->whereRaw('1 = 0');
                        if ($service->reservation_id) $q->orWhere('reservation_id', $service->reservation_id);
                        if ($service->room_number) $q->orWhere('room_number', (string)$service->room_number);
                    })
                    // only a settlement of THIS service, made after it was added (an older settled
                    // service of the same stay must not mark a new one as settled)
                    ->where(function($q) use ($srvName) {
                        $name = strtoupper(trim($srvName));
                        $q->whereRaw("UPPER(payment_type) LIKE ?", [$name . '%SETTLEMENT%'])
                          ->orWhereRaw("UPPER(adv_type) LIKE ?", [$name . '%SETTLEMENT%'])
                          ->orWhereRaw("UPPER(TRIM(payment_type)) = 'SETTLEMENT'");
                    })
                    ->where('created_at', '>=', $service->created_at)
                    ->exists();

            // Early Checkin is labelled "(Settlement)" only when it was actually settled via the ledger,
            // not when it was simply paid in full at check-in time.
            if (str_contains(strtoupper($srvName), 'EARLY CHECK')) {
                $isSettled = strtoupper($service->payment_status ?? '') === 'SETTLED';
            }

            if ($isSettled && !str_contains(strtoupper($srvName), 'SETTLEMENT')) {
                $srvName = $srvName . ' (Settlement)';
            }

            $tx->setAttribute('payment_type', $srvName);
            $tx->setAttribute('status', $srvName);
            $tx->status = $srvName;

            $tx->setAttribute('cash', $cash);
            $tx->setAttribute('upi', $upi);
            $tx->setAttribute('card', $card);
            $tx->setAttribute('credit', $credit);
            $tx->setAttribute('cheque', $cheque);
            $tx->setAttribute('refund', $refund);
            $tx->setAttribute('old_amount', $service->present_paid);
            $tx->setAttribute('old_pay_mode', $service->payment_mode);
            $tx->setAttribute('adv_type', 'EXTRA');
            $tx->setAttribute('tariff_by', $service->tariff_by);
            $tx->setAttribute('user_name', $serviceUserNames[$service->id] ?? $service->tariff_by);
            $tx->setAttribute('bank', $bank);
            $timeVal = (strlen($service->transaction_date) <= 10) ? '00:00:00' : date('H:i:s', strtotime($service->transaction_date));
            if (($timeVal === '00:00:00' || $timeVal === '00:00') && !empty($service->created_at)) {
                $timeVal = date('H:i:s', strtotime($service->created_at));
            }
            $tx->setAttribute('date', date('Y-m-d', strtotime($service->transaction_date)));
            $tx->setAttribute('time', $timeVal);
            // The service's own payment receipt (common serial); services without a payment have none
            $tx->setAttribute('receipt_no', $serviceReceipts[$service->id]
                ?? \App\Models\DayAmountTransaction::where('guest_additional_service_id', $service->id)->value('receipt_no'));
            $tx->setAttribute('created_at', $service->created_at);
            $tx->setAttribute('updated_at', $service->updated_at);

            // Custom attributes for display in columns:
            $srvCharges = (float) ($service->total_charges ?? 0);
            $srvPaid = (float) ($service->present_paid ?? 0);
            $srvRemBal = (float) ($service->remaining_balance ?? ($srvCharges - $srvPaid));
            if ($srvRemBal == 0 && $srvCharges > $srvPaid) {
                $srvRemBal = $srvCharges - $srvPaid;
            }

            if ($srvRemBal < 0) {
                $refund = number_format(abs($srvRemBal), 2, '.', '');
                $displayBalance = '0.00';
            } else {
                $displayBalance = number_format($srvRemBal, 2, '.', '');
            }

            $tx->setAttribute('refund', $refund);
            $tx->setAttribute('total_charges', $service->total_charges);
            $tx->setAttribute('present_paid', $service->present_paid);
            $tx->setAttribute('remaining_balance', $displayBalance);

            $tx->setAttribute('payment', '0.00');
            $tx->setAttribute('payment_amt', '0.00');
            $tx->setAttribute('total_gross', $service->total_charges);
            $tx->setAttribute('gross_amount', $service->total_charges);
            $tx->setAttribute('balance_amt', $displayBalance);
            $tx->setAttribute('balance', $displayBalance);

            return $tx;
        });

        // 4. Fetch any RefundReport records created during the shift window
        $refundReportsQuery = \App\Models\RefundReport::query();
        if ($shiftWindowStart) {
            $refundReportsQuery->where('created_at', '>=', $shiftWindowStart);
        }
        $refundReports = $refundReportsQuery->when($endTimeLimit, function ($q) use ($endTimeLimit) {
            $q->where('created_at', '<=', $endTimeLimit);
        })->get();

        $mappedRefunds = collect();
        foreach ($refundReports as $rf) {
            $hasTx = $dayTransactions->contains(function ($tx) use ($rf) {
                $rcp = $tx->receipt_no ?? '';
                return (str_contains($rcp, 'VOC-') && str_contains($rcp, (string) $rf->id))
                    || (strtoupper($tx->payment_type ?? '') === 'REFUND' && (float) ($tx->refund ?? 0) == (float) $rf->refund_amount && $tx->created_at == $rf->created_at);
            });

            if (!$hasTx) {
                $tx = new DayAmountTransaction();
                $tx->incrementing = false;
                $tx->exists = true;
                $tx->setAttribute('id', 'RF-' . $rf->id);
                $tx->setAttribute('reservation_id', $rf->reservation_id);
                $tx->setAttribute('booking_id', $rf->booking_id);
                $tx->setAttribute('room_number', $rf->room_number);
                $tx->setAttribute('company_name', $rf->company_name);
                $tx->setAttribute('payment_type', 'REFUND');
                $tx->setAttribute('adv_type', 'REFUND');
                $tx->setAttribute('refund', $rf->refund_amount);
                $tx->setAttribute('old_amount', $rf->refund_amount);
                $tx->setAttribute('old_pay_mode', strtoupper($rf->pay_mode ?? 'CASH'));
                $tx->setAttribute('pay_mode', strtoupper($rf->pay_mode ?? 'CASH'));
                $tx->setAttribute('bank', $rf->pay_mode);
                $tx->setAttribute('user_name', $rf->pay_by);
                $tx->setAttribute('tariff_by', $rf->pay_by);
                $tx->setAttribute('date', $rf->date);
                $tx->setAttribute('time', $rf->time);
                $tx->setAttribute('receipt_no', 'VOC-' . str_pad($rf->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($rf->pay_mode ?? 'CASH') . ' ' . (float) $rf->refund_amount . '/-');
                $tx->setAttribute('created_at', $rf->created_at);
                $tx->setAttribute('updated_at', $rf->updated_at);
                $mappedRefunds->push($tx);
            }
        }

        // 5. Stock sales (water bottles etc.) made during the shift window
        $mappedSales = $this->mapStockSales($shiftWindowStart, $endTimeLimit);

        // Merge standard transactions, mapped services, mapped refunds and stock sales
        return $dayTransactions->concat($mappedServices)->concat($mappedRefunds)->concat($mappedSales);
    }

    /**
     * Stock sales created between $from and $to as mock DayAmountTransaction rows ("STK-<id>"):
     * status "Stock Sale", gross = payment = sale amount, money in its pay mode column.
     */
    public function mapStockSales($from, $to)
    {
        return \App\Models\StockSale::query()
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->orderBy('created_at')
            ->get()
            ->map(fn ($s) => self::stockSaleTx($s));
    }

    /** Total amount of the beverages (stock sale "STK-" rows) in a shift, whatever the pay mode. */
    private function beveragesTotal($transactions): float
    {
        return round((float) collect($transactions)
            ->filter(fn ($t) => str_starts_with((string) ($t->id ?? ''), 'STK-'))
            ->sum(fn ($t) => (float) ($t->gross_amount ?? 0)), 2);
    }

    public static function stockSaleTx($s): DayAmountTransaction
    {
        $mode = strtoupper(trim((string) ($s->pay_mode ?? ''))) ?: 'CASH';
        $amt = number_format((float) $s->amount, 2, '.', '');
        $col = ['CASH' => 'cash', 'UPI' => 'upi', 'CARD' => 'card', 'BANK' => 'bank', 'CHEQUE' => 'cheque', 'CREDIT' => 'credit'][$mode] ?? null;

        $tx = new DayAmountTransaction();
        $tx->incrementing = false;
        $tx->exists = true;
        $label = $s->reportLabel(); // "Pending Beverages (...)" once moved to Pending
        $stay = $s->stayInfo();
        foreach ([
            'id' => 'STK-' . $s->id,
            'booking_id' => $stay['booking_id'] ?: null,
            'room_number' => $s->room_number,
            'guest_name' => $s->guest_name,
            'company_name' => $stay['company_name'] ?: null,
            'guest_phone_no' => $stay['phone'] ?: null,
            'payment_type' => $label,
            'status' => $label,
            'adv_type' => 'STOCK SALE',
            'cash' => '0.00', 'upi' => '0.00', 'card' => '0.00', 'bank' => '0.00', 'cheque' => '0.00', 'credit' => '0.00',
            'refund' => '0.00',
            'old_amount' => $amt,
            'old_pay_mode' => $mode,
            'pay_mode' => $mode,
            'total_gross' => $amt,
            'gross_amount' => $amt,
            // the sale amount is shown in the Advance column (not Payment)
            'payment' => '0.00',
            'payment_amt' => '0.00',
            'advance' => $col && $col !== 'credit' ? $amt : '0.00',
            'advance_amt' => $col && $col !== 'credit' ? $amt : '0.00',
            'single_advance' => $col && $col !== 'credit' ? $amt : '0.00',
            // PENDING: not paid yet, the amount is still to be collected
            'balance' => $mode === 'PENDING' ? $amt : '0.00',
            'balance_amt' => $mode === 'PENDING' ? $amt : '0.00',
            'no_of_days' => null,
            'user_name' => $s->user_name,
            'tariff_by' => $s->user_name,
            'date' => $s->sale_date ? $s->sale_date->format('Y-m-d') : null,
            'time' => $s->created_at ? $s->created_at->format('H:i:s') : null,
            'receipt_no' => null,
            'created_at' => $s->created_at,
            'updated_at' => $s->updated_at,
        ] as $k => $v) {
            $tx->setAttribute($k, $v);
        }
        if ($col) {
            $tx->setAttribute($col, $amt);
        }

        return $tx;
    }

    private function calculateExpectedRefund($unifiedTransactions, $dayAmountTransactions = null)
    {
        return (float) $unifiedTransactions->sum(function ($t) {
            $pType = strtoupper(trim((string) ($t->payment_type ?? '')));
            $aType = strtoupper(trim((string) ($t->adv_type ?? '')));
            $refAmt = (float) ($t->refund ?? $t->refund_amt ?? 0);
            if ($refAmt > 0) {
                return $refAmt;
            }
            if ($pType === 'REFUND' || $aType === 'REFUND') {
                return (float) ($t->old_amount ?? $t->cash ?? $t->upi ?? $t->card ?? $t->bank ?? 0);
            }
            return 0;
        });
    }

    private function calculateExpectedBalance($unifiedTransactions, $shift = null)
    {
        return (float) $unifiedTransactions->sum(function ($tx) {
            $pType = strtoupper(trim((string) (is_array($tx) ? ($tx['payment_type'] ?? '') : ($tx->payment_type ?? ''))));
            $aType = strtoupper(trim((string) (is_array($tx) ? ($tx['adv_type'] ?? '') : ($tx->adv_type ?? ''))));
            $recType = strtoupper(trim((string) (is_array($tx) ? ($tx['record_type'] ?? '') : ($tx->record_type ?? ''))));

            if ($recType === 'CHECKED_OUT' || $pType === 'REFUND' || $aType === 'REFUND' || ((float) (is_array($tx) ? ($tx['refund'] ?? 0) : ($tx->refund ?? 0))) > 0) {
                return 0;
            }

            if (is_array($tx)) {
                $balAmt = $tx['balance_amt'] ?? $tx['balance'] ?? 0;
            } else {
                $rawAttrs = $tx->getAttributes();
                $balAmt = $rawAttrs['balance_amt'] ?? $rawAttrs['balance'] ?? $tx->getAttribute('balance_amt') ?? $tx->getAttribute('balance') ?? 0;
            }

            $bal = (float) $balAmt;
            return $bal > 0 ? $bal : 0;
        });
    }

    /**
     * Delete a specific transaction or activity record from User Shift History.
     */
    public function deleteShiftRecord(Request $request)
    {
        $uniqueKey = $request->input('unique_key');
        $recordType = strtoupper(trim((string) $request->input('record_type')));
        $recordId = $request->input('record_id') ?: $request->input('id');

        if (!$uniqueKey && (!$recordType || !$recordId)) {
            return response()->json([
                'success' => false,
                'message' => 'Either unique_key or record_type + record_id is required.'
            ], 422);
        }

        $deleted = false;
        $deletedType = '';
        $targetId = null;

        // Reservation (Delete) row from the User Date Wise report: remove the already-deleted reservation
        // record. Only reservations whose status is Deleted can be removed, never a live booking.
        if ($uniqueKey && preg_match('/^RES_(\d+)$/', $uniqueKey, $rm)) {
            $reservation = \App\Models\Reservation::find((int) $rm[1]);
            if (!$reservation) {
                return response()->json(['success' => false, 'message' => 'Reservation not found.'], 404);
            }
            if (!in_array(strtoupper(trim((string) $reservation->status)), ['DELETED', 'DELETE', 'RESERVATION DELETE'])) {
                return response()->json(['success' => false, 'message' => 'Only deleted reservations can be removed from the report.'], 422);
            }
            $reservation->delete();
            return response()->json([
                'success' => true,
                'message' => "Reservation (Delete) record {$reservation->booking_id} removed.",
                'unique_key' => $uniqueKey,
                'record_type' => 'Reservation',
                'record_id' => $reservation->id,
            ]);
        }

        // Parse unique_key if record_type/record_id not directly supplied
        if ($uniqueKey) {
            if (str_starts_with($uniqueKey, 'DAY_TX_')) {
                $recordType = 'DAY_AMOUNT_TRANSACTION';
                $recordId = (int) str_replace('DAY_TX_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'CHK_IN_UPD_')) {
                $recordType = 'CHECK_IN';
                $recordId = (int) str_replace('CHK_IN_UPD_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'CHK_IN_')) {
                $recordType = 'CHECK_IN';
                $recordId = (int) str_replace('CHK_IN_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'CHK_OUT_')) {
                $recordType = 'CHECK_IN';
                $recordId = (int) str_replace('CHK_OUT_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'ROOM_SHIFT_')) {
                $recordType = 'ROOM_SHIFT';
                $recordId = (int) str_replace('ROOM_SHIFT_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'SF-')) {
                $recordType = 'ROOM_SHIFT';
                $recordId = (int) str_replace('SF-', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'MNT-')) {
                $recordType = 'MAINTENANCE';
                $parts = explode('-', $uniqueKey);
                $recordId = (int) ($parts[1] ?? 0);
            } elseif (str_starts_with($uniqueKey, 'SRV-')) {
                $recordType = 'GUEST_ADDITIONAL_SERVICE';
                $recordId = (int) str_replace('SRV-', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'PA_')) {
                $recordType = 'PENDING_AMOUNT';
                $recordId = (int) str_replace('PA_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'VOC-') || str_starts_with($uniqueKey, 'RF-')) {
                $recordType = 'REFUND';
                $clean = str_replace(['VOC-', 'RF-'], '', $uniqueKey);
                $parts = explode('-', $clean);
                $recordId = (int) ($parts[0] ?? 0);
            } elseif (str_starts_with($uniqueKey, 'ADV_')) {
                $recordType = 'ADVANCE';
                $recordId = (int) str_replace('ADV_', '', $uniqueKey);
            }
        }

        // Perform deletion based on model type
        switch ($recordType) {
            case 'DAY_AMOUNT_TRANSACTION':
            case 'DAY_TX':
                $record = \App\Models\DayAmountTransaction::find($recordId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                    $deletedType = 'DayAmountTransaction';
                    $targetId = $recordId;
                }
                break;

            case 'CHECK_IN':
            case 'CHECKIN':
            case 'CHECK_IN_CREATED':
            case 'CHECK_IN_UPDATED':
            case 'CHECKED_OUT':
            case 'CHECK_OUT':
                $record = \App\Models\CheckIn::find($recordId);
                if ($record) {
                    // A guest still in the room must not be deleted from the report: it removes only the
                    // check_ins row and leaves the reservation "Checked-In" and the room "CHECK IN", so the
                    // dashboard shows an occupied room with no check-in details or amounts.
                    $st = strtoupper(preg_replace('/[\s_-]+/', '', (string) $record->status));
                    if (str_contains($st, 'CHECKEDIN') || $st === 'CHECKIN') {
                        return response()->json([
                            'success' => false,
                            'message' => "Room {$record->room_number} is still checked-in. Use Remove Chk In or Check Out from the dashboard instead.",
                        ], 422);
                    }
                    $record->delete();
                    $deleted = true;
                    $deletedType = 'CheckIn';
                    $targetId = $recordId;
                }
                break;

            case 'ROOM_SHIFT':
            case 'MISTAKE_SHIFT':
                $record = \App\Models\RoomShift::find($recordId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                    $deletedType = 'RoomShift';
                    $targetId = $recordId;
                }
                break;

            case 'MAINTENANCE':
            case 'MAINTENANCE_CREATED':
            case 'MAINTENANCE_UPDATED':
            case 'MAINTENANCE_CLEARED':
                $record = \App\Models\Maintenance::find($recordId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                    $deletedType = 'Maintenance';
                    $targetId = $recordId;
                }
                break;

            case 'GUEST_ADDITIONAL_SERVICE':
            case 'SERVICE':
                $record = \App\Models\GuestAdditionalService::find($recordId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                    $deletedType = 'GuestAdditionalService';
                    $targetId = $recordId;
                }
                break;

            case 'PENDING_AMOUNT':
                $record = \App\Models\PendingAmount::find($recordId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                    $deletedType = 'PendingAmount';
                    $targetId = $recordId;
                }
                break;

            case 'REFUND':
            case 'REFUND_REPORT':
                $record = \App\Models\RefundReport::find($recordId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                    $deletedType = 'RefundReport';
                    $targetId = $recordId;
                }
                break;

            case 'ADVANCE':
                $record = \App\Models\Advance::find($recordId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                    $deletedType = 'Advance';
                    $targetId = $recordId;
                }
                break;

            default:
                $record = \App\Models\DayAmountTransaction::find($recordId);
                if ($record) {
                    $record->delete();
                    $deleted = true;
                    $deletedType = 'DayAmountTransaction';
                    $targetId = $recordId;
                }
                // No fallback to CheckIn: an unknown/missing transaction id must never delete a check-in
                // that happens to share the same number.
                break;
        }

        if ($deleted) {
            return response()->json([
                'success' => true,
                'message' => "Record {$uniqueKey} (Model: {$deletedType}, ID: {$targetId}) deleted successfully.",
                'unique_key' => $uniqueKey,
                'record_type' => $deletedType,
                'record_id' => $targetId
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => "Record not found or already deleted for key '{$uniqueKey}' (ID: {$recordId})."
        ], 404);
    }

    /**
     * Update a specific transaction or activity record in User Shift History.
     * Allows updating guest_name, room_number, company_name, user_name / tariff_by,
     * transaction_time / created_at, amounts, and pay_mode.
     * If user_name or transaction_time is changed, the record dynamically moves to that user's shift.
     */
    public function updateShiftRecord(Request $request)
    {
        $uniqueKey = $request->input('unique_key');
        $recordType = strtoupper(trim((string) $request->input('record_type')));
        $recordId = $request->input('record_id') ?: $request->input('id');

        if (!$uniqueKey && (!$recordType || !$recordId)) {
            return response()->json([
                'success' => false,
                'message' => 'Either unique_key or record_type + record_id is required.'
            ], 422);
        }

        // Parse unique_key if record_type/record_id not directly supplied
        if ($uniqueKey) {
            // Service / mapped-refund rows arrive as "DAY_TX_SRV-8" / "DAY_TX_RF-3" (frontend fallback key)
            if (str_starts_with($uniqueKey, 'DAY_TX_SRV-')) {
                $recordType = 'GUEST_ADDITIONAL_SERVICE';
                $recordId = (int) str_replace('DAY_TX_SRV-', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'DAY_TX_RF-')) {
                $recordType = 'REFUND';
                $recordId = (int) str_replace('DAY_TX_RF-', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'DAY_TX_')) {
                $recordType = 'DAY_AMOUNT_TRANSACTION';
                $recordId = (int) str_replace('DAY_TX_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'CHK_OUT_')) {
                // Check Out row: its time is check_ins.updated_at, not created_at
                $recordType = 'CHECK_OUT';
                $recordId = (int) str_replace('CHK_OUT_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'RES_NOSHOW_')) {
                $recordType = 'NO_SHOW';
                $recordId = (int) str_replace('RES_NOSHOW_', '', $uniqueKey);
            } elseif (preg_match('/^RES_(\d+)$/', $uniqueKey, $rm)) {
                // Reservation row (User Date Wise report)
                $recordType = 'RESERVATION';
                $recordId = (int) $rm[1];
            } elseif (str_starts_with($uniqueKey, 'CHK_IN_UPD_')) {
                // "updated check-in" row (e.g. Check In (Credit) without its own transaction): its time is updated_at
                $recordType = 'CHECK_IN_UPDATED_ROW';
                $recordId = (int) str_replace('CHK_IN_UPD_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'CHK_IN_')) {
                $recordType = 'CHECK_IN';
                $recordId = (int) str_replace('CHK_IN_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'ROOM_SHIFT_') || str_starts_with($uniqueKey, 'SF-')) {
                $recordType = 'ROOM_SHIFT';
                $clean = str_replace(['ROOM_SHIFT_', 'SF-'], '', $uniqueKey);
                $recordId = (int) $clean;
            } elseif (str_starts_with($uniqueKey, 'MNT-')) {
                $recordType = 'MAINTENANCE';
                $parts = explode('-', $uniqueKey);
                $recordId = (int) ($parts[1] ?? 0);
            } elseif (str_starts_with($uniqueKey, 'SRV-')) {
                $recordType = 'GUEST_ADDITIONAL_SERVICE';
                $recordId = (int) str_replace('SRV-', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'PA_')) {
                $recordType = 'PENDING_AMOUNT';
                $recordId = (int) str_replace('PA_', '', $uniqueKey);
            } elseif (str_starts_with($uniqueKey, 'VOC-') || str_starts_with($uniqueKey, 'RF-')) {
                $recordType = 'REFUND';
                $clean = str_replace(['VOC-', 'RF-'], '', $uniqueKey);
                $parts = explode('-', $clean);
                $recordId = (int) ($parts[0] ?? 0);
            } elseif (str_starts_with($uniqueKey, 'ADV_')) {
                $recordType = 'ADVANCE';
                $recordId = (int) str_replace('ADV_', '', $uniqueKey);
            }
        }

        // Inputs for update
        $guestName = $request->input('guest_name') ?: $request->input('check_in_guest_name');
        $roomNumber = $request->input('room_number') ?: $request->input('room_no');
        $companyName = $request->input('company_name');
        $userName = $request->input('user_name') ?: $request->input('tariff_by');
        $transactionTime = $request->input('transaction_time') ?: $request->input('created_at'); // e.g. "2026-09-06 21:15:00"
        $amount = $request->input('amount') ?: $request->input('gross_amount') ?: $request->input('old_amount');
        $payMode = $request->input('pay_mode') ?: $request->input('old_pay_mode');

        $updated = false;
        $updatedModel = '';

        // Formatted timestamp
        $carbonTime = null;
        if ($transactionTime) {
            try {
                $carbonTime = \Carbon\Carbon::parse($transactionTime);
            } catch (\Exception $e) {
                // Ignore parse errors if invalid date passed
            }
        }
        // A future time (e.g. 30-10 picked instead of 30-09) moves the record into the open shift
        if ($carbonTime && $carbonTime->gt(now()->addMinutes(5))) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction time cannot be in the future (' . $carbonTime->format('d-m-Y h:i A') . ').',
            ], 422);
        }

        switch ($recordType) {
            case 'DAY_AMOUNT_TRANSACTION':
            case 'DAY_TX':
                $record = \App\Models\DayAmountTransaction::find($recordId);
                if ($record) {
                    $originalCreatedAt = $record->created_at ? \Carbon\Carbon::parse($record->created_at) : null;
                    $originalAmount = (float) $record->old_amount;
                    if ($guestName !== null) {
                        $record->guest_name = $guestName;
                        $record->check_in_guest_name = $guestName;
                    }
                    if ($roomNumber !== null) {
                        $record->room_number = (string) $roomNumber;
                    }
                    if ($companyName !== null) {
                        $record->company_name = $companyName;
                    }
                    if ($userName !== null) {
                        $record->user_name = $userName;
                        $record->tariff_by = $userName;
                    }
                    if ($amount !== null) {
                        $record->old_amount = (float) $amount;
                        if (strtoupper((string)$record->payment_type) === 'CHECK IN (CREDIT)' || strtoupper((string)$record->adv_type) === 'CHECK IN (CREDIT)') {
                            $record->credit = (float) $amount;
                        }
                    }
                    if ($payMode !== null) {
                        $record->old_pay_mode = strtoupper($payMode);
                    }
                    if ($carbonTime) {
                        $record->created_at = $carbonTime;
                        $record->date = $carbonTime->format('Y-m-d');
                        $record->time = $carbonTime->format('H:i:s');
                        $record->receipt_date = $carbonTime->format('Y-m-d');

                        // Move only the Advance row that belongs to THIS transaction (same reservation, same
                        // amount, created together), not every advance of the reservation.
                        if ($record->reservation_id && $originalCreatedAt) {
                            $linkedAdvance = \App\Models\Advance::where('reservation_id', $record->reservation_id)
                                ->where('advance_amount', $originalAmount)
                                ->whereBetween('created_at', [(clone $originalCreatedAt)->subSeconds(60), (clone $originalCreatedAt)->addSeconds(60)])
                                ->orderByRaw('ABS(TIMESTAMPDIFF(SECOND, created_at, ?))', [$originalCreatedAt])
                                ->first();
                            if ($linkedAdvance) {
                                $linkedAdvance->update([
                                    'created_at' => $carbonTime,
                                    'date' => $carbonTime->format('Y-m-d'),
                                    'time' => $carbonTime->format('H:i:s')
                                ]);
                            }
                        }
                    }
                    $record->save();

                    // Refund transaction: keep its Refund Report entry (VOC-000N) in sync
                    if (strtoupper((string) $record->payment_type) === 'REFUND'
                        && preg_match('/^VOC-(\d+)/i', (string) $record->receipt_no, $vm)) {
                        $refundRow = \App\Models\RefundReport::find((int) $vm[1]);
                        if ($refundRow) {
                            if ($userName !== null) {
                                $refundRow->pay_by = $userName;
                            }
                            if ($carbonTime) {
                                $refundRow->created_at = $carbonTime;
                                $refundRow->date = $carbonTime->format('Y-m-d');
                                $refundRow->time = $carbonTime->format('H:i:s');
                            }
                            $refundRow->save();
                        }
                    }

                    // Checkout transaction (Check Out / Late Checkout / Early): the report's Check Out row comes
                    // from the check-in's updated_at, so move that too or the visible row keeps the old time
                    if ($carbonTime && $this->isCheckoutTxType($record) && $record->reservation_id) {
                        $ciForCko = \App\Models\CheckIn::where('reservation_id', $record->reservation_id)
                            ->when($record->room_number, fn ($q) => $q->where('room_number', (string) $record->room_number))
                            ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-OUT', 'CHECKED_OUT'])
                            ->latest('id')->first();
                        if ($ciForCko) {
                            $ciForCko->updated_at = $carbonTime;
                            $ciForCko->timestamps = false;
                            $ciForCko->save();
                        }
                    }

                    $updated = true;
                    $updatedModel = 'DayAmountTransaction';
                }
                break;

            case 'CHECKED_OUT':
            case 'CHECK_OUT':
                // Check Out row: move only the checkout time (updated_at); the Check In row keeps created_at
                $record = \App\Models\CheckIn::find($recordId);
                if ($record) {
                    if ($userName !== null) {
                        $record->tariff_by = $userName;
                    }
                    if ($carbonTime) {
                        $record->updated_at = $carbonTime;
                    }
                    $record->timestamps = false;
                    $record->save();

                    // Keep the checkout payment transaction (shown in Day Amount / shift) at the same time & user
                    if ($record->reservation_id) {
                        $ckoTx = \App\Models\DayAmountTransaction::where('reservation_id', $record->reservation_id)
                            ->where('room_number', (string) $record->room_number)
                            ->get()
                            ->filter(fn ($t) => $this->isCheckoutTxType($t))
                            ->sortByDesc('id')->first();
                        if ($ckoTx) {
                            if ($userName !== null) {
                                $ckoTx->user_name = $userName;
                                $ckoTx->tariff_by = $userName;
                            }
                            if ($carbonTime) {
                                $ckoTx->created_at = $carbonTime;
                                $ckoTx->date = $carbonTime->format('Y-m-d');
                                $ckoTx->time = $carbonTime->format('H:i:s');
                                $ckoTx->receipt_date = $carbonTime->format('Y-m-d');
                            }
                            $ckoTx->save();
                        }
                    }

                    $updated = true;
                    $updatedModel = 'CheckIn (Check Out)';
                }
                break;

            case 'CHECK_IN_UPDATED_ROW':
                $record = \App\Models\CheckIn::find($recordId);
                if ($record) {
                    if ($userName !== null) {
                        $record->tariff_by = $userName;
                    }
                    if ($carbonTime) {
                        $record->updated_at = $carbonTime;
                    }
                    $record->timestamps = false;
                    $record->save();
                    $updated = true;
                    $updatedModel = 'CheckIn (Updated)';
                }
                break;

            case 'RESERVATION':
                // A plain reservation row shows created_at; cancel/delete/edit/refund rows show updated_at
                $record = \App\Models\Reservation::find($recordId);
                if ($record) {
                    if ($userName !== null) {
                        $record->tariff_by = $userName;
                    }
                    if ($carbonTime) {
                        $st = strtoupper(trim((string) $record->status));
                        $usesUpdatedAt = in_array($st, ['DELETED', 'DELETE', 'RESERVATION DELETE', 'CANCELLED', 'CANCEL', 'RESERVATION CANCELLED', 'REFUND', 'RESERVATION REFUND', 'EDITED', 'RESERVATION EDIT', 'RESERVATION (EDIT)', 'RESERVATION_EDIT']);
                        if ($usesUpdatedAt) {
                            $record->updated_at = $carbonTime;
                        } else {
                            $record->created_at = $carbonTime;
                        }
                    }
                    $record->timestamps = false;
                    $record->save();
                    $updated = true;
                    $updatedModel = 'Reservation';
                }
                break;

            case 'NO_SHOW':
                // Booking (No Show) row: its user / time are no_show_by / no_show_at (the booking's own
                // user and time stay unchanged)
                $record = \App\Models\Reservation::find($recordId);
                if ($record) {
                    if ($userName !== null) {
                        $record->no_show_by = $userName;
                    }
                    if ($carbonTime) {
                        $record->no_show_at = $carbonTime;
                        $record->updated_at = $carbonTime;
                    }
                    $record->timestamps = false;
                    $record->save();
                    $updated = true;
                    $updatedModel = 'Reservation (No Show)';
                }
                break;

            case 'GUEST_ADDITIONAL_SERVICE':
            case 'SERVICE':
                $record = \App\Models\GuestAdditionalService::find($recordId);
                if ($record) {
                    if ($userName !== null) {
                        $record->tariff_by = $userName;
                    }
                    if ($carbonTime) {
                        $record->created_at = $carbonTime;
                    }
                    $record->timestamps = false;
                    $record->save();
                    // The shift row takes its user from the service's EXTRA transaction (linked by column)
                    $adsTx = \App\Models\DayAmountTransaction::where('adv_type', 'EXTRA')
                        ->where('guest_additional_service_id', $record->id)
                        ->first();
                    if ($adsTx) {
                        if ($userName !== null) {
                            $adsTx->user_name = $userName;
                            $adsTx->tariff_by = $userName;
                        }
                        if ($carbonTime) {
                            $adsTx->created_at = $carbonTime;
                            $adsTx->date = $carbonTime->format('Y-m-d');
                            $adsTx->time = $carbonTime->format('H:i:s');
                        }
                        $adsTx->save();
                    }
                    $updated = true;
                    $updatedModel = 'GuestAdditionalService';
                }
                break;

            case 'REFUND':
            case 'REFUND_REPORT':
                $record = \App\Models\RefundReport::find($recordId);
                if ($record) {
                    if ($userName !== null) {
                        $record->pay_by = $userName;
                    }
                    if ($carbonTime) {
                        $record->created_at = $carbonTime;
                        $record->date = $carbonTime->format('Y-m-d');
                        $record->time = $carbonTime->format('H:i:s');
                    }
                    $record->save();
                    $updated = true;
                    $updatedModel = 'RefundReport';
                }
                break;

            case 'ADVANCE':
                $record = \App\Models\Advance::find($recordId);
                if ($record) {
                    if ($userName !== null) {
                        $record->user_name = $userName;
                    }
                    if ($carbonTime) {
                        $record->created_at = $carbonTime;
                        $record->date = $carbonTime->format('Y-m-d');
                        $record->time = $carbonTime->format('H:i:s');
                    }
                    $record->save();
                    $updated = true;
                    $updatedModel = 'Advance';
                }
                break;

            case 'CHECK_IN':
            case 'CHECKIN':
            case 'CHECK_IN_CREATED':
            case 'CHECK_IN_UPDATED':
                $record = \App\Models\CheckIn::find($recordId);
                if ($record) {
                    if ($guestName !== null) {
                        $record->check_in_guest_name = $guestName;
                        $record->booking_guest_name = $guestName;
                    }
                    if ($roomNumber !== null) {
                        $record->room_number = (string) $roomNumber;
                    }
                    if ($companyName !== null) {
                        $record->company_name = $companyName;
                    }
                    if ($userName !== null) {
                        $record->tariff_by = $userName;
                    }
                    if ($amount !== null) {
                        $record->total_gross = (float) $amount;
                        if ($record->is_credit) {
                            $record->credit = (float) $amount;
                        }
                    }
                    if ($payMode !== null) {
                        $record->pay_mode = strtoupper($payMode);
                    }
                    if ($carbonTime) {
                        $record->created_at = $carbonTime;
                    }
                    // Keep updated_at untouched: it is the checkout time of a checked-out stay (Check Out row),
                    // so editing the Check In time must not move the Check Out record.
                    $record->timestamps = false;
                    $record->save();
                    $updated = true;
                    $updatedModel = 'CheckIn';
                }
                break;

            case 'ROOM_SHIFT':
            case 'MISTAKE_SHIFT':
                $record = \App\Models\RoomShift::find($recordId);
                if ($record) {
                    if ($guestName !== null) {
                        $record->guest_name = $guestName;
                    }
                    if ($roomNumber !== null) {
                        $record->new_room_number = (string) $roomNumber;
                    }
                    if ($userName !== null) {
                        $record->user_name = $userName;
                    }
                    if ($carbonTime) {
                        $record->created_at = $carbonTime;
                    }
                    $record->save();
                    $updated = true;
                    $updatedModel = 'RoomShift';
                }
                break;

            case 'MAINTENANCE':
            case 'MAINTENANCE_CREATED':
            case 'MAINTENANCE_UPDATED':
            case 'MAINTENANCE_CLEARED':
                $record = \App\Models\Maintenance::find($recordId);
                if ($record) {
                    if ($guestName !== null) {
                        $record->remark = $guestName;
                    }
                    if ($roomNumber !== null) {
                        $record->room_number = (string) $roomNumber;
                    }
                    if ($userName !== null) {
                        $record->user_name = $userName;
                    }
                    if ($carbonTime) {
                        $record->created_at = $carbonTime;
                    }
                    $record->save();
                    $updated = true;
                    $updatedModel = 'Maintenance';
                }
                break;

            case 'PENDING_AMOUNT':
                $record = \App\Models\PendingAmount::find($recordId);
                if ($record) {
                    if ($guestName !== null) {
                        $record->guest_name = $guestName;
                    }
                    if ($roomNumber !== null) {
                        $record->room_number = (string) $roomNumber;
                    }
                    if ($userName !== null) {
                        $record->user_name = $userName;
                    }
                    if ($amount !== null) {
                        $record->amount = (float) $amount;
                    }
                    if ($carbonTime) {
                        $record->created_at = $carbonTime;
                    }
                    $record->save();
                    $updated = true;
                    $updatedModel = 'PendingAmount';
                }
                break;

            default:
                // Unknown record types must not fall through to "a transaction with the same id" (wrong record)
                if ($recordType !== '' && !in_array($recordType, ['DAY_TX', 'DAY_AMOUNT_TRANSACTION'])) {
                    break;
                }
                $record = \App\Models\DayAmountTransaction::find($recordId);
                if ($record) {
                    if ($guestName !== null) { $record->guest_name = $guestName; }
                    if ($roomNumber !== null) { $record->room_number = (string) $roomNumber; }
                    if ($userName !== null) { $record->user_name = $userName; $record->tariff_by = $userName; }
                    if ($carbonTime) { $record->created_at = $carbonTime; }
                    $record->save();
                    $updated = true;
                    $updatedModel = 'DayAmountTransaction';
                }
                break;
        }

        if ($updated) {
            return response()->json([
                'success' => true,
                'message' => "Record {$uniqueKey} updated successfully. Reassigned to User '{$userName}' and Time '{$transactionTime}'.",
                'unique_key' => $uniqueKey,
                'record_type' => $updatedModel,
                'record_id' => $recordId
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => "Record not found for key '{$uniqueKey}' (ID: {$recordId})."
        ], 404);
    }

    /**
     * Checkout payment transaction (Check Out, Checkout Pay, Late Checkout, Check Out (Early)),
     * excluding audit rows like "CH-OUT (TIME UPDATE)" and "ROLLBACK CHECKOUT".
     */
    private function isCheckoutTxType($tx): bool
    {
        $t = strtoupper(trim((string) ($tx->payment_type ?? '')) . ' ' . trim((string) ($tx->adv_type ?? '')));
        if (str_contains($t, 'TIME UPDATE') || str_contains($t, 'ROLLBACK') || str_contains($t, 'ROLL BACK')) {
            return false;
        }
        return str_contains($t, 'CHECKOUT') || str_contains($t, 'CHECK OUT') || str_contains($t, 'CHECK-OUT');
    }

    /**
     * Day Use / hourly stays (3 / 6 Hours) are booked as 1 night, so their checkout is not "Early" / "Late":
     * label it with the stay type, e.g. "Check Out (6 Hours)" (same rule as User Date Wise). Multiple-day
     * stays keep Early / Late. check_ins keeps that type in room_type (the columns are swapped).
     */
    private array $stayTypeCache = [];

    private function applyStayTypeCheckoutLabel(array &$arr): void
    {
        $label = strtoupper(trim((string) ($arr['status'] ?? '')));
        if (!str_starts_with(str_replace('-', ' ', $label), 'CHECK OUT') && !str_starts_with($label, 'CHECKOUT')) {
            return;
        }
        if (str_contains($label, 'TIME UPDATE') || str_contains($label, 'ROLL')) {
            return;
        }

        $resId = $arr['reservation_id'] ?? null;
        $room = (string) ($arr['room_number'] ?? '');
        $booking = (string) ($arr['booking_id'] ?? '');
        $key = $resId . '|' . $room . '|' . $booking;
        if (!array_key_exists($key, $this->stayTypeCache)) {
            $ci = \App\Models\CheckIn::query()
                ->when($resId, fn ($q) => $q->where('reservation_id', $resId), fn ($q) => $q->where('booking_id', $booking))
                ->when($room !== '', fn ($q) => $q->where('room_number', $room))
                ->latest('id')->first(['room_type', 'booking_type']);
            $type = '';
            foreach ([$ci->room_type ?? '', $ci->booking_type ?? ''] as $val) {
                $u = strtoupper(trim((string) $val));
                if (str_contains($u, 'HOUR') || str_contains($u, 'DAY USE') || str_contains($u, 'DAYUSE')) {
                    $type = ucwords(strtolower(str_replace('DAYUSE', 'DAY USE', $u)));
                    break;
                }
            }
            $this->stayTypeCache[$key] = $type;
        }

        if ($this->stayTypeCache[$key] !== '') {
            $arr['status'] = 'Check Out (' . $this->stayTypeCache[$key] . ')';
            $arr['payment_type'] = $arr['status'];
        } elseif (str_contains($label, '(EARLY)')) {
            // Left before the booked check-out date (same label as User Date Wise)
            $arr['status'] = 'Check Out (Early Date)';
            $arr['payment_type'] = $arr['status'];
        }
    }

    /**
     * The live (not checked-out) stay a Pending Amount record belongs to: by booking first (the room saved on the
     * record goes stale when the guest is shifted), a multi-room booking picking its room by the saved number;
     * by room when the record has no booking.
     */
    private function liveCheckInForPending($pa)
    {
        $closed = ['CHECKED-OUT', 'CHECKED_OUT', 'CANCELLED'];
        if (!empty($pa->booking_id)) {
            $cands = \App\Models\CheckIn::where('booking_id', $pa->booking_id)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), $closed)
                ->orderByDesc('id')->get();
            if ($cands->isNotEmpty()) {
                return $cands->count() === 1 ? $cands->first()
                    : ($cands->firstWhere('room_number', (string) $pa->room_number) ?? $cands->first());
            }
            // The booking's stay is checked out: nothing is owed on it. Falling back to the room would pick the
            // next guest in that room and show their balance under this guest's name.
            return null;
        }
        if (!empty($pa->room_number)) {
            return \App\Models\CheckIn::where('room_number', $pa->room_number)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), $closed)
                ->latest('id')->first();
        }
        return null;
    }

    /**
     * Several rooms booked with one advance: a Check In row shows its own room's share, the Reservation Advance row
     * the whole booking's gross and the full amount received. Display only.
     */
    private function splitBookingAdvance($rows)
    {
        return $rows->map(function ($arr) {
            if (($arr['record_type'] ?? '') === 'CHECK_IN_CREATED' && (float) ($arr['payment'] ?? 0) > 0) {
                $paid = \App\Models\CheckIn::find($arr['id'])?->sharedBookingPaid();
                if ($paid !== null) {
                    $arr['payment'] = $arr['payment_amt'] = $arr['old_amount'] = number_format($paid, 2, '.', '');
                }
            } elseif (in_array(strtoupper((string) ($arr['payment_type'] ?? '')), ['RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE'])
                && !empty($arr['reservation_id'])) {
                $gross = \App\Models\Reservation::find($arr['reservation_id'])?->bookingGross() ?? 0;
                if ($gross > 0) {
                    $arr['total_gross'] = $arr['gross_amount'] = number_format($gross, 2, '.', '');
                }
            } elseif (strtoupper((string) ($arr['payment_type'] ?? '')) === 'ROOM ADVANCE') {
                // Payment column: paid for the room so far; the Advance column keeps this payment
                $arr['paid_so_far'] = DayAmountTransaction::roomPaidSoFar($arr['id']);
            }
            return $arr;
        })->values();
    }

    /**
     * Room Shift / Mistake Shift rows show the stay's gross and paid amount. Balance, cash, upi... stay 0: they are
     * already on the stay's own rows, so the shift totals do not count them twice.
     */
    private function fillRoomShiftMoney(array &$arr): void
    {
        if (!in_array($arr['record_type'] ?? '', ['ROOM_SHIFT', 'MISTAKE_SHIFT'])) {
            return;
        }
        $arr['total_gross'] = $arr['gross_amount'] = number_format((float) ($arr['stay_gross'] ?? 0), 2, '.', '');
        $arr['payment'] = $arr['payment_amt'] = number_format((float) ($arr['stay_paid'] ?? 0), 2, '.', '');
        $arr['balance'] = $arr['balance_amt'] = '0.00';
        unset($arr['stay_gross'], $arr['stay_paid']);
    }

    /**
     * Checkout time updates and "(EDIT)" rows are audit entries: their stored amount is the stay
     * gross / old credit, never a payment, advance, balance or credit of this shift.
     */
    private function zeroAuditRowMoney(array &$arr): void
    {
        $label = strtoupper(trim((string) ($arr['status'] ?? '')) . ' ' . trim((string) ($arr['payment_type'] ?? '')));
        if (!str_contains($label, 'TIME UPDATE') && !str_contains($label, '(EDIT)')) {
            return;
        }
        foreach (['payment', 'payment_amt', 'advance', 'advance_amt', 'balance', 'balance_amt',
                  'cash', 'upi', 'card', 'bank', 'cheque', 'credit', 'old_amount',
                  'cumulative_payment', 'cumulative_advance', 'single_advance'] as $k) {
            if (array_key_exists($k, $arr)) {
                $arr[$k] = '0.00';
            }
        }
        $arr['pay_mode'] = '';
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

        if ($reservationId) {
            $oldGuest = \App\Models\RoomShift::where('reservation_id', $reservationId)
                ->whereNotNull('guest_name')
                ->where('guest_name', '!=', '')
                ->whereRaw("UPPER(guest_name) NOT LIKE ?", ['%' . strtoupper($currentName) . '%'])
                ->value('guest_name');
        }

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
        // Mistake BOOKING / switch = guest changed ("OLD TO NEW"). A mistake SHIFT only corrects the room of the
        // same guest, so it shows just that guest's name.
        $isMistakeStatus = (str_contains($upperStatus, 'MISTAKE') || str_contains($upperStatus, 'SWITCH'))
            && !str_contains($upperStatus, 'MISTAKE SHIFT');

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
}


