<?php

namespace App\Http\Controllers;

use App\Models\Hotel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class HotelController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(Hotel::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'stamp' => 'nullable',
            'address' => 'required|string',
            'gst_no' => 'nullable|string|max:100',
        ]);

        if ($request->hasFile('logo')) {
            $path = $request->file('logo')->store('hotel_logos', 'public');
            $validated['logo'] = $path;
        }

        if ($request->hasFile('stamp')) {
            $stampPath = $request->file('stamp')->store('hotel_stamps', 'public');
            $validated['stamp'] = $stampPath;
        }

        $hotel = Hotel::create($validated);

        return response()->json($hotel, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Hotel $hotel)
    {
        return response()->json($hotel);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Hotel $hotel)
    {
        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'logo' => 'nullable',
            'stamp' => 'nullable',
            'address' => 'nullable|string',
            'gst_no' => 'nullable|string|max:100',
        ]);

        if ($request->hasFile('logo')) {
            // Delete old logo if exists
            if ($hotel->logo) {
                Storage::disk('public')->delete($hotel->logo);
            }
            $path = $request->file('logo')->store('hotel_logos', 'public');
            $validated['logo'] = $path;
        }

        if ($request->hasFile('stamp')) {
            // Delete old stamp if exists
            if ($hotel->stamp) {
                Storage::disk('public')->delete($hotel->stamp);
            }
            $stampPath = $request->file('stamp')->store('hotel_stamps', 'public');
            $validated['stamp'] = $stampPath;
        }

        $hotel->update($validated);

        return response()->json($hotel);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Hotel $hotel)
    {
        $hotel->delete();
        return response()->json(['message' => 'Hotel deleted successfully']);
    }
}
