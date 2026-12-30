<?php

namespace App\Http\Controllers;

use App\Models\Citizenship;
use Illuminate\Http\Request;

class CitizenshipController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(Citizenship::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'citizenship' => 'required|string|unique:citizenships,citizenship'
        ]);

        $citizenship = Citizenship::create($validated);
        return response()->json($citizenship, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Citizenship $citizenship)
    {
        return response()->json($citizenship);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Citizenship $citizenship)
    {
        $validated = $request->validate([
            'citizenship' => 'required|string|unique:citizenships,citizenship,' . $citizenship->id
        ]);

        $citizenship->update($validated);
        return response()->json($citizenship);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Citizenship $citizenship)
    {
        $citizenship->delete();
        return response()->json(['message' => 'Deleted successfully']);
    }
}
