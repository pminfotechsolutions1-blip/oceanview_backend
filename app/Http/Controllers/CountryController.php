<?php

namespace App\Http\Controllers;

use App\Models\Country;
use Illuminate\Http\Request;

class CountryController extends Controller
{
    public function index(Request $request)
    {
        $query = Country::query();
        
        if ($request->has('search')) {
            $query->where('name', 'LIKE', strtoupper($request->search) . '%');
        }

        return response()->json($query->orderBy('name', 'asc')->get());
    }

    public function store(Request $request)
    {
        $request->merge(['name' => strtoupper($request->name)]);
        $validated = $request->validate([
            'name' => 'required|string|unique:countries,name',
            'code' => 'nullable|string'
        ]);

        $country = Country::create($validated);
        return response()->json($country, 201);
    }

    public function show(Country $country)
    {
        return response()->json($country->load('states'));
    }

    public function update(Request $request, Country $country)
    {
        $request->merge(['name' => strtoupper($request->name)]);
        $validated = $request->validate([
            'name' => 'required|string|unique:countries,name,' . $country->id,
            'code' => 'nullable|string'
        ]);

        $country->update($validated);
        return response()->json($country);
    }

    public function destroy(Country $country)
    {
        $country->delete();
        return response()->json(['message' => 'Deleted successfully']);
    }
}
