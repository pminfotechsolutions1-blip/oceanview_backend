<?php

namespace App\Http\Controllers;

use App\Models\OtaCommissionStructure;
use Illuminate\Http\Request;

class OtaCommissionStructureController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(OtaCommissionStructure::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:ota_commission_structures',
            'value' => 'required|numeric|min:0|max:100',
        ]);

        $otaCommissionStructure = OtaCommissionStructure::create($validated);

        return response()->json($otaCommissionStructure, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(OtaCommissionStructure $otaCommissionStructure)
    {
        return response()->json($otaCommissionStructure);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, OtaCommissionStructure $otaCommissionStructure)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:ota_commission_structures,name,' . $otaCommissionStructure->id,
            'value' => 'required|numeric|min:0|max:100',
        ]);

        $otaCommissionStructure->update($validated);

        return response()->json($otaCommissionStructure);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(OtaCommissionStructure $otaCommissionStructure)
    {
        $otaCommissionStructure->delete();
        return response()->json(['message' => 'OTA Commission Structure deleted successfully']);
    }
}
