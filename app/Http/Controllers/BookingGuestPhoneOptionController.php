<?php

namespace App\Http\Controllers;

use App\Models\BookingGuestPhoneOption;
use Illuminate\Http\Request;

class BookingGuestPhoneOptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(BookingGuestPhoneOption::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:booking_guest_phone_options',
            'is_active' => 'boolean',
        ]);

        $option = BookingGuestPhoneOption::create($validated);

        return response()->json($option, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(BookingGuestPhoneOption $bookingGuestPhoneOption)
    {
        return response()->json($bookingGuestPhoneOption);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, BookingGuestPhoneOption $bookingGuestPhoneOption)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:booking_guest_phone_options,name,' . $bookingGuestPhoneOption->id,
            'is_active' => 'boolean',
        ]);

        $bookingGuestPhoneOption->update($validated);

        return response()->json($bookingGuestPhoneOption);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(BookingGuestPhoneOption $bookingGuestPhoneOption)
    {
        $bookingGuestPhoneOption->delete();
        return response()->json(['message' => 'Booking guest phone option deleted successfully']);
    }
}
