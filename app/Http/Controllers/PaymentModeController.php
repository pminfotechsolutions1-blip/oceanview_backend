<?php

namespace App\Http\Controllers;

use App\Models\PaymentMode;
use Illuminate\Http\Request;

class PaymentModeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $companyName = $request->get('company_name');
        $bookingType = $request->get('booking_type') ?? $request->get('booking_types');
        $roomType    = $request->get('room_type') ?? $request->get('room_types');
        $foodPlan    = $request->get('food_plan') ?? $request->get('breakfast_plans') ?? $request->get('breakfast_plan');

        if ($companyName) {
            $cleanName = strtolower(str_replace(' ', '', $companyName));
            $query = \App\Models\CompanyMaster::whereRaw("LOWER(REPLACE(company_name, ' ', '')) = ?", [$cleanName]);

            if (!empty($bookingType)) {
                $cleanBT = strtolower(str_replace(' ', '', $bookingType));
                $query->where(function($q) use ($cleanBT, $bookingType) {
                    $q->whereRaw("LOWER(REPLACE(booking_type, ' ', '')) = ?", [$cleanBT])
                      ->orWhereRaw("LOWER(REPLACE(booking_types, ' ', '')) = ?", [$cleanBT])
                      ->orWhere('booking_types', 'LIKE', '%' . $bookingType . '%');
                });
            }

            if (!empty($roomType)) {
                $cleanRT = strtolower(str_replace(' ', '', $roomType));
                $query->where(function($q) use ($cleanRT, $roomType) {
                    $q->whereRaw("LOWER(REPLACE(room_type, ' ', '')) = ?", [$cleanRT])
                      ->orWhereRaw("LOWER(REPLACE(room_types, ' ', '')) = ?", [$cleanRT])
                      ->orWhere('room_types', 'LIKE', '%' . $roomType . '%');
                });
            }

            if (!empty($foodPlan)) {
                $cleanFP = strtolower(str_replace(' ', '', $foodPlan));
                $query->where(function($q) use ($cleanFP, $foodPlan) {
                    $q->whereRaw("LOWER(REPLACE(food_plan, ' ', '')) = ?", [$cleanFP])
                      ->orWhereRaw("LOWER(REPLACE(breakfast_plans, ' ', '')) = ?", [$cleanFP])
                      ->orWhere('breakfast_plans', 'LIKE', '%' . $foodPlan . '%');
                });
            }

            $master = $query->first();

            // Fallback strategy: if exact match with all filters returned nothing, try without food_plan, then without room_type, then company_name alone
            if (!$master && !empty($foodPlan)) {
                $fallbackQuery = \App\Models\CompanyMaster::whereRaw("LOWER(REPLACE(company_name, ' ', '')) = ?", [$cleanName]);
                if (!empty($bookingType)) {
                    $cleanBT = strtolower(str_replace(' ', '', $bookingType));
                    $fallbackQuery->where(function($q) use ($cleanBT, $bookingType) {
                        $q->whereRaw("LOWER(REPLACE(booking_type, ' ', '')) = ?", [$cleanBT])
                          ->orWhereRaw("LOWER(REPLACE(booking_types, ' ', '')) = ?", [$cleanBT])
                          ->orWhere('booking_types', 'LIKE', '%' . $bookingType . '%');
                    });
                }
                if (!empty($roomType)) {
                    $cleanRT = strtolower(str_replace(' ', '', $roomType));
                    $fallbackQuery->where(function($q) use ($cleanRT, $roomType) {
                        $q->whereRaw("LOWER(REPLACE(room_type, ' ', '')) = ?", [$cleanRT])
                          ->orWhereRaw("LOWER(REPLACE(room_types, ' ', '')) = ?", [$cleanRT])
                          ->orWhere('room_types', 'LIKE', '%' . $roomType . '%');
                    });
                }
                $master = $fallbackQuery->first();
            }

            if (!$master) {
                $master = \App\Models\CompanyMaster::whereRaw("LOWER(REPLACE(company_name, ' ', '')) = ?", [$cleanName])->first();
            }

            if ($master) {
                $rawModesStr = !empty($master->payment_modes) ? $master->payment_modes : (!empty($master->payment_mode) ? $master->payment_mode : '');

                if (!empty($rawModesStr)) {
                    $allowedModes = array_values(array_filter(array_map('trim', explode(',', $rawModesStr))));

                    if (!empty($allowedModes)) {
                        $modes = PaymentMode::whereIn('mode_name', $allowedModes)->get();

                        // If some specified modes don't exist in payment_modes table yet,
                        // return custom objects for them so they are not lost
                        $existingNames = $modes->pluck('mode_name')->map(fn($m) => strtoupper($m))->toArray();

                        foreach ($allowedModes as $modeName) {
                            if (!in_array(strtoupper($modeName), $existingNames)) {
                                $modes->push(new PaymentMode([
                                    'id' => 0,
                                    'mode_name' => strtoupper($modeName),
                                ]));
                            }
                        }

                        return response()->json($modes);
                    }
                }
            }
        }

        return response()->json(PaymentMode::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'mode_name' => 'required|string|max:255|unique:payment_modes',
        ]);

        $paymentMode = PaymentMode::create($validated);

        return response()->json($paymentMode, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(PaymentMode $paymentMode)
    {
        return response()->json($paymentMode);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, PaymentMode $paymentMode)
    {
        $validated = $request->validate([
            'mode_name' => 'required|string|max:255|unique:payment_modes,mode_name,' . $paymentMode->id,
        ]);

        $paymentMode->update($validated);

        return response()->json($paymentMode);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PaymentMode $paymentMode)
    {
        $paymentMode->delete();
        return response()->json(['message' => 'Payment Mode deleted successfully']);
    }
}
