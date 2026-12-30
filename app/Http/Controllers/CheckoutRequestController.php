<?php

namespace App\Http\Controllers;

use App\Models\CheckoutRequest;
use App\Models\CheckIn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CheckoutRequestController extends Controller
{
    /**
     * List all checkout requests (admin view).
     * Supports filtering by status: ?status=PENDING
     */
    public function index(Request $request)
    {
        $query = CheckoutRequest::query()->orderBy('created_at', 'desc');

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $requests = $query->get()->map(function ($item) {
            // Attach check-in details for admin reference
            $checkIn = CheckIn::find($item->check_in_id);
            $item->check_in = $checkIn;
            return $item;
        });

        return response()->json($requests);
    }

    /**
     * Create a dummy checkout request (user/FO clicks button).
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'check_in_id' => 'required|integer|exists:check_ins,id',
            'remarks' => 'nullable|string',
        ]);

        $checkIn = CheckIn::findOrFail($validated['check_in_id']);

        // Prevent duplicate PENDING requests for the same check-in
        $existing = CheckoutRequest::where('check_in_id', $checkIn->id)
            ->where('status', 'PENDING')
            ->first();

        if ($existing) {
            return response()->json([
                'error' => 'A checkout request is already pending for this check-in.',
                'existing_request' => $existing,
            ], 409);
        }

        // Don't allow if already checked out
        if (strtoupper($checkIn->status) === 'CHECKED-OUT') {
            return response()->json([
                'error' => 'This room is already checked out.',
            ], 400);
        }

        $userName = Auth::user() ? Auth::user()->name : ($request->input('requested_by') ?? 'FO');

        $checkoutRequest = CheckoutRequest::create([
            'check_in_id' => $checkIn->id,
            'reservation_id' => $checkIn->reservation_id,
            'room_number' => $checkIn->room_number,
            'guest_name' => $checkIn->check_in_guest_name,
            'guest_phone_no' => $checkIn->guest_phone_no,
            'booking_type' => $checkIn->booking_type,
            'status' => 'PENDING',
            'requested_by' => $userName,
            'requested_at' => now(),
            'remarks' => $validated['remarks'] ?? null,
        ]);

        return response()->json($checkoutRequest, 201);
    }

    /**
     * Mark a checkout request as completed (called after admin does actual checkout).
     */
    public function complete(Request $request, $id)
    {
        $checkoutRequest = CheckoutRequest::findOrFail($id);

        if ($checkoutRequest->status !== 'PENDING') {
            return response()->json([
                'error' => 'This request is already ' . strtolower($checkoutRequest->status) . '.',
            ], 400);
        }

        $adminName = Auth::user() ? Auth::user()->name : ($request->input('completed_by') ?? 'Admin');

        $checkoutRequest->update([
            'status' => 'COMPLETED',
            'completed_by' => $adminName,
            'completed_at' => now(),
        ]);

        return response()->json($checkoutRequest);
    }

    /**
     * Cancel a checkout request.
     */
    public function destroy($id)
    {
        $checkoutRequest = CheckoutRequest::findOrFail($id);

        if ($checkoutRequest->status === 'COMPLETED') {
            return response()->json([
                'error' => 'Cannot cancel a completed request.',
            ], 400);
        }

        $checkoutRequest->update(['status' => 'CANCELLED']);

        return response()->json(['message' => 'Checkout request cancelled.']);
    }
}
