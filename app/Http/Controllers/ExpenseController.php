<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\DayAmountTransaction;
use App\Models\RefundReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Expenses Details page: Hotel -> Head -> Sub Head, Date, Account, Mode, Amount, Remarks, bill image.
 */
class ExpenseController extends Controller
{
    /** Names (name + username, upper case) of SUPERADMIN users: expenses saved under them are hidden from admin / user */
    private static function superAdminNames(): array
    {
        return DB::table('users')->whereRaw('LOWER(role) = ?', ['superadmin'])->get(['name', 'username'])
            ->flatMap(fn ($u) => [strtoupper(trim((string) $u->name)), strtoupper(trim((string) $u->username))])
            ->filter()->unique()->values()->all();
    }

    private static function isSuperAdmin(Request $request): bool
    {
        return strtolower((string) ($request->user()->role ?? '')) === 'superadmin';
    }

    /** admin / user must not see or change an expense a SUPERADMIN saved */
    private static function hiddenFrom(Request $request, object $row): bool
    {
        return !self::isSuperAdmin($request) && in_array(strtoupper(trim((string) $row->user_name)), self::superAdminNames(), true);
    }

    public function index(Request $request)
    {
        $from = $request->input('from') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('to') ?: now()->toDateString();
        $hideNames = self::isSuperAdmin($request) ? [] : self::superAdminNames();
        // admin / user: only yesterday and today
        if (!self::isSuperAdmin($request)) {
            $from = max($from, now()->subDay()->toDateString());
            $to = min($to, now()->toDateString());
        }

        $rows = DB::table('expenses')
            ->whereBetween('expense_date', [$from, $to])
            ->when($hideNames, fn ($q) => $q->where(fn ($w) => $w->whereNull('user_name')->orWhereRaw('UPPER(TRIM(user_name)) NOT IN (' . implode(',', array_fill(0, count($hideNames), '?')) . ')', $hideNames)))
            ->when($request->filled('hotel_id'), fn ($q) => $q->where('expense_hotel_id', $request->hotel_id))
            ->when($request->filled('account_id'), fn ($q) => $q->where('expense_account_id', $request->account_id))
            ->when($request->filled('head_id'), fn ($q) => $q->where('expense_head_id', $request->head_id))
            ->when($request->filled('sub_head_id'), fn ($q) => $q->where('expense_sub_head_id', $request->sub_head_id))
            ->when($request->filled('pay_mode'), fn ($q) => $q->where('pay_mode', strtoupper(trim($request->pay_mode))))
            ->orderByDesc('expense_date')->orderByDesc('id')
            ->get()
            ->each(function ($r) {
                $r->voucher_no = self::voucherNo($r);
                // early refund entries also had the number in the remarks
                if (!empty($r->refund_report_id)) $r->remarks = preg_replace('/^REFUND VOC-\d+( - )?/', '', (string) $r->remarks);
            });

        // Expenses Report boxes: total of each pay mode
        $byMode = [];
        foreach ($rows as $r) {
            $m = $r->pay_mode ?: '-';
            $byMode[$m] = round(($byMode[$m] ?? 0) + (float) $r->amount, 2);
        }

        return response()->json([
            'data' => $rows,
            'total' => round((float) $rows->sum('amount'), 2),
            'by_mode' => $byMode,
        ]);
    }

    /** VOC-000N of an expense: its own number, or the refund voucher's number when it came from one */
    private static function voucherNo(object $r): ?string
    {
        $n = ($r->refund_report_id ?? null) ?: ($r->voucher_number ?? null);
        return $n ? 'VOC-' . str_pad($n, 4, '0', STR_PAD_LEFT) : null;
    }

    /** The VOC series is shared by refund vouchers and expenses. False until its migration is run. */
    private static function lockSeries(): bool
    {
        static $ready = null;
        $ready ??= Schema::hasTable('voucher_numbers');
        // one at a time: two saves together must not get the same number (held until the transaction ends)
        if ($ready) DB::table('voucher_numbers')->orderBy('id')->limit(1)->lockForUpdate()->get();
        return $ready;
    }

    /** Next free VOC number (null = no series yet). Call inside the transaction that saves the voucher. */
    public static function nextVoucherNumber(): ?int
    {
        if (!self::lockSeries()) return null;
        $used = DB::table('refund_reports')->lockForUpdate()->pluck('id')
            ->merge(DB::table('expenses')->whereNotNull('voucher_number')->lockForUpdate()->pluck('voucher_number'))->flip();
        for ($n = 1; $used->has($n); $n++);
        return $n;
    }

    /**
     * After a delete the later expenses move up, so the series has no gap (5 vouchers, 3rd deleted: 4 -> 3, 5 -> 4).
     * Refund vouchers never change: their number is already on the guest's receipt and in the Refund Report.
     */
    public static function closeVoucherGaps(): void
    {
        DB::transaction(function () {
            if (!self::lockSeries()) return;
            $refunds = DB::table('refund_reports')->lockForUpdate()->pluck('id')->flip();
            $n = 1;
            foreach (DB::table('expenses')->whereNotNull('voucher_number')->orderBy('voucher_number')->lockForUpdate()->get(['id', 'voucher_number']) as $e) {
                while ($refunds->has($n)) $n++;
                if ((int) $e->voucher_number !== $n) DB::table('expenses')->where('id', $e->id)->update(['voucher_number' => $n]);
                $n++;
            }
        });
    }

    /** Expenses hotel id of this server's own hotel (hotels.name = expense_hotels.hotel_name), or null */
    public static function localHotelId(): ?int
    {
        $name = strtoupper(trim((string) DB::table('hotels')->orderBy('id')->value('name')));
        if ($name === '') return null;
        $id = DB::table('expense_hotels')->whereRaw('UPPER(TRIM(hotel_name)) = ?', [$name])->value('id');
        return $id ? (int) $id : null;
    }

    /**
     * Hotel a refund's expense goes to: this server's own hotel, else the only hotel in Masters > Expenses (its name there
     * can be just "HOTEL"). Only for refunds: localHotelId() also decides whether expenses are taken off Day Transaction.
     */
    private static function refundHotelId(): ?int
    {
        if ($id = self::localHotelId()) return $id;
        $ids = DB::table('expense_hotels')->limit(2)->pluck('id');
        return $ids->count() === 1 ? (int) $ids[0] : null;
    }

    /** Message when the chosen account does not have this pay mode (Masters > Expenses > Account Names), else null */
    public static function refundAccountError(?int $accountId, ?string $mode): ?string
    {
        if (!$accountId) return null;
        $mode = strtoupper(trim((string) $mode));
        return self::refundAccount($mode, $accountId, null) ? null : "This account does not have the pay mode {$mode}.";
    }

    /** Day Transaction column an expense pay mode comes out of (null = none) */
    public static function columnOf(?string $mode): ?string
    {
        $m = strtoupper((string) $mode);
        foreach (['CASH' => 'cash', 'UPI' => 'upi', 'BANK' => 'bank', 'CARD' => 'card', 'CHEQUE' => 'cheque'] as $k => $col) {
            if (str_contains($m, $k)) return $col;
        }
        return null;
    }

    /**
     * Expenses of this hotel between two dates, as amounts to take off the Day Transaction boxes:
     * cash / upi / bank / card / cheque / total, and accounts[ACCOUNT] for UPI expenses (the "KAMALA UPI" boxes).
     */
    public static function deductions(string $from, string $to): array
    {
        $out = ['cash' => 0, 'upi' => 0, 'bank' => 0, 'card' => 0, 'cheque' => 0, 'total' => 0, 'accounts' => [], 'bank_accounts' => []];
        $hotelId = self::localHotelId();
        if (!$hotelId) return $out;
        $rows = DB::table('expenses')->where('expense_hotel_id', $hotelId)
            ->whereBetween('expense_date', [$from, $to])->get(['pay_mode', 'account_name', 'amount']);
        foreach ($rows as $r) {
            $col = self::columnOf($r->pay_mode);
            if (!$col) continue;
            $amt = (float) $r->amount;
            $out[$col] += $amt;
            $out['total'] += $amt;
            if ($col === 'upi') {
                $acc = strtoupper(trim((string) $r->account_name));
                $out['accounts'][$acc] = ($out['accounts'][$acc] ?? 0) + $amt;
            }
            if ($col === 'bank') {
                $acc = strtoupper(trim((string) $r->account_name));
                $out['bank_accounts'][$acc] = ($out['bank_accounts'][$acc] ?? 0) + $amt;
            }
        }
        return $out;
    }

    /** THIS MONTH box of Day Transaction on that date (1st of its month .. the date), after expenses */
    private static function monthMoney(string $date): array
    {
        $sum = (new DayAmountTransactionController)->summary(Request::create('/', 'GET', ['date' => $date]))->getData(true);
        return $sum['this_month'] ?? [];
    }

    /** Money left in one account / mode of that box. UPI and BANK are per account; cash, card, cheque are the hotel's */
    private static function leftIn(array $month, string $col, string $account): float
    {
        $key = ['upi' => 'accounts', 'bank' => 'bank_accounts'][$col] ?? null;
        if (!$key) return (float) ($month[$col] ?? 0);
        $accs = array_change_key_case((array) ($month[$key] ?? []), CASE_UPPER);
        return (float) ($accs[strtoupper(trim($account))] ?? 0);
    }

    /** GET expenses/balances?date= : this hotel's money left in every account and mode, { ACCOUNT: { MODE: amount } } */
    public function balances(Request $request)
    {
        $date = $request->input('date');
        $date = $date && strtotime($date) ? date('Y-m-d', strtotime($date)) : now()->toDateString();
        $month = self::monthMoney($date);
        $out = [];
        $rows = DB::table('expense_accounts as a')
            ->join('expense_account_pay_modes as ap', 'ap.expense_account_id', '=', 'a.id')
            ->join('expense_pay_modes as m', 'm.id', '=', 'ap.expense_pay_mode_id')
            ->get(['a.account_name', 'm.mode_name']);
        foreach ($rows as $r) {
            $col = self::columnOf($r->mode_name);
            if ($col) $out[$r->account_name][$r->mode_name] = round(self::leftIn($month, $col, $r->account_name), 2);
        }
        return response()->json(['date' => $date, 'accounts' => (object) $out]);
    }

    /**
     * GET expenses/balance?hotel_id=&date=&account_id=&pay_mode=&exclude_id=
     * Money left in that account / mode on that date = the Day Transaction box after expenses.
     * exclude_id: the expense being edited (its own amount is given back).
     */
    public function balance(Request $request)
    {
        $none = response()->json(['available' => null]);
        $date = $request->input('date');
        $account = DB::table('expense_accounts')->find((int) $request->input('account_id'));
        $col = self::columnOf($request->input('pay_mode'));
        if (!$date || !strtotime($date) || !$account || !$col) return $none;
        $hotelId = (int) $request->input('hotel_id');
        if (!$hotelId || $hotelId !== (int) self::localHotelId()) return $none; // other hotel: its money is not on this server
        $date = date('Y-m-d', strtotime($date));

        $available = self::leftIn(self::monthMoney($date), $col, $account->account_name);

        if ($request->filled('exclude_id')) {
            $old = DB::table('expenses')->find((int) $request->input('exclude_id'));
            $same = $old && (int) $old->expense_hotel_id === $hotelId
                && $old->expense_date === $date && self::columnOf($old->pay_mode) === $col
                && (!in_array($col, ['upi', 'bank'], true) || strtoupper(trim((string) $old->account_name)) === strtoupper(trim($account->account_name)));
            if ($same) $available += (float) $old->amount;
        }

        return response()->json(['available' => round($available, 2), 'date' => $date]);
    }

    /** false until the refund_report_id migration is run on this server: vouchers then work as before */
    private static function refundLinkReady(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasColumn('expenses', 'refund_report_id');
    }

    /** Account for a refund in this mode: the given id, else the one with this name; only if it has the mode */
    private static function refundAccount(string $mode, ?int $id, ?string $name): ?object
    {
        if (!$id && trim((string) $name) === '') return null;
        return DB::table('expense_accounts as a')
            ->join('expense_account_pay_modes as ap', 'ap.expense_account_id', '=', 'a.id')
            ->join('expense_pay_modes as m', 'm.id', '=', 'ap.expense_pay_mode_id')
            ->where('m.mode_name', $mode)
            ->when($id, fn ($q) => $q->where('a.id', $id), fn ($q) => $q->where('a.account_name', strtoupper(trim($name))))
            ->first(['a.id', 'a.account_name']);
    }

    /**
     * Refund voucher (VOC-000N) saved: keep its expense the same. Head = REFUND of this server's hotel (made on the
     * first voucher). Called by the RefundReport model, inside the voucher's own transaction.
     */
    public static function syncRefund(RefundReport $r): void
    {
        if (!self::refundLinkReady()) return;
        $old = DB::table('expenses')->where('refund_report_id', $r->id)->first();
        // a voucher from before this link gets an expense only when it is saved in the Vocher popup
        if (!$old && !$r->wasRecentlyCreated && !$r->expenseAccountId) return;

        $mode = strtoupper(trim((string) $r->pay_mode)) ?: 'CASH';
        $link = preg_match('/^AGAINST RCP-(\d+)/', (string) $r->remarks, $m) ? (int) $m[1] : null;
        $account = self::refundAccount($mode, $r->expenseAccountId, null)
            ?? ($old && $old->expense_account_id ? self::refundAccount($mode, (int) $old->expense_account_id, null) : null);
        $tx = $link ? DayAmountTransaction::find($link) : null;
        if (!$account) {
            // the account the guest's payment went to
            $paid = $tx ?? ($r->reservation_id ? DayAmountTransaction::where('reservation_id', $r->reservation_id)
                ->where('payment_type', '<>', 'REFUND')->orderByDesc('id')->first() : null);
            $account = self::refundAccount($mode, null, $paid?->account_name);
        }

        $note = preg_replace(['/^AGAINST RCP-\d+(:\s*)?/', '/\s*\[ADV [\d.]+\]\s*$/'], '', (string) $r->remarks);
        $stay = $r->check_in_id ? DB::table('check_ins')->where('id', $r->check_in_id)->value('check_in_guest_name') : null;
        $guest = $tx ? ($tx->check_in_guest_name ?: $tx->guest_name) : ($stay ?: $r->phone_pay_name);
        $data = [
            'expense_account_id' => $account->id ?? null,
            'account_name' => $account->account_name ?? null,
            'pay_mode' => $mode,
            'room_no' => mb_substr((string) $r->room_number, 0, 20) ?: null,
            'expense_date' => date('Y-m-d', strtotime((string) $r->date)),
            'amount' => round((float) $r->refund_amount, 2),
            'remarks' => strtoupper(implode(' - ', array_filter([
                trim((string) $guest), trim((string) $r->booking_id), trim($note),
            ]))),
            'user_name' => strtoupper((string) $r->pay_by),
            'updated_at' => now(),
        ];
        if ($old) {
            DB::table('expenses')->where('id', $old->id)->update($data);
            return;
        }

        $hotelId = self::refundHotelId();
        if (!$hotelId) return; // this hotel is not in Masters > Expenses
        $head = DB::table('expense_heads')->where('expense_hotel_id', $hotelId)->where('head_name', 'REFUND')->value('id')
            ?? DB::table('expense_heads')->insertGetId(['expense_hotel_id' => $hotelId, 'head_name' => 'REFUND', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('expenses')->insert($data + [
            'refund_report_id' => $r->id,
            'expense_hotel_id' => $hotelId,
            'hotel_name' => DB::table('expense_hotels')->where('id', $hotelId)->value('hotel_name'),
            'expense_head_id' => $head,
            'head_name' => 'REFUND',
            'created_at' => now(),
        ]);
    }

    /** Refund voucher deleted: its expense goes too */
    public static function removeRefund(int $refundId): void
    {
        if (!self::refundLinkReady()) return;
        $old = DB::table('expenses')->where('refund_report_id', $refundId)->first();
        if ($old) {
            DB::table('expenses')->where('id', $old->id)->delete();
            if ($old->image) DB::afterCommit(fn () => Storage::disk('public')->delete($old->image));
        }
        self::closeVoucherGaps();
    }

    /** Expenses account of each voucher: [refund id => account id] */
    public static function refundAccounts($refundIds): array
    {
        if (!self::refundLinkReady()) return [];
        return DB::table('expenses')->whereIn('refund_report_id', $refundIds)->pluck('expense_account_id', 'refund_report_id')->all();
    }

    /** REFUND rows of Day Amount Transactions: account_name = the account the refund was paid from, refund_mode = its pay mode */
    public static function withRefundAccounts(array $rows): array
    {
        $ids = [];
        foreach ($rows as $i => $r) {
            if (strtoupper(trim((string) ($r['payment_type'] ?? ''))) === 'REFUND' && preg_match('/^VOC-(\d+)/i', (string) ($r['receipt_no'] ?? ''), $m)) {
                $ids[$i] = (int) $m[1];
            }
        }
        if (!$ids) return $rows;
        $names = self::refundLinkReady()
            ? DB::table('expenses')->whereIn('refund_report_id', $ids)->pluck('account_name', 'refund_report_id') : collect();
        foreach ($ids as $i => $id) {
            $rows[$i]['account_name'] = $names[$id] ?? null;
            $rows[$i]['refund_mode'] = strtoupper(trim((string) ($rows[$i]['bank_id'] ?? ''))) ?: null;
        }
        return $rows;
    }

    private function input(Request $request): array
    {
        $fail = fn ($m) => abort(response()->json(['message' => $m], 422));

        $hotel = DB::table('expense_hotels')->find((int) $request->input('expense_hotel_id'));
        if (!$hotel) $fail('SELECT HOTEL NAME');

        $head = DB::table('expense_heads')->where('id', (int) $request->input('expense_head_id'))
            ->where('expense_hotel_id', $hotel->id)->first();
        if (!$head) $fail('SELECT HEAD NAME');

        $sub = null;
        if ($request->filled('expense_sub_head_id')) {
            $sub = DB::table('expense_sub_heads')->where('id', (int) $request->input('expense_sub_head_id'))
                ->where('expense_head_id', $head->id)->first();
            if (!$sub) $fail('SELECT SUB HEAD');
        }

        $date = $request->input('expense_date');
        if (!$date || !strtotime($date)) $fail('SELECT DATE');

        $account = DB::table('expense_accounts')->find((int) $request->input('expense_account_id'));
        if (!$account) $fail('SELECT ACCOUNT NAME');

        $mode = strtoupper(trim((string) $request->input('pay_mode')));
        $allowed = DB::table('expense_account_pay_modes as ap')
            ->join('expense_pay_modes as m', 'm.id', '=', 'ap.expense_pay_mode_id')
            ->where('ap.expense_account_id', $account->id)->pluck('m.mode_name')->all();
        if (!in_array($mode, $allowed, true)) $fail('SELECT MODE');

        $amount = round((float) $request->input('amount'), 2);
        if ($amount <= 0) $fail('ENTER AMOUNT');

        return [
            'expense_hotel_id' => $hotel->id,
            'hotel_name' => $hotel->hotel_name,
            'expense_head_id' => $head->id,
            'head_name' => $head->head_name,
            'expense_sub_head_id' => $sub->id ?? null,
            'sub_head_name' => $sub->sub_head_name ?? null,
            'expense_account_id' => $account->id,
            'account_name' => $account->account_name,
            'pay_mode' => $mode,
            'room_no' => strtoupper(trim((string) $request->input('room_no'))) ?: null,
            'expense_date' => date('Y-m-d', strtotime($date)),
            'amount' => $amount,
            'remarks' => strtoupper(trim((string) $request->input('remarks'))) ?: null,
        ];
    }

    private function saveImage(Request $request): ?string
    {
        if (!$request->hasFile('image')) return null;
        $file = $request->file('image');
        $ok = $file->isValid() && in_array(strtolower($file->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf'], true);
        if (!$ok || $file->getSize() > 10 * 1024 * 1024) {
            abort(response()->json(['message' => 'IMAGE MUST BE JPG / PNG / WEBP / PDF UP TO 10 MB'], 422));
        }
        $name = 'EXP_' . date('Ymd_His') . '_' . substr(md5(uniqid('', true)), 0, 6) . '.' . strtolower($file->getClientOriginalExtension());
        return $file->storeAs('expense_images', $name, 'public');
    }

    private function userName(Request $request): ?string
    {
        $u = $request->user();
        return strtoupper((string) ($u->name ?? $u->username ?? 'ADMIN'));
    }

    public function store(Request $request)
    {
        $data = $this->input($request);
        $data['image'] = $this->saveImage($request);
        $data['user_name'] = $this->userName($request);
        $id = DB::transaction(function () use ($data) {
            if ($number = self::nextVoucherNumber()) $data['voucher_number'] = $number;
            return DB::table('expenses')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
        });
        $row = DB::table('expenses')->find($id);
        return response()->json(['message' => 'EXPENSE SAVED', 'voucher_no' => self::voucherNo($row), 'data' => $row], 201);
    }

    public function update(Request $request, $id)
    {
        $old = DB::table('expenses')->find($id);
        if (!$old || self::hiddenFrom($request, $old)) return response()->json(['message' => 'EXPENSE NOT FOUND'], 404);

        $data = $this->input($request);
        // a refund voucher's money part is changed only on the voucher (head, account, remarks, image can be changed here)
        if (!empty($old->refund_report_id) && ((float) $old->amount !== (float) $data['amount'] || $old->pay_mode !== $data['pay_mode']
            || $old->expense_date !== $data['expense_date'] || (int) $old->expense_hotel_id !== (int) $data['expense_hotel_id'])) {
            return response()->json(['message' => 'REFUND VOUCHER: CHANGE AMOUNT / MODE / DATE IN DAY TRANSACTION > VOCHER'], 422);
        }
        $image = $this->saveImage($request);
        if ($image) {
            $data['image'] = $image;
        } elseif ($request->boolean('remove_image')) {
            $data['image'] = null;
        }
        DB::table('expenses')->where('id', $id)->update($data + ['updated_at' => now()]);
        if (array_key_exists('image', $data) && $old->image) {
            Storage::disk('public')->delete($old->image);
        }
        return response()->json(['message' => 'EXPENSE UPDATED']);
    }

    public function destroy(Request $request, $id)
    {
        if (!in_array(strtolower((string) ($request->user()->role ?? '')), ['admin', 'superadmin'], true)) {
            return response()->json(['message' => 'ONLY ADMIN CAN DELETE AN EXPENSE'], 403);
        }
        $old = DB::table('expenses')->find($id);
        if (!$old || self::hiddenFrom($request, $old)) return response()->json(['message' => 'EXPENSE NOT FOUND'], 404);
        if (!empty($old->refund_report_id)) {
            return response()->json(['message' => 'REFUND VOUCHER: DELETE IT IN DAY TRANSACTION > VOCHER'], 422);
        }
        DB::transaction(function () use ($id) {
            DB::table('expenses')->where('id', $id)->delete();
            self::closeVoucherGaps();
        });
        if ($old->image) Storage::disk('public')->delete($old->image);
        return response()->json(['message' => 'EXPENSE DELETED']);
    }
}
