<?php

namespace App\Http\Controllers;

use App\Models\PersonCount;
use Illuminate\Http\Request;

class PersonCountController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(PersonCount::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'number_of_persons' => 'required|integer|unique:person_counts',
        ]);

        $personCount = PersonCount::create($validated);

        return response()->json($personCount, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(PersonCount $personCount)
    {
        return response()->json($personCount);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, PersonCount $personCount)
    {
        $validated = $request->validate([
            'number_of_persons' => 'required|integer|unique:person_counts,number_of_persons,' . $personCount->id,
        ]);

        $personCount->update($validated);

        return response()->json($personCount);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PersonCount $personCount)
    {
        $personCount->delete();
        return response()->json(['message' => 'Person Count deleted successfully']);
    }
}
