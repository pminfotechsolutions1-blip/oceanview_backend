<?php

namespace App\Http\Controllers;

use App\Models\AdditionalService;
use Illuminate\Http\Request;

class AdditionalServiceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(AdditionalService::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'service_name' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'calculation_type' => 'nullable|string|max:255',
            'account_name' => 'nullable|string|max:255',
        ]);

        $service = AdditionalService::create($validated);

        return response()->json($service, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(AdditionalService $additionalService)
    {
        return response()->json($additionalService);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, AdditionalService $additionalService)
    {
        $validated = $request->validate([
            'service_name' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'calculation_type' => 'nullable|string|max:255',
            'account_name' => 'nullable|string|max:255',
        ]);

        $additionalService->update($validated);

        return response()->json($additionalService);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(AdditionalService $additionalService)
    {
        $additionalService->delete();
        return response()->json(['message' => 'Additional service deleted successfully']);
    }
}
