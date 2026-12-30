<?php

namespace App\Http\Controllers;

use App\Models\RemarkOption;
use Illuminate\Http\Request;

class RemarkOptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(RemarkOption::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:remark_options',
            'is_active' => 'boolean',
        ]);

        $option = RemarkOption::create($validated);

        return response()->json($option, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(RemarkOption $remarkOption)
    {
        return response()->json($remarkOption);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, RemarkOption $remarkOption)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:remark_options,name,' . $remarkOption->id,
            'is_active' => 'boolean',
        ]);

        $remarkOption->update($validated);

        return response()->json($remarkOption);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(RemarkOption $remarkOption)
    {
        $remarkOption->delete();
        return response()->json(['message' => 'Remark option deleted successfully']);
    }
}
