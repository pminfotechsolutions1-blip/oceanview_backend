<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

use App\Models\RefundReport;
use App\Models\CheckIn;
use Illuminate\Support\Facades\DB;

class RefundReportController extends Controller
{
    /**
     * Display a listing of refunds based on date range.
     */
    public function index(Request $request)
    {
        $startDate = $request->query('start_date') ?? $request->query('from_date') ?? $request->query('from');
        $endDate   = $request->query('end_date')   ?? $request->query('to_date')   ?? $request->query('to');
        $bookingId = $request->query('booking_id') ?? $request->query('bookingId');
        $voucherId = $request->query('voucher_id') ?? $request->query('vochure_id') ?? $request->query('voucher_no') ?? $request->query('receipt_no') ?? $request->query('voucherId') ?? $request->query('vochureId');

        $query = RefundReport::query();

        // Day Amount Transactions -> Vocher: the vouchers already made for that payment
        if ($request->query('transaction_id')) {
            $ref = 'AGAINST RCP-' . (int) $request->query('transaction_id');
            $query->where(fn ($q) => $q->where('remarks', $ref)->orWhere('remarks', 'LIKE', $ref . ':%'));
        }

        if ($startDate && $endDate) {
            $query->whereBetween('date', [$startDate, $endDate]);
        } elseif ($startDate) {
            $query->where('date', '>=', $startDate);
        } elseif ($endDate) {
            $query->where('date', '<=', $endDate);
        } elseif ($request->query('date')) {
            $query->where('date', $request->query('date'));
        }

        if (!empty($bookingId)) {
            $query->where(function($q) use ($bookingId) {
                $q->where('booking_id', $bookingId)
                  ->orWhere('booking_id', 'LIKE', '%' . $bookingId . '%');
            });
        }

        if (!empty($voucherId)) {
            $cleanVoucherId = preg_replace('/[^0-9]/', '', (string)$voucherId);
            $query->where(function($q) use ($voucherId, $cleanVoucherId) {
                if (!empty($cleanVoucherId)) {
                    $q->where('id', (int)$cleanVoucherId);
                }
                $q->orWhere('id', 'LIKE', '%' . $voucherId . '%');
            });
        }

        $refunds = $query->orderBy('date', 'desc')->orderBy('id', 'desc')->get();

        $checkIns = CheckIn::whereIn('id', $refunds->pluck('check_in_id')->filter()->unique())->get()->keyBy('id');

        $withPayment = !empty($voucherId);
        $expenseAccounts = ExpenseController::refundAccounts($refunds->pluck('id'));
        $results = $refunds->map(function ($r) use ($checkIns, $withPayment, $expenseAccounts) {
            $r->expense_account_id = $expenseAccounts[$r->id] ?? null; // its entry in Expenses
            $r->voucher_id = 'VOC-' . str_pad($r->id, 4, '0', STR_PAD_LEFT);
            $r->receipt_no = 'VOC-' . str_pad($r->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($r->pay_mode ?? 'CASH') . ' ' . (float)$r->refund_amount . '/-';

            // Booking/stay details shown by the Refund Report page (not stored on refund_reports)
            $ci = $checkIns->get($r->check_in_id);
            $r->guest_name     = $ci ? ($ci->check_in_guest_name ?: $ci->booking_guest_name) : null;
            $r->mobile_no      = $ci ? ($ci->guest_phone_no ?: $ci->booking_phone_no) : null;
            $r->room_type      = $ci->room_type ?? null;
            $r->booking_type   = $ci->booking_type ?? null;
            $r->check_in_date  = $ci->check_in_date ?? null;
            $r->check_out_date = $ci->check_out_date ?? null;
            $r->gross_amount   = $ci ? number_format((float)$ci->total_gross, 2, '.', '') : null;
            // Advance paid before this refund (check_ins.advance_amt is already reduced by refunds)
            $paidTotal = $r->reservation_id ? (float)\App\Models\Advance::where('reservation_id', $r->reservation_id)->sum('advance_amount') : 0;
            if ($paidTotal <= 0 && $ci) {
                $paidTotal = (float)$ci->advance_amt + (float)RefundReport::where('check_in_id', $ci->id)->sum('refund_amount');
            }
            $r->advance        = number_format($paidTotal, 2, '.', '');
            $r->status         = $ci->status ?? null;
            // Vocher popup opened from a REFUND row: the payment this voucher was made against
            if ($withPayment && preg_match('/^AGAINST RCP-(\d+)/', (string) $r->remarks, $m)
                && ($tx = \App\Models\DayAmountTransaction::find($m[1]))) {
                $p = $tx->toArray();
                $r->paid_amount = round(array_sum(array_map(fn ($k) => (float) ($p[$k] ?? 0), ['cash', 'upi', 'card', 'bank', 'cheque', 'credit'])), 2);
                $r->paid_type = $tx->payment_type;
            }
            return $r;
        });

        return response()->json($results);
    }

    /**
     * Store a new refund report and update CheckIn balance.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'check_in_id' => 'required_without:transaction_id|nullable|exists:check_ins,id',
            // Day Amount Transactions -> Vocher: refund of that payment
            'transaction_id' => 'nullable|integer|exists:day_amount_transactions,id',
            'refund_amount' => 'required|numeric|min:0.01',
            'pay_mode' => 'required|string',
            'phone_pay_number' => 'nullable|string',
            'phone_pay_name' => 'nullable|string',
            'pay_by' => 'nullable|string', // Admin or User name
            'remarks' => 'nullable|string',
            'expense_account_id' => 'nullable|integer', // account of its entry in Expenses
        ]);

        if ($error = ExpenseController::refundAccountError((int) ($validated['expense_account_id'] ?? 0), $validated['pay_mode'])) {
            return response()->json(['message' => $error], 422);
        }

        if (!empty($validated['transaction_id'])) {
            return $this->storeFromTransaction($validated);
        }

        DB::beginTransaction();

        try {
            $checkIn = CheckIn::findOrFail($validated['check_in_id']);

            // Create the Refund Report
            $refund = new RefundReport([
                'room_number' => $checkIn->room_number,
                'company_name' => $checkIn->company_name,
                'booking_id' => $checkIn->booking_id,
                'reservation_id' => $checkIn->reservation_id,
                'check_in_id' => $checkIn->id,
                'refund_amount' => $validated['refund_amount'],
                'pay_mode' => $validated['pay_mode'],
                'phone_pay_number' => $validated['phone_pay_number'] ?? null,
                'phone_pay_name' => $validated['phone_pay_name'] ?? null,
                'pay_by' => $validated['pay_by'] ?? (auth()->user() ? auth()->user()->name : 'SYSTEM'),
                'date' => date('Y-m-d'),
                'time' => date('H:i:s'),
                'remarks' => $validated['remarks'] ?? null,
            ]);
            $refund->expenseAccountId = (int) ($validated['expense_account_id'] ?? 0) ?: null;
            $refund->save(); // its Expenses entry is made here too (RefundReport model)

            // Sync to DayAmountTransaction Report
            \App\Models\DayAmountTransaction::create([
                'reservation_id' => $checkIn->reservation_id,
                'booking_id' => $checkIn->booking_id,
                'phone_number' => $checkIn->guest_phone_no,
                'room_number' => $checkIn->room_number,
                'company_name' => $checkIn->company_name,
                'guest_name' => $checkIn->check_in_guest_name,
                'check_in_guest_name' => $checkIn->check_in_guest_name,
                'guest_phone_no' => $checkIn->guest_phone_no,
                'booking_type' => $checkIn->booking_type,
                'room_type' => $checkIn->room_type,
                'payment_type' => 'REFUND',
                'cash' => 0,
                'upi' => 0,
                'card' => 0,
                'credit' => 0,
                'cheque' => 0,
                'refund' => $validated['refund_amount'],
                'bank' => $validated['pay_mode'],
                'user_name' => $refund->pay_by,
                'date' => date('Y-m-d'),
                'time' => date('H:i:s'),
                'receipt_no' => 'VOC-' . str_pad($refund->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($validated['pay_mode']) . ' ' . (float)$validated['refund_amount'] . '/-',
            ]);

            // UPDATE CHECKIN ADVANCE
            $newAdvance = max(0, $checkIn->advance_amt - $validated['refund_amount']);
            $refund->update(['remarks' => $this->voucherRemarks('', (string) $refund->remarks,
                min(max(0, (float) $checkIn->advance_amt), (float) $validated['refund_amount']), (float) $validated['refund_amount'])]);

            // Keep balance_amt unchanged if it was already 0 or paid, so refund does not artificially create balance
            $currentBalance = (float) $checkIn->balance_amt;
            $newBalance = ($currentBalance <= 0) ? 0 : round(max(0, $checkIn->total_charges - $newAdvance), 2);

            $checkIn->update([
                'advance_amt' => $newAdvance,
                'balance_amt' => $newBalance
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Refund processed successfully and balance updated.',
                'refund' => $refund,
                'check_in' => $checkIn->fresh()
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /** UPDATE in the Vocher popup (Day Amount Transactions). */
    public function update(Request $request, RefundReport $refundReport)
    {
        $in = $request->validate([
            'refund_amount' => 'required|numeric|min:0.01',
            'pay_mode' => 'required|string',
            'phone_pay_number' => 'nullable|string',
            'phone_pay_name' => 'nullable|string',
            'remarks' => 'nullable|string',
            'expense_account_id' => 'nullable|integer',
        ]);
        if ($error = ExpenseController::refundAccountError((int) ($in['expense_account_id'] ?? 0), $in['pay_mode'])) {
            return response()->json(['message' => $error], 422);
        }
        $row = $this->voucherRows($refundReport->id)->first();
        if (!$row) {
            return response()->json(['message' => 'The REFUND row of this voucher is missing. Delete the voucher and make it again.'], 422);
        }
        return $this->updateVoucher($row, $refundReport->id, [
            'refund' => $in['refund_amount'],
            'old_pay_mode' => $in['pay_mode'],
            'voucher' => $in,
        ]);
    }

    /** DELETE in the Vocher popup (Day Amount Transactions). */
    public function destroy(RefundReport $refundReport)
    {
        return $this->deleteVoucher($refundReport->id);
    }

    private function voucherRows(int $refundId)
    {
        return \App\Models\DayAmountTransaction::where('payment_type', 'REFUND')
            ->where('receipt_no', 'LIKE', 'VOC-' . str_pad($refundId, 4, '0', STR_PAD_LEFT) . '-%');
    }

    /**
     * Remarks of a payment voucher: "AGAINST RCP-<id>: note" (a check-out refund has only the note). When the refund was more than the stay's advance,
     * "[ADV <amount>]" at the end keeps how much the advance really went down, so a delete gives back exactly that.
     */
    private function voucherRemarks(string $link, string $note, ?float $reduced, float $amount): ?string
    {
        $tag = $reduced !== null && round($reduced, 2) < round($amount, 2) ? '[ADV ' . number_format($reduced, 2, '.', '') . ']' : '';
        $tail = trim(trim(preg_replace('/\s*\[ADV [\d.]+\]\s*$/', '', $note)) . ' ' . $tag);
        if ($link === '') {
            return $tail !== '' ? $tail : null;
        }
        return $tail !== '' ? $link . ': ' . $tail : $link;
    }

    private function advanceReducedBy(RefundReport $refund): float
    {
        return preg_match('/\[ADV ([\d.]+)\]\s*$/', (string) $refund->remarks, $m) ? (float) $m[1] : (float) $refund->refund_amount;
    }

    /** Stay payments were part of the advance; credit, credit clearance, extra services and payment receipts were not. */
    private function paymentTouchesStay(\App\Models\DayAmountTransaction $tx): bool
    {
        $r = $tx->toArray(); // "bank" here is the amount paid by bank
        $received = array_sum(array_map(fn ($k) => (float) ($r[$k] ?? 0), ['cash', 'upi', 'card', 'bank', 'cheque']));
        return $received > 0
            && strtoupper(trim((string) $tx->payment_type)) !== 'CREDIT CLEARANCE'
            && !in_array(strtoupper(trim((string) $tx->adv_type)), ['EXTRA', 'PAYMENT RECEIPT']);
    }

    /**
     * Removes a refund voucher: its Refund Report entry and REFUND row go together, and the
     * advance it had reduced is given back. The payment itself is not changed.
     */
    public function deleteVoucher(int $refundId)
    {
        DB::beginTransaction();
        try {
            $refund = RefundReport::whereKey($refundId)->lockForUpdate()->first();
            if (!$refund) {
                DB::rollBack();
                return response()->json(['message' => 'This voucher is already deleted.'], 404);
            }
            $touchesStay = true; // a check-out refund always came out of the advance
            if (preg_match('/^AGAINST RCP-(\d+)/', (string) $refund->remarks, $m)) {
                $tx = \App\Models\DayAmountTransaction::find($m[1]);
                $touchesStay = $tx && $this->paymentTouchesStay($tx);
            }
            $checkIn = $touchesStay && $refund->check_in_id ? CheckIn::find($refund->check_in_id) : null;
            if ($checkIn) {
                $newAdvance = round((float) $checkIn->advance_amt + $this->advanceReducedBy($refund), 2);
                $balance = (float) $checkIn->balance_amt;
                $checkIn->update([
                    'advance_amt' => $newAdvance,
                    'balance_amt' => $balance <= 0 ? $balance : round(max(0, $checkIn->total_charges - $newAdvance), 2),
                ]);
            }
            $this->voucherRows($refund->id)->delete();
            $refund->delete();
            DB::commit();
            return response()->json(['message' => 'Voucher deleted.']);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Refund voucher delete failed: ' . $e->getMessage());
            return response()->json(['message' => 'Voucher could not be deleted.'], 500);
        }
    }

    /**
     * UPDATE of a REFUND row in Day Amount Transactions: amount / mode / date / time / user change in both the
     * row and its Refund Report entry, and the stay's advance moves by the difference.
     */
    public function updateVoucher(\App\Models\DayAmountTransaction $row, int $refundId, array $in)
    {
        $fail = function (string $message) {
            DB::rollBack();
            return response()->json(['message' => $message], 422);
        };

        DB::beginTransaction();
        try {
            $refund = RefundReport::whereKey($refundId)->lockForUpdate()->first();
            if (!$refund) {
                return $fail('The Refund Report entry of this voucher was not found.');
            }
            $amount = round((float) ($in['refund'] ?? 0), 2);
            if ($amount <= 0) {
                return $fail('Enter the refund amount.');
            }

            // Voucher of a payment: never more than that payment, counting its other vouchers
            $touchesStay = true;
            if (preg_match('/^AGAINST RCP-(\d+)/', (string) $refund->remarks, $m)) {
                $tx = \App\Models\DayAmountTransaction::whereKey($m[1])->lockForUpdate()->first();
                $touchesStay = false;
                if ($tx) {
                    $r = $tx->toArray();
                    $received = array_sum(array_map(fn ($k) => (float) ($r[$k] ?? 0), ['cash', 'upi', 'card', 'bank', 'cheque']));
                    $ref = 'AGAINST RCP-' . $tx->id;
                    $others = (float) RefundReport::where('id', '<>', $refund->id)
                        ->where(fn ($q) => $q->where('remarks', $ref)->orWhere('remarks', 'LIKE', $ref . ':%'))
                        ->sum('refund_amount');
                    $left = round($received + (float) $tx->credit - $others, 2);
                    if ($amount > $left) {
                        return $fail('Only ' . $left . ' can be refunded for this transaction.');
                    }
                    $touchesStay = $this->paymentTouchesStay($tx);
                }
            }

            $diff = round($amount - (float) $refund->refund_amount, 2);
            $checkIn = $touchesStay && $refund->check_in_id ? CheckIn::find($refund->check_in_id) : null;
            $reduced = null;
            if ($checkIn) {
                $before = (float) $checkIn->advance_amt + $this->advanceReducedBy($refund); // advance without this voucher
                $reduced = min($before, $amount);
            }
            if ($checkIn && $diff != 0) {
                $newAdvance = round($before - $reduced, 2);
                $balance = (float) $checkIn->balance_amt;
                $checkIn->update([
                    'advance_amt' => $newAdvance,
                    'balance_amt' => $balance <= 0
                        ? round(min(0, $balance + max(0, $diff)), 2)
                        : round(max(0, $checkIn->total_charges - $newAdvance), 2),
                ]);
            }

            $mode = strtoupper(trim((string) ($in['old_pay_mode'] ?? ''))) ?: strtoupper((string) $refund->pay_mode);
            $user = trim((string) ($in['tariff_by'] ?? $in['user_name'] ?? '')) ?: $refund->pay_by;
            try {
                $at = \Carbon\Carbon::parse(substr((string) ($in['date'] ?? $refund->date), 0, 10) . ' ' . ($in['time'] ?? $refund->time));
            } catch (\Exception $e) {
                $at = \Carbon\Carbon::parse($refund->date . ' ' . $refund->time);
            }

            // Vocher popup: its other fields too (the "AGAINST RCP-<id>" link stays in front of the remarks)
            if (isset($in['voucher'])) {
                $refund->expenseAccountId = (int) ($in['voucher']['expense_account_id'] ?? 0) ?: null;
                $refund->forceFill([
                    'phone_pay_number' => ($in['voucher']['phone_pay_number'] ?? null) ?: $refund->phone_pay_number,
                    'phone_pay_name' => ($in['voucher']['phone_pay_name'] ?? null) ?: $refund->phone_pay_name,
                ]);
            }
            $hasLink = preg_match('/^(AGAINST RCP-\d+)(?::\s*(.*))?$/s', (string) $refund->remarks, $link) === 1;
            $note = isset($in['voucher'])
                ? (string) ($in['voucher']['remarks'] ?? '')
                : ($hasLink ? ($link[2] ?? '') : (string) $refund->remarks);
            $refund->remarks = $this->voucherRemarks($hasLink ? $link[1] : '', $note, $reduced, $amount);

            // created_at too: the refund totals and the shift reports go by it
            $refund->forceFill([
                'refund_amount' => $amount,
                'pay_mode' => $mode,
                'pay_by' => $user,
                'date' => $at->format('Y-m-d'),
                'time' => $at->format('H:i:s'),
                'created_at' => $at,
            ])->save();
            $row->forceFill([
                'refund' => $amount,
                'bank' => $mode,
                'user_name' => $user,
                'date' => $at->format('Y-m-d'),
                'time' => $at->format('H:i:s'),
                'created_at' => $at,
                'receipt_no' => 'VOC-' . str_pad($refund->id, 4, '0', STR_PAD_LEFT) . '-' . $mode . ' ' . $amount . '/-',
            ])->save();

            DB::commit();
            return response()->json($row->fresh());
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Refund voucher update failed: ' . $e->getMessage());
            return response()->json(['message' => 'Voucher could not be updated.'], 500);
        }
    }

    /**
     * Refund voucher made from a Day Amount Transactions row. The payment row itself is not changed: the same
     * booking / guest details go to a new Refund Report entry and a REFUND row (today's date).
     * The remarks start with "AGAINST RCP-<id>", so one payment can never be refunded for more than it was.
     */
    private function storeFromTransaction(array $validated)
    {
        $fail = function (string $message) {
            DB::rollBack();
            return response()->json(['message' => $message], 422);
        };

        DB::beginTransaction();
        try {
            // locked: two clicks at the same time must not create two refunds
            $tx = \App\Models\DayAmountTransaction::whereKey($validated['transaction_id'])->lockForUpdate()->firstOrFail();
            if ((float) $tx->refund > 0) {
                return $fail('A voucher cannot be made for this transaction.');
            }

            $row = $tx->toArray(); // "bank" here is the amount paid by bank
            $received = round(array_sum(array_map(fn ($k) => (float) ($row[$k] ?? 0), ['cash', 'upi', 'card', 'bank', 'cheque'])), 2);
            $paid = round($received + (float) $tx->credit, 2); // a credit row can be refunded too, up to its credit
            if ($paid <= 0) {
                return $fail('This transaction has no amount to refund.');
            }

            $ref = 'AGAINST RCP-' . $tx->id;
            $already = (float) RefundReport::where(fn ($q) => $q->where('remarks', $ref)->orWhere('remarks', 'LIKE', $ref . ':%'))
                ->sum('refund_amount');
            $amount = round((float) $validated['refund_amount'], 2);
            $left = round($paid - $already, 2);
            if ($amount > $left) {
                return $fail($left <= 0
                    ? 'This transaction is already fully refunded.'
                    : 'Only ' . $left . ' can be refunded for this transaction (paid ' . $paid . ', already refunded ' . round($already, 2) . ').');
            }

            // The stay this payment belongs to: same room, else the reservation's only stay (room shifted later)
            $checkIn = null;
            if ($tx->reservation_id) {
                $stays = CheckIn::where('reservation_id', $tx->reservation_id)->orderByDesc('id')->get();
                $checkIn = $stays->first(fn ($c) => (string) $c->room_number === (string) $tx->room_number)
                    ?? ($stays->count() === 1 ? $stays->first() : null);
            }

            $touchesStay = $checkIn && $this->paymentTouchesStay($tx);
            $reduced = $touchesStay ? min(max(0, (float) $checkIn->advance_amt), $amount) : null;

            $mode = strtoupper(trim($validated['pay_mode']));
            $note = trim((string) ($validated['remarks'] ?? ''));
            $guest = $tx->check_in_guest_name ?: $tx->guest_name;
            $phone = $tx->guest_phone_no ?: $tx->phone_number;

            $refund = new RefundReport([
                'room_number' => $tx->room_number,
                'company_name' => $tx->company_name,
                'booking_id' => $tx->booking_id,
                'reservation_id' => $tx->reservation_id,
                'check_in_id' => $checkIn?->id,
                'refund_amount' => $amount,
                'pay_mode' => $mode,
                'phone_pay_number' => ($validated['phone_pay_number'] ?? null) ?: $phone,
                'phone_pay_name' => ($validated['phone_pay_name'] ?? null) ?: $guest,
                'pay_by' => $validated['pay_by'] ?? (auth()->user() ? auth()->user()->name : 'SYSTEM'),
                'date' => date('Y-m-d'),
                'time' => date('H:i:s'),
                'remarks' => $this->voucherRemarks($ref, $note, $reduced, $amount),
            ]);
            $refund->expenseAccountId = (int) ($validated['expense_account_id'] ?? 0) ?: null;
            $refund->save(); // its Expenses entry is made here too (RefundReport model)

            \App\Models\DayAmountTransaction::create([
                'reservation_id' => $tx->reservation_id,
                'booking_id' => $tx->booking_id,
                'phone_number' => $tx->phone_number,
                'room_number' => $tx->room_number,
                'company_name' => $tx->company_name,
                'guest_name' => $tx->guest_name,
                'check_in_guest_name' => $tx->check_in_guest_name,
                'guest_phone_no' => $tx->guest_phone_no,
                'booking_type' => $tx->booking_type,
                'room_type' => $tx->room_type,
                'payment_type' => 'REFUND',
                'cash' => 0, 'upi' => 0, 'card' => 0, 'credit' => 0, 'cheque' => 0,
                'refund' => $amount,
                'bank' => $mode,
                'user_name' => $refund->pay_by,
                'date' => $refund->date,
                'time' => $refund->time,
                'receipt_no' => 'VOC-' . str_pad($refund->id, 4, '0', STR_PAD_LEFT) . '-' . $mode . ' ' . $amount . '/-',
            ]);

            // Same balance rule as a check-out refund. Credit, credit clearance, extra services and payment
            // receipts are not part of the stay's advance, so refunding them leaves it alone.
            if ($touchesStay) {
                $newAdvance = max(0, (float) $checkIn->advance_amt - $amount);
                $balance = (float) $checkIn->balance_amt;
                $checkIn->update([
                    'advance_amt' => $newAdvance,
                    'balance_amt' => $balance <= 0
                        ? round(min(0, $balance + $amount), 2)
                        : round(max(0, $checkIn->total_charges - $newAdvance), 2),
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Refund voucher created.',
                'voucher_id' => 'VOC-' . str_pad($refund->id, 4, '0', STR_PAD_LEFT),
                'refund' => $refund,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Refund voucher failed: ' . $e->getMessage());
            return response()->json(['message' => 'Voucher could not be created.'], 500);
        }
    }
}
