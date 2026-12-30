<?php

namespace App\Http\Controllers;

use App\Models\BookingIdCode;
use Illuminate\Http\Request;

class BookingIdCodeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(BookingIdCode::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:255|unique:booking_id_codes',
            'is_active' => 'boolean',
        ]);

        $bookingIdCode = BookingIdCode::create($validated);

        return response()->json($bookingIdCode, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(BookingIdCode $bookingIdCode)
    {
        return response()->json($bookingIdCode);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, BookingIdCode $bookingIdCode)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:255|unique:booking_id_codes,code,' . $bookingIdCode->id,
            'is_active' => 'boolean',
        ]);

        $bookingIdCode->update($validated);

        return response()->json($bookingIdCode);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(BookingIdCode $bookingIdCode)
    {
        $bookingIdCode->delete();
        return response()->json(['message' => 'Booking ID code deleted successfully']);
    }
}
