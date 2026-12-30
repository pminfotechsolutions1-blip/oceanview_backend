<?php

namespace App\Http\Controllers;

use App\Models\FoodPlan;
use Illuminate\Http\Request;

class FoodPlanController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(FoodPlan::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'plan_name' => 'required|string|max:255|unique:food_plans',
        ]);

        $foodPlan = FoodPlan::create($validated);

        return response()->json($foodPlan, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(FoodPlan $foodPlan)
    {
        return response()->json($foodPlan);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, FoodPlan $foodPlan)
    {
        $validated = $request->validate([
            'plan_name' => 'required|string|max:255|unique:food_plans,plan_name,' . $foodPlan->id,
        ]);

        $foodPlan->update($validated);

        return response()->json($foodPlan);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(FoodPlan $foodPlan)
    {
        $foodPlan->delete();
        return response()->json(['message' => 'Food Plan deleted successfully']);
    }
}
