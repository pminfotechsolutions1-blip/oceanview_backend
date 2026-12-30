<?php

namespace App\Http\Controllers;

use App\Models\StockInItem;
use App\Models\StockItem;
use App\Models\StockSale;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Stock sales (water bottles, cool drinks...) and the stock balance (stock in - sold).
 */
class StockSaleController extends Controller
{
    public function index(Request $request)
    {
        [$from, $to] = $this->range($request);

        $q = StockSale::whereBetween('sale_date', [$from, $to]);
        if ($request->filled('stock_item_id')) {
            $q->where('stock_item_id', $request->input('stock_item_id'));
        }
        // beverages of one stay (dashboard room panel): all dates of that check-in
        if ($request->filled('check_in_id')) {
            $q = StockSale::where('check_in_id', $request->input('check_in_id'));
        }
        $sales = $q->orderByDesc('sale_date')->orderByDesc('id')->get();

        $byItem = $sales->groupBy('item_name')->map(fn ($g, $name) => [
            'item_name' => $name,
            'qty' => (int) $g->sum('qty'),
            'amount' => round((float) $g->sum('amount'), 2),
        ])->sortKeys()->values();

        $byPayMode = $sales->groupBy(fn ($s) => $s->pay_mode ?: '-')->map(fn ($g, $mode) => [
            'pay_mode' => $mode,
            'qty' => (int) $g->sum('qty'),
            'amount' => round((float) $g->sum('amount'), 2),
        ])->sortKeys()->values();

        return response()->json([
            'success' => true,
            'from_date' => $from,
            'to_date' => $to,
            'summary' => [
                'sales' => $sales->count(),
                'total_qty' => (int) $sales->sum('qty'),
                'total_amount' => round((float) $sales->sum('amount'), 2),
                'by_item' => $byItem,
                'by_pay_mode' => $byPayMode,
            ],
            'data' => $sales,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        return DB::transaction(function () use ($data, $request) {
            $item = StockItem::lockForUpdate()->findOrFail($data['stock_item_id']);
            $available = $this->available($item->id);
            if ($data['qty'] > $available) {
                return response()->json(['message' => "Only {$available} {$item->item_name} in stock."], 422);
            }

            // rate is not editable: a new sale always uses the item master price
            $data['rate'] = null;
            // a free item (price 0) needs no pay mode: saved as COMPLIMENTARY
            if ((float) $item->price <= 0) {
                $data['pay_mode'] = 'COMPLIMENTARY';
            }
            $sale = StockSale::create($this->fill($data, $item) + ['user_name' => $this->userName($request)]);

            return response()->json($sale, 201);
        });
    }

    public function update(Request $request, StockSale $stockSale)
    {
        $isAdmin = $this->isAdmin($request);
        // a user may edit only a PENDING beverage of a room (dashboard Beverages); anything else only admin
        if (!$isAdmin && (empty($stockSale->check_in_id) || strtoupper((string) $stockSale->pay_mode) !== 'PENDING')) {
            return response()->json(['message' => 'Only a PENDING sale can be edited.'], 403);
        }
        $data = $this->validated($request);
        if (!$isAdmin) {
            $data['sale_date'] = Carbon::parse($stockSale->sale_date)->format('Y-m-d'); // a user cannot move the date
        }

        return DB::transaction(function () use ($data, $stockSale) {
            $item = StockItem::lockForUpdate()->findOrFail($data['stock_item_id']);
            // this sale's own qty goes back to stock before checking
            $available = $this->available($item->id) + ($stockSale->stock_item_id == $item->id ? $stockSale->qty : 0);
            if ($data['qty'] > $available) {
                return response()->json(['message' => "Only {$available} {$item->item_name} in stock."], 422);
            }

            $data['rate'] = null; // rate is not editable: the item master price
            if ((float) $item->price <= 0) {
                $data['pay_mode'] = 'COMPLIMENTARY';
            }
            // a PENDING sale now paid: counted on the day / shift the money is received
            $collected = strtoupper((string) $stockSale->pay_mode) === 'PENDING'
                && in_array(strtoupper((string) ($data['pay_mode'] ?? '')), ['CASH', 'UPI', 'CARD']);
            $now = Carbon::now('Asia/Kolkata');
            if ($collected) {
                $data['sale_date'] = $now->format('Y-m-d');
            }

            $stockSale->fill($this->fill($data, $item));
            if ($collected) {
                $stockSale->created_at = $now->copy()->timezone(config('app.timezone'));
            }
            $stockSale->save();

            return response()->json($stockSale->fresh());
        });
    }

    /**
     * Complimentary water bottle given at check-in (company setting "Complimentary Water Bottle" = YES):
     * one bottle, amount 0, taken out of stock. Only once per check-in.
     */
    public function complimentary(Request $request)
    {
        $data = $request->validate([
            'check_in_id' => 'nullable|integer',
            'room_number' => 'nullable|string|max:50',
            'guest_name' => 'nullable|string|max:255',
            'company_name' => 'nullable|string|max:255',
        ]);

        $item = $this->waterBottleItem();
        if (!$item) {
            return response()->json(['message' => 'Water bottle item not found in Stock Items master.'], 422);
        }

        return DB::transaction(function () use ($data, $item, $request) {
            if (!empty($data['check_in_id'])) {
                $already = StockSale::where('check_in_id', $data['check_in_id'])->where('pay_mode', 'COMPLIMENTARY')->first();
                if ($already) {
                    return response()->json($already);
                }
            }

            StockItem::lockForUpdate()->find($item->id);
            if ($this->available($item->id) < 1) {
                return response()->json(['message' => "No {$item->item_name} in stock."], 422);
            }

            $room = trim((string) ($data['room_number'] ?? ''));
            $guest = strtoupper(trim((string) ($data['guest_name'] ?? '')));
            $remarks = 'CHECK-IN' . ($room !== '' ? " ROOM {$room}" : '') . ($guest !== '' ? " ({$guest})" : '')
                . (!empty($data['company_name']) ? ' - ' . strtoupper($data['company_name']) : '');

            $sale = StockSale::create([
                'sale_date' => Carbon::now('Asia/Kolkata')->format('Y-m-d'),
                'stock_item_id' => $item->id,
                'check_in_id' => $data['check_in_id'] ?? null,
                'item_name' => $item->item_name,
                'qty' => 1,
                'rate' => 0,
                'amount' => 0,
                'room_number' => $room ?: null,
                'guest_name' => $guest ?: null,
                'pay_mode' => 'COMPLIMENTARY',
                'remarks' => substr($remarks, 0, 255),
                'user_name' => $this->userName($request),
            ]);

            return response()->json($sale, 201);
        });
    }

    /** Stock of the water bottle item, for the check-in complimentary prompt. */
    public function waterBottle()
    {
        $item = $this->waterBottleItem();

        return response()->json([
            'item' => $item,
            'available' => $item ? $this->available($item->id) : 0,
        ]);
    }

    /**
     * The stock item used as the complimentary water bottle, matched by name:
     * a COMPLIMENTARY / CP item first (e.g. "CP WATAR BOTTLE"), then a free (price 0) bottle, else any BOTTLE, else WATER / WATAR.
     */
    private function waterBottleItem(): ?StockItem
    {
        $water = fn ($q) => $q->where(fn ($w) => $w->where('item_name', 'like', '%BOTTLE%')->orWhere('item_name', 'like', '%BOTEL%')
            ->orWhere('item_name', 'like', '%WATER%')->orWhere('item_name', 'like', '%WATAR%'));

        return StockItem::where('item_name', 'like', '%COMPLIMENTARY%')->orderByRaw("item_name LIKE '%BOTTLE%' DESC")->orderBy('id')->first()
            ?: $water(StockItem::where(fn ($w) => $w->where('item_name', 'like', 'CP %')->orWhere('item_name', 'like', 'CP-%')))->orderBy('id')->first()
            ?: $water(StockItem::where('price', '<=', 0))->orderBy('id')->first()
            ?: StockItem::where('item_name', 'like', '%BOTTLE%')->orderBy('id')->first()
            ?: StockItem::where('item_name', 'like', '%WATER%')->orWhere('item_name', 'like', '%WATAR%')->orderBy('id')->first();
    }

    /**
     * A PENDING beverage paid later (any user): pay mode becomes CASH / UPI and the sale moves to now,
     * so the money is counted in the shift / day it is received.
     */
    public function collect(Request $request, StockSale $stockSale)
    {
        $data = $request->validate(['pay_mode' => 'required|in:CASH,UPI']);
        if (strtoupper((string) $stockSale->pay_mode) !== 'PENDING') {
            return response()->json(['message' => 'Only a PENDING sale can be collected.'], 422);
        }

        $now = Carbon::now('Asia/Kolkata');
        $stockSale->pay_mode = $data['pay_mode'];
        $stockSale->sale_date = $now->format('Y-m-d');
        $stockSale->created_at = $now->copy()->timezone(config('app.timezone'));
        $stockSale->remarks = substr(trim(($stockSale->remarks ? $stockSale->remarks . ' | ' : '') . 'PENDING COLLECTED BY ' . $this->userName($request)), 0, 255);
        $stockSale->save();

        return response()->json($stockSale->fresh());
    }

    /**
     * Day Amount Transactions -> edit a beverages row: change only its pay mode (CASH / UPI / CARD)
     * and, for UPI, the account (MARINA / KAMALA ...). Item, qty, amount and date stay as they are.
     */
    public function payMode(Request $request, StockSale $stockSale)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can edit a beverages payment.'], 403);
        }
        $data = $request->validate([
            'pay_mode' => 'required|in:CASH,UPI,CARD',
            'account_name' => 'nullable|string|max:255',
        ]);
        if (!in_array(strtoupper((string) $stockSale->pay_mode), ['CASH', 'UPI', 'CARD'])) {
            return response()->json(['message' => 'Only a paid (Cash / UPI / Card) beverage can be changed here.'], 422);
        }

        $stockSale->pay_mode = $data['pay_mode'];
        // UPI: the chosen account (empty -> the Masters -> Beverages account, set by the model)
        $stockSale->account_name = $data['pay_mode'] === 'UPI' ? (trim((string) ($data['account_name'] ?? '')) ?: null) : null;
        $stockSale->save();

        return response()->json($stockSale->fresh());
    }

    public function destroy(Request $request, StockSale $stockSale)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can delete a sale.'], 403);
        }
        $stockSale->delete();

        return response()->json(['message' => 'Sale deleted successfully']);
    }

    /**
     * Stock balance of every item: all-time in / sold / balance, plus the in / sold of the selected period.
     */
    public function balance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $inAll = StockInItem::selectRaw('stock_item_id, SUM(qty) qty, SUM(amount) amount')->groupBy('stock_item_id')->get()->keyBy('stock_item_id');
        $soldAll = StockSale::selectRaw('stock_item_id, SUM(qty) qty, SUM(amount) amount')->groupBy('stock_item_id')->get()->keyBy('stock_item_id');
        $inPeriod = StockInItem::join('stock_ins', 'stock_ins.id', '=', 'stock_in_items.stock_in_id')
            ->whereBetween('stock_ins.entry_date', [$from, $to])
            ->selectRaw('stock_item_id, SUM(qty) qty, SUM(amount) amount')->groupBy('stock_item_id')->get()->keyBy('stock_item_id');
        $soldPeriod = StockSale::whereBetween('sale_date', [$from, $to])
            ->selectRaw('stock_item_id, SUM(qty) qty, SUM(amount) amount')->groupBy('stock_item_id')->get()->keyBy('stock_item_id');

        $rows = StockItem::orderBy('item_name')->get()->map(function ($item) use ($inAll, $soldAll, $inPeriod, $soldPeriod) {
            $in = (int) ($inAll[$item->id]->qty ?? 0);
            $sold = (int) ($soldAll[$item->id]->qty ?? 0);
            return [
                'stock_item_id' => $item->id,
                'item_name' => $item->item_name,
                'price' => (float) $item->price,
                'total_in' => $in,
                'total_purchase_amount' => round((float) ($inAll[$item->id]->amount ?? 0), 2),
                'total_sold' => $sold,
                'total_sale_amount' => round((float) ($soldAll[$item->id]->amount ?? 0), 2),
                'balance' => $in - $sold,
                'period_in' => (int) ($inPeriod[$item->id]->qty ?? 0),
                'period_sold' => (int) ($soldPeriod[$item->id]->qty ?? 0),
                'period_sale_amount' => round((float) ($soldPeriod[$item->id]->amount ?? 0), 2),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'from_date' => $from,
            'to_date' => $to,
            'data' => $rows,
        ]);
    }

    /**
     * Beverages Stock-Sales-Balance report of a month (default: this month) up to a date (default: today), per item:
     * In Stock = opening (balance carried from before the month) + stock in of the month,
     * Month Sales and Today Sales (qty, UPI, Cash, Pending, T-Amt), and Stock Balance (qty, amt).
     * Amounts follow the sheet: balance amt = pay amt - sales amt (opening amt likewise carried).
     */
    public function report(Request $request)
    {
        $now = Carbon::now('Asia/Kolkata');
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('month')) ? $request->input('month') : $now->format('Y-m');
        $from = Carbon::parse($month . '-01')->format('Y-m-d');
        $monthEnd = Carbon::parse($from)->endOfMonth()->format('Y-m-d');
        $date = $request->input('date') ? Carbon::parse($request->input('date'))->format('Y-m-d') : $now->format('Y-m-d');
        // the date must lie in the month: a past month runs to its last day, a future one to its first
        $to = min(max($date, $from), $monthEnd);
        // FROM / TO filter (custom period) instead of month + date
        if ($request->filled('from_date')) {
            $from = Carbon::parse($request->input('from_date'))->format('Y-m-d');
            $to = $request->filled('to_date') ? Carbon::parse($request->input('to_date'))->format('Y-m-d') : $from;
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
        }

        $inSum = fn ($q) => $q->join('stock_ins', 'stock_ins.id', '=', 'stock_in_items.stock_in_id')
            ->selectRaw('stock_item_id, SUM(qty) qty, SUM(amount) amount')->groupBy('stock_item_id')->get()->keyBy('stock_item_id');
        $inBefore = $inSum(StockInItem::where('stock_ins.entry_date', '<', $from));
        $inMonth = $inSum(StockInItem::whereBetween('stock_ins.entry_date', [$from, $to]));
        $soldBefore = StockSale::where('sale_date', '<', $from)
            ->selectRaw('stock_item_id, SUM(qty) qty, SUM(amount) amount')->groupBy('stock_item_id')->get()->keyBy('stock_item_id');
        $monthSales = StockSale::whereBetween('sale_date', [$from, $to])->get()->groupBy('stock_item_id');

        $sales = function ($rows) {
            $mode = fn (array $modes) => round((float) $rows->filter(fn ($r) => in_array(strtoupper((string) $r->pay_mode), $modes))->sum('amount'), 2);
            return [
                'qty' => (int) $rows->sum('qty'),
                'upi' => $mode(['UPI', 'CARD']),
                'cash' => $mode(['CASH']),
                'pending' => $mode(['PENDING']),
                'amount' => round((float) $rows->sum('amount'), 2),
            ];
        };

        $rows = StockItem::orderBy('id')->get()->map(function ($item) use ($inBefore, $inMonth, $soldBefore, $monthSales, $sales, $to) {
            $openQty = (int) ($inBefore[$item->id]->qty ?? 0) - (int) ($soldBefore[$item->id]->qty ?? 0);
            $openAmt = round((float) ($inBefore[$item->id]->amount ?? 0) - (float) ($soldBefore[$item->id]->amount ?? 0), 2);
            $inQty = (int) ($inMonth[$item->id]->qty ?? 0);
            $inAmt = round((float) ($inMonth[$item->id]->amount ?? 0), 2);
            $m = $monthSales[$item->id] ?? collect();
            $month = $sales($m);
            $today = $sales($m->filter(fn ($s) => Carbon::parse($s->sale_date)->format('Y-m-d') === $to));

            return [
                'stock_item_id' => $item->id,
                'item_name' => $item->item_name,
                'opening_qty' => $openQty,
                'in_qty' => $inQty,
                'stock_qty' => $openQty + $inQty,
                'stock_amount' => round($openAmt + $inAmt, 2),
                'month' => $month,
                'today' => $today,
                'balance_qty' => $openQty + $inQty - $month['qty'],
                'balance_amount' => round($openAmt + $inAmt - $month['amount'], 2),
            ];
        })->filter(fn ($r) => $r['stock_qty'] || $r['month']['qty'])->values();

        return response()->json(['success' => true, 'month' => $month, 'from_date' => $from, 'to_date' => $to, 'data' => $rows]);
    }

    private function available(int $itemId): int
    {
        return (int) StockInItem::where('stock_item_id', $itemId)->sum('qty')
            - (int) StockSale::where('stock_item_id', $itemId)->sum('qty');
    }

    private function fill(array $data, StockItem $item): array
    {
        $rate = isset($data['rate']) && $data['rate'] !== null ? (float) $data['rate'] : (float) $item->price;

        // a sale entered from a room on the dashboard is tied to that check-in (kept as is on an edit that leaves it out)
        $extra = array_key_exists('check_in_id', $data) ? ['check_in_id' => $data['check_in_id']] : [];

        return $extra + [
            'sale_date' => $data['sale_date'],
            'stock_item_id' => $item->id,
            'item_name' => $item->item_name,
            'qty' => (int) $data['qty'],
            'rate' => round($rate, 2),
            'amount' => round($rate * (int) $data['qty'], 2),
            'room_number' => $data['room_number'] ?? null,
            'guest_name' => isset($data['guest_name']) ? strtoupper(trim($data['guest_name'])) : null,
            'pay_mode' => isset($data['pay_mode']) ? strtoupper($data['pay_mode']) : null,
            'remarks' => $data['remarks'] ?? null,
        ];
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'sale_date' => 'required|date',
            'stock_item_id' => 'required|integer|exists:stock_items,id',
            'qty' => 'required|integer|min:1',
            'rate' => 'nullable|numeric|min:0',
            'room_number' => 'nullable|string|max:50',
            'guest_name' => 'nullable|string|max:255',
            'pay_mode' => 'nullable|string|max:50',
            'remarks' => 'nullable|string|max:255',
            'check_in_id' => 'nullable|integer',
        ], [
            'stock_item_id.required' => 'Select the item.',
            'qty.min' => 'Qty must be at least 1.',
        ]);
        $data['sale_date'] = Carbon::parse($data['sale_date'])->format('Y-m-d');

        // only admin / super admin may pick the sale date; others always sell on today's date
        if (!$this->isAdmin($request)) {
            $data['sale_date'] = Carbon::now('Asia/Kolkata')->format('Y-m-d');
        }

        return $data;
    }

    private function range(Request $request): array
    {
        $today = Carbon::now('Asia/Kolkata')->format('Y-m-d');
        $from = $request->input('from_date') ?: $today;
        $to = $request->input('to_date') ?: $from;

        return $from > $to ? [$to, $from] : [$from, $to];
    }

    private function isAdmin(Request $request): bool
    {
        $role = str_replace([' ', '_'], '', strtolower(trim((string) ($request->user()->role ?? ''))));

        return in_array($role, ['admin', 'superadmin']);
    }

    private function userName(Request $request): ?string
    {
        $user = $request->user();
        $name = $user ? ($user->username ?: $user->name) : null;

        return $name ? strtoupper(trim($name)) : null;
    }
}
