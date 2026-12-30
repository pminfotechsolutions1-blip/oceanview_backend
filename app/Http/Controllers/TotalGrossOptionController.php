<?php

namespace App\Http\Controllers;

use App\Models\TotalGrossOption;
use Illuminate\Http\Request;

class TotalGrossOptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(TotalGrossOption::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:total_gross_options',
            'is_active' => 'boolean',
        ]);

        $option = TotalGrossOption::create($validated);

        return response()->json($option, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(TotalGrossOption $totalGrossOption)
    {
        return response()->json($totalGrossOption);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, TotalGrossOption $totalGrossOption)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:total_gross_options,name,' . $totalGrossOption->id,
            'is_active' => 'boolean',
        ]);

        $totalGrossOption->update($validated);

        return response()->json($totalGrossOption);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(TotalGrossOption $totalGrossOption)
    {
        $totalGrossOption->delete();
        return response()->json(['message' => 'Total Gross option deleted successfully']);
    }
}
