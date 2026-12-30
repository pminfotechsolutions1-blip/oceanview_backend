<?php

namespace App\Http\Controllers;

use App\Models\ReferenceOption;
use Illuminate\Http\Request;

class ReferenceOptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(ReferenceOption::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:reference_options',
            'is_active' => 'boolean',
        ]);

        $option = ReferenceOption::create($validated);

        return response()->json($option, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(ReferenceOption $referenceOption)
    {
        return response()->json($referenceOption);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, ReferenceOption $referenceOption)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:reference_options,name,' . $referenceOption->id,
            'is_active' => 'boolean',
        ]);

        $referenceOption->update($validated);

        return response()->json($referenceOption);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(ReferenceOption $referenceOption)
    {
        $referenceOption->delete();
        return response()->json(['message' => 'Reference option deleted successfully']);
    }
}
