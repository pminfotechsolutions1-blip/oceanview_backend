<?php

namespace App\Http\Controllers;

use App\Models\District;
use Illuminate\Http\Request;

class DistrictController extends Controller
{
    public function index(Request $request)
    {
        $query = District::with('state.country');

        if ($request->has('state_id')) {
            $query->where('state_id', $request->state_id);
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
            'state_id' => 'required|exists:states,id',
            'name'     => 'required|string|unique:districts,name,NULL,id,state_id,' . $request->state_id
        ]);

        $district = District::create($validated);
        return response()->json($district, 201);
    }

    public function show(District $district)
    {
        return response()->json($district->load('state'));
    }

    public function update(Request $request, District $district)
    {
        $request->merge(['name' => strtoupper($request->name)]);
        $validated = $request->validate([
            'state_id' => 'required|exists:states,id',
            'name'     => 'required|string|unique:districts,name,' . $district->id . ',id,state_id,' . $request->state_id
        ]);

        $district->update($validated);
        return response()->json($district);
    }

    public function destroy(District $district)
    {
        $district->delete();
        return response()->json(['message' => 'Deleted successfully']);
    }

    public function getByState($stateId)
    {
        return response()->json(District::where('state_id', $stateId)->orderBy('name', 'asc')->get());
    }
}
