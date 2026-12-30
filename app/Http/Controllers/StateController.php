<?php

namespace App\Http\Controllers;

use App\Models\State;
use Illuminate\Http\Request;

class StateController extends Controller
{
    public function index(Request $request)
    {
        $query = State::with('country');

        if ($request->has('country_id')) {
            $query->where('country_id', $request->country_id);
        }

        if ($request->has('search')) {
            $query->where('name', 'LIKE', strtoupper($request->search) . '%');
        }

        return response()->json($query->orderBy('name', 'asc')->get());
    }

    public function store(Request $request)
    {
        $request->merge(['name' => strtoupper($request->name)]);
        $validated = $request->validate([
            'country_id' => 'required|exists:countries,id',
            'name'       => 'required|string|unique:states,name,NULL,id,country_id,' . $request->country_id
        ]);

        $state = State::create($validated);
        return response()->json($state, 201);
    }

    public function show(State $state)
    {
        return response()->json($state->load('districts'));
    }

    public function update(Request $request, State $state)
    {
        $request->merge(['name' => strtoupper($request->name)]);
        $validated = $request->validate([
            'country_id' => 'required|exists:countries,id',
            'name'       => 'required|string|unique:states,name,' . $state->id . ',id,country_id,' . $request->country_id
        ]);

        $state->update($validated);
        return response()->json($state);
    }

    public function destroy(State $state)
    {
        $state->delete();
        return response()->json(['message' => 'Deleted successfully']);
    }

    public function getByCountry($countryId)
    {
        return response()->json(State::where('country_id', $countryId)->orderBy('name', 'asc')->get());
    }
}
