<?php

namespace App\Http\Controllers;

use App\Models\BookingType;
use Illuminate\Http\Request;

class BookingTypeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(BookingType::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'type_name' => 'required|string|max:255|unique:booking_types',
        ]);

        $bookingType = BookingType::create($validated);

        return response()->json($bookingType, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(BookingType $bookingType)
    {
        return response()->json($bookingType);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, BookingType $bookingType)
    {
        $validated = $request->validate([
            'type_name' => 'required|string|max:255|unique:booking_types,type_name,' . $bookingType->id,
        ]);

        $bookingType->update($validated);

        return response()->json($bookingType);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(BookingType $bookingType)
    {
        $bookingType->delete();
        return response()->json(['message' => 'Booking Type deleted successfully']);
    }
}
