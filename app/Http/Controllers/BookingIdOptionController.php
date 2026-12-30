<?php

namespace App\Http\Controllers;

use App\Models\BookingIdOption;
use Illuminate\Http\Request;

class BookingIdOptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(BookingIdOption::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:booking_id_options',
            'is_active' => 'boolean',
        ]);

        $option = BookingIdOption::create($validated);

        return response()->json($option, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(BookingIdOption $bookingIdOption)
    {
        return response()->json($bookingIdOption);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, BookingIdOption $bookingIdOption)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:booking_id_options,name,' . $bookingIdOption->id,
            'is_active' => 'boolean',
        ]);

        $bookingIdOption->update($validated);

        return response()->json($bookingIdOption);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(BookingIdOption $bookingIdOption)
    {
        $bookingIdOption->delete();
        return response()->json(['message' => 'Booking ID option deleted successfully']);
    }
}
