<?php

namespace App\Http\Controllers;

use App\Models\VisitingPurpose;
use Illuminate\Http\Request;

class VisitingPurposeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(VisitingPurpose::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'visiting_purpose' => 'required|string|unique:visiting_purposes,visiting_purpose'
        ]);

        $visitingPurpose = VisitingPurpose::create($validated);
        return response()->json($visitingPurpose, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(VisitingPurpose $visitingPurpose)
    {
        return response()->json($visitingPurpose);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, VisitingPurpose $visitingPurpose)
    {
        $validated = $request->validate([
            'visiting_purpose' => 'required|string|unique:visiting_purposes,visiting_purpose,' . $visitingPurpose->id
        ]);

        $visitingPurpose->update($validated);
        return response()->json($visitingPurpose);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(VisitingPurpose $visitingPurpose)
    {
        $visitingPurpose->delete();
        return response()->json(['message' => 'Deleted successfully']);
    }
}
