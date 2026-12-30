<?php

namespace App\Http\Controllers;

use App\Models\StockItem;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Stock items master (e.g. WATER BOTTLE): item name and selling price.
 */
class StockItemController extends Controller
{
    public function index()
    {
        return response()->json(StockItem::orderBy('item_name')->get());
    }

    public function store(Request $request)
    {
        $request->merge(['item_name' => strtoupper(trim((string) $request->input('item_name')))]);
        $validated = $request->validate([
            'item_name' => 'required|string|max:255|unique:stock_items,item_name',
            'price' => 'required|numeric|min:0',
        ], [
            'item_name.unique' => 'This item already exists.',
        ]);

        return response()->json(StockItem::create($validated), 201);
    }

    public function show(StockItem $stockItem)
    {
        return response()->json($stockItem);
    }

    public function update(Request $request, StockItem $stockItem)
    {
        $request->merge(['item_name' => strtoupper(trim((string) $request->input('item_name')))]);
        $validated = $request->validate([
            'item_name' => ['required', 'string', 'max:255', Rule::unique('stock_items', 'item_name')->ignore($stockItem->id)],
            'price' => 'required|numeric|min:0',
        ], [
            'item_name.unique' => 'This item already exists.',
        ]);

        $stockItem->update($validated);

        return response()->json($stockItem);
    }

    public function destroy(StockItem $stockItem)
    {
        $stockItem->delete();

        return response()->json(['message' => 'Stock item deleted successfully']);
    }
}
