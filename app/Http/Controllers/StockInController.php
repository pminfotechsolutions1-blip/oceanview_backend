<?php

namespace App\Http\Controllers;

use App\Models\StockIn;
use App\Models\StockItem;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Stock In entries: how many units of each stock item (water bottles, cool drinks...) came in, and the amount paid.
 */
class StockInController extends Controller
{
    public function index(Request $request)
    {
        $today = Carbon::now('Asia/Kolkata')->format('Y-m-d');
        $from = $request->input('from_date') ?: $today;
        $to = $request->input('to_date') ?: $from;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $entries = StockIn::with('items')
            ->whereBetween('entry_date', [$from, $to])
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'success' => true,
            'from_date' => $from,
            'to_date' => $to,
            'summary' => [
                'entries' => $entries->count(),
                'total_qty' => (int) $entries->sum('total_qty'),
                'total_amount' => round((float) $entries->sum('total_amount'), 2),
            ],
            'data' => $entries,
        ]);
    }

    public function show(StockIn $stockIn)
    {
        return response()->json($stockIn->load('items'));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $entry = DB::transaction(function () use ($data, $request) {
            $entry = StockIn::create([
                'entry_date' => $data['entry_date'],
                'remarks' => $data['remarks'] ?? null,
                'user_name' => $this->userName($request),
            ]);
            $this->saveItems($entry, $data['items']);
            return $entry;
        });

        return response()->json($entry->load('items'), 201);
    }

    public function update(Request $request, StockIn $stockIn)
    {
        // users see stock in entries (Beverages page) but only admin / super admin may change them
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can edit a stock in entry.'], 403);
        }
        $data = $this->validated($request);

        try {
            DB::transaction(function () use ($data, $stockIn) {
                $itemIds = $stockIn->items()->pluck('stock_item_id')->all();
                $stockIn->update([
                    'entry_date' => $data['entry_date'],
                    'remarks' => $data['remarks'] ?? null,
                ]);
                $stockIn->items()->delete();
                $this->saveItems($stockIn, $data['items']);
                $this->assertNoNegativeStock($itemIds);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($stockIn->fresh()->load('items'));
    }

    public function destroy(Request $request, StockIn $stockIn)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can delete a stock in entry.'], 403);
        }
        try {
            DB::transaction(function () use ($stockIn) {
                $itemIds = $stockIn->items()->pluck('stock_item_id')->all();
                $stockIn->delete(); // items are removed by the foreign key cascade
                $this->assertNoNegativeStock($itemIds);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Stock in entry deleted successfully']);
    }

    /** Editing / deleting a stock-in must not leave less stock than was already sold. */
    private function assertNoNegativeStock(array $itemIds): void
    {
        foreach (array_unique(array_filter($itemIds)) as $id) {
            $in = (int) \App\Models\StockInItem::where('stock_item_id', $id)->sum('qty');
            $sold = (int) \App\Models\StockSale::where('stock_item_id', $id)->sum('qty');
            if ($in < $sold) {
                $name = StockItem::where('id', $id)->value('item_name');
                throw new \RuntimeException("Cannot change: {$sold} {$name} already sold, stock in would be only {$in}.");
            }
        }
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'entry_date' => 'required|date',
            'remarks' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.stock_item_id' => 'required|integer|exists:stock_items,id',
            'items.*.qty' => 'required|integer|min:1',
            'items.*.amount' => 'required|numeric|min:0',
        ], [
            'items.required' => 'Add at least one item.',
            'items.min' => 'Add at least one item.',
            'items.*.stock_item_id.required' => 'Select the item in every row.',
            'items.*.stock_item_id.exists' => 'Selected item not found in Stock Items master.',
            'items.*.qty.min' => 'Qty must be at least 1.',
        ]);
        $data['entry_date'] = Carbon::parse($data['entry_date'])->format('Y-m-d');

        return $data;
    }

    private function saveItems(StockIn $entry, array $items): void
    {
        $names = StockItem::whereIn('id', array_column($items, 'stock_item_id'))->pluck('item_name', 'id');
        $totalQty = 0;
        $totalAmount = 0;

        foreach ($items as $line) {
            $qty = (int) $line['qty'];
            $amount = round((float) $line['amount'], 2);
            $entry->items()->create([
                'stock_item_id' => $line['stock_item_id'],
                'item_name' => $names[$line['stock_item_id']] ?? '',
                'qty' => $qty,
                'amount' => $amount,
            ]);
            $totalQty += $qty;
            $totalAmount += $amount;
        }

        $entry->update(['total_qty' => $totalQty, 'total_amount' => round($totalAmount, 2)]);
    }

    private function userName(Request $request): ?string
    {
        $user = $request->user();
        $name = $user ? ($user->username ?: $user->name) : null;

        return $name ? strtoupper(trim($name)) : null;
    }

    private function isAdmin(Request $request): bool
    {
        $role = str_replace([' ', '_'], '', strtolower(trim((string) ($request->user()->role ?? ''))));

        return in_array($role, ['admin', 'superadmin']);
    }
}
