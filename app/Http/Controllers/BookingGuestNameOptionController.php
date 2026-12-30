<?php

namespace App\Http\Controllers;

use App\Models\BookingGuestNameOption;
use Illuminate\Http\Request;

class BookingGuestNameOptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(BookingGuestNameOption::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:booking_guest_name_options',
            'is_active' => 'boolean',
        ]);

        $option = BookingGuestNameOption::create($validated);

        return response()->json($option, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(BookingGuestNameOption $bookingGuestNameOption)
    {
        return response()->json($bookingGuestNameOption);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, BookingGuestNameOption $bookingGuestNameOption)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:booking_guest_name_options,name,' . $bookingGuestNameOption->id,
            'is_active' => 'boolean',
        ]);

        $bookingGuestNameOption->update($validated);

        return response()->json($bookingGuestNameOption);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(BookingGuestNameOption $bookingGuestNameOption)
    {
        $bookingGuestNameOption->delete();
        return response()->json(['message' => 'Booking guest name option deleted successfully']);
    }
}
