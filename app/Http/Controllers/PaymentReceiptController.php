<?php

namespace App\Http\Controllers;

use App\Models\AccountName;
use App\Models\DayAmountTransaction;
use App\Models\PaymentReceipt;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Payment Receipts: money received from outside (not a room guest), entered from the Payment Receipts report.
 * Each receipt is also one Day Amount Transaction row (payment type "PAYMENT RECEIPT"), so it is counted in Day
 * Transaction, Amount Date Wise (per account), Amount Month Wise and the other DAT based totals.
 * Only admin / superadmin can save, edit or delete.
 */
class PaymentReceiptController extends Controller
{
    public const PAY_MODES = ['CASH', 'UPI', 'CARD', 'BANK', 'CHEQUE'];
    private const TYPE = 'PAYMENT RECEIPT';

    private static function canManage(Request $request): bool
    {
        $role = strtolower(trim((string) ($request->user()->role ?? '')));
        return in_array($role, ['admin', 'superadmin', 'super admin', 'super_admin'], true);
    }

    private static function userName(Request $request): string
    {
        $u = $request->user();
        return strtoupper((string) ($u->name ?? $u->username ?? 'ADMIN'));
    }

    /** GET /api/payment-receipts?from=&to=&pay_mode=&account=&search= → { data, totals, accounts } */
    public function index(Request $request)
    {
        $q = PaymentReceipt::query();
        if ($request->filled('from')) {
            $q->whereDate('receipt_date', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $q->whereDate('receipt_date', '<=', $request->to);
        }
        if ($request->filled('pay_mode') && strtoupper($request->pay_mode) !== 'ALL') {
            $q->where('pay_mode', strtoupper($request->pay_mode));
        }
        if ($request->filled('account') && strtoupper($request->account) !== 'ALL') {
            $q->whereRaw('UPPER(TRIM(account_name)) = ?', [strtoupper(trim($request->account))]);
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $q->where(fn ($w) => $w->where('name', 'LIKE', "%{$s}%")->orWhere('receipt_no', 'LIKE', "%{$s}%")
                ->orWhere('description', 'LIKE', "%{$s}%")->orWhere('address', 'LIKE', "%{$s}%"));
        }
        $rows = $q->orderByDesc('receipt_date')->orderByDesc('receipt_time')->orderByDesc('id')->get();

        $totals = ['total' => round((float) $rows->sum('amount'), 2)];
        foreach (self::PAY_MODES as $m) {
            $totals[strtolower($m)] = round((float) $rows->where('pay_mode', $m)->sum('amount'), 2);
        }

        return response()->json([
            'data' => $rows,
            'totals' => $totals,
            'accounts' => AccountName::orderBy('account_name')->get(['id', 'account_name']),
            'pay_modes' => self::PAY_MODES,
            'can_manage' => self::canManage($request),
        ]);
    }

    private function validated(Request $request): array
    {
        $v = $request->validate([
            'name' => 'required|string|max:255',
            'address' => 'nullable|string|max:500',
            'description' => 'nullable|string|max:2000',
            'receipt_date' => 'required|date',
            'receipt_time' => 'nullable|string|max:10',
            'amount' => 'required|numeric|min:0.01',
            'pay_mode' => 'required|string',
            'account_id' => 'nullable|integer',
        ]);
        $v['pay_mode'] = strtoupper(trim($v['pay_mode']));
        if (!in_array($v['pay_mode'], self::PAY_MODES, true)) {
            abort(response()->json(['message' => 'Select a valid payment mode.'], 422));
        }
        $v['name'] = strtoupper(trim($v['name']));
        $v['address'] = isset($v['address']) ? strtoupper(trim($v['address'])) : null;
        $v['description'] = isset($v['description']) ? strtoupper(trim($v['description'])) : null;
        $v['amount'] = round((float) $v['amount'], 2);
        $v['receipt_time'] = !empty($v['receipt_time']) ? Carbon::parse($v['receipt_time'])->format('H:i:s') : Carbon::now()->format('H:i:s');
        // CASH has no account
        $acc = ($v['pay_mode'] !== 'CASH' && !empty($v['account_id'])) ? AccountName::find($v['account_id']) : null;
        $v['account_id'] = $acc?->id;
        $v['account_name'] = $acc ? strtoupper(trim($acc->account_name)) : null;
        return $v;
    }

    /** The receipt's Day Amount Transaction row (created, or rewritten after an edit). */
    private function syncDat(PaymentReceipt $r): void
    {
        $mode = $r->pay_mode;
        $amt = round((float) $r->amount, 2);
        $data = [
            'room_number' => '',
            'company_name' => null,
            'guest_name' => $r->name,
            'check_in_guest_name' => $r->name,
            'payment_type' => self::TYPE,
            'adv_type' => self::TYPE,
            'cash' => $mode === 'CASH' ? $amt : 0,
            'upi' => $mode === 'UPI' ? $amt : 0,
            'card' => $mode === 'CARD' ? $amt : 0,
            'cheque' => $mode === 'CHEQUE' ? $amt : 0,
            'credit' => 0,
            'refund' => 0,
            'old_amount' => $amt,
            'old_pay_mode' => $mode,
            // account (MARINA / KAMALA ...) the money went to: the "bank" column holds the account id, as for room payments
            'bank' => $r->account_id ? (string) $r->account_id : null,
            'tariff_by' => $r->user_name,
            'user_name' => $r->user_name,
            'receipt_date' => $r->receipt_date->format('Y-m-d'),
            'date' => $r->receipt_date->format('Y-m-d'),
            'time' => $r->receipt_time,
        ];
        $dat = $r->day_amount_transaction_id ? DayAmountTransaction::find($r->day_amount_transaction_id) : null;
        if ($dat) {
            $dat->update($data);
        } else {
            $dat = DayAmountTransaction::create($data);
            $r->update(['day_amount_transaction_id' => $dat->id]);
        }
        // Same receipt format as every payment ("Rcp-0138-CASH 500/-"), with this receipt's own number
        $dat->update(['receipt_no' => 'Rcp-' . str_pad($dat->id, 4, '0', STR_PAD_LEFT) . '-' . $mode . ' ' . (float) $amt . '/-']);
    }

    public function store(Request $request)
    {
        if (!self::canManage($request)) {
            return response()->json(['message' => 'Only Admin / Super Admin can save a payment receipt.'], 403);
        }
        $v = $this->validated($request);
        $receipt = DB::transaction(function () use ($v, $request) {
            // running number PR-0001, PR-0002 ... (not the table id, which can skip numbers)
            $last = PaymentReceipt::lockForUpdate()->pluck('receipt_no')
                ->map(fn ($n) => (int) preg_replace('/\D/', '', (string) $n))->max() ?? 0;
            $r = PaymentReceipt::create($v + ['user_name' => self::userName($request)]);
            $r->update(['receipt_no' => 'PR-' . str_pad($last + 1, 4, '0', STR_PAD_LEFT)]);
            $this->syncDat($r);
            return $r->fresh();
        });
        return response()->json(['message' => "Payment receipt {$receipt->receipt_no} saved.", 'data' => $receipt], 201);
    }

    public function update(Request $request, $id)
    {
        if (!self::canManage($request)) {
            return response()->json(['message' => 'Only Admin / Super Admin can edit a payment receipt.'], 403);
        }
        $r = PaymentReceipt::findOrFail($id);
        $v = $this->validated($request);
        DB::transaction(function () use ($r, $v) {
            $r->update($v);
            $this->syncDat($r->fresh());
        });
        return response()->json(['message' => "Payment receipt {$r->receipt_no} updated.", 'data' => $r->fresh()]);
    }

    /** UPDATE of the receipt's row in Day Amount Transactions: amount, mode, account, date, time and user. */
    public function updateFromTransaction(PaymentReceipt $r, array $in)
    {
        $amount = round((float) ($in['old_amount'] ?? 0), 2);
        $mode = strtoupper(trim((string) ($in['old_pay_mode'] ?? '')));
        if ($amount <= 0 || !in_array($mode, self::PAY_MODES, true)) {
            return response()->json(['message' => 'Enter the amount and a valid payment mode.'], 422);
        }
        $name = strtoupper(trim((string) ($in['account_name'] ?? '')));
        $acc = $mode !== 'CASH' && $name !== '' ? AccountName::whereRaw('UPPER(TRIM(account_name)) = ?', [$name])->first() : null;
        $dat = DB::transaction(function () use ($r, $in, $amount, $mode, $acc) {
            $r->update([
                'amount' => $amount,
                'pay_mode' => $mode,
                'account_id' => $mode === 'CASH' ? null : ($acc->id ?? $r->account_id),
                'account_name' => $mode === 'CASH' ? null : ($acc ? strtoupper(trim($acc->account_name)) : $r->account_name),
                'receipt_date' => !empty($in['date']) ? Carbon::parse($in['date'])->format('Y-m-d') : $r->receipt_date,
                'receipt_time' => !empty($in['time']) ? Carbon::parse($in['time'])->format('H:i:s') : $r->receipt_time,
                'user_name' => strtoupper(trim((string) ($in['tariff_by'] ?? ''))) ?: $r->user_name,
            ]);
            $this->syncDat($r->fresh());
            return DayAmountTransaction::find($r->day_amount_transaction_id);
        });
        return response()->json($dat);
    }

    public function destroy(Request $request, $id)
    {
        if (!self::canManage($request)) {
            return response()->json(['message' => 'Only Admin / Super Admin can delete a payment receipt.'], 403);
        }
        $r = PaymentReceipt::findOrFail($id);
        DB::transaction(function () use ($r) {
            if ($r->day_amount_transaction_id) {
                DayAmountTransaction::where('id', $r->day_amount_transaction_id)->delete();
            }
            $r->delete();
        });
        return response()->json(['message' => "Payment receipt {$r->receipt_no} deleted."]);
    }
}
