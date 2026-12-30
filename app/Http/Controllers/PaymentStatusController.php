<?php

namespace App\Http\Controllers;

use App\Models\PaymentStatus;
use Illuminate\Http\Request;

class PaymentStatusController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(PaymentStatus::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'status_name' => 'required|string|max:255|unique:payment_statuses',
        ]);

        $paymentStatus = PaymentStatus::create($validated);

        return response()->json($paymentStatus, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(PaymentStatus $paymentStatus)
    {
        return response()->json($paymentStatus);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, PaymentStatus $paymentStatus)
    {
        $validated = $request->validate([
            'status_name' => 'required|string|max:255|unique:payment_statuses,status_name,' . $paymentStatus->id,
        ]);

        $paymentStatus->update($validated);

        return response()->json($paymentStatus);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PaymentStatus $paymentStatus)
    {
        $paymentStatus->delete();
        return response()->json(['message' => 'Payment Status deleted successfully']);
    }
}
