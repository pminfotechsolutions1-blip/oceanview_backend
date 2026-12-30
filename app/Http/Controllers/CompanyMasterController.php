<?php

namespace App\Http\Controllers;

use App\Models\CompanyMaster;
use Illuminate\Http\Request;

class CompanyMasterController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->json(CompanyMaster::all());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'company_name' => 'required|string',
            'booking_type' => 'nullable|string',
            'room_type' => 'nullable|string',
            'payment_mode' => 'nullable|string',
            'food_plan' => 'nullable|string',
            'reference' => 'nullable|string',
            'remark' => 'nullable|string',
            'payment_type' => 'required|string',
            'bill_generate' => 'required|string',
            'complimentary_water_bottle' => 'nullable|in:YES,NO',

            'guest_name' => 'nullable|string',
            'phone_no' => 'nullable|string',
            'booking_id_method' => 'nullable|string',
            'booking_id_code' => 'nullable|string',
            'remarks' => 'nullable|string',
            'gross_amount' => 'nullable|string',
            
            'breakfast_plans' => 'nullable|string',
            'room_types' => 'nullable|string',
            'booking_types' => 'nullable|string',
            'payment_modes' => 'nullable|string',
            
            'commission_percentage' => 'numeric',
            'gst_on_commission_percentage' => 'numeric',
            'tds_percentage' => 'numeric',
            'tcs_percentage' => 'numeric',
            'gst_percentage' => 'numeric',

            // Person rates: null = not applicable (N/A), 0 = a real 0 rate
            'single_person_rate' => 'nullable|numeric',
            'double_person_rate' => 'nullable|numeric',
            'triple_person_rate' => 'nullable|numeric',
            'quad_person_rate' => 'nullable|numeric',
            'check_in_time' => 'nullable|string',
            'check_out_time' => 'nullable|string',
            'time_set' => 'nullable|string',
            'early_check_in_start_time' => 'nullable|string',
            'early_check_in_end_time' => 'nullable|string',
            'early_check_in_amount' => 'numeric',
            'checkout_blinking_time' => 'nullable|string',
        ]);

        $exists = CompanyMaster::where('company_name', $validated['company_name'])
                     ->where('booking_type', $validated['booking_type'] ?? null)
                     ->where('room_type', $validated['room_type'] ?? null)
                     ->where('payment_mode', $validated['payment_mode'] ?? null)
                     ->where('food_plan', $validated['food_plan'] ?? null)
                     ->where('reference', $validated['reference'] ?? null)
                     ->where('remark', $validated['remark'] ?? null)
                     ->exists();
        
        if ($exists) {
            return response()->json(['message' => 'The combination of company name, booking type, room type, payment mode, food plan, reference, and remark already exists.'], 422);
        }

        $companyMaster = CompanyMaster::create($validated);

        return response()->json($companyMaster, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(CompanyMaster $companyMaster)
    {
        return response()->json($companyMaster);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, CompanyMaster $companyMaster)
    {
        $validated = $request->validate([
            'company_name' => 'sometimes|string',
            'booking_type' => 'sometimes|string',
            'room_type' => 'sometimes|string',
            'payment_mode' => 'sometimes|string',
            'food_plan' => 'sometimes|string',
            'reference' => 'sometimes|string',
            'remark' => 'sometimes|string',
            'payment_type' => 'sometimes|string',
            'bill_generate' => 'sometimes|string',
            'complimentary_water_bottle' => 'sometimes|nullable|in:YES,NO',

            'guest_name' => 'nullable|string',
            'phone_no' => 'nullable|string',
            'booking_id_method' => 'nullable|string',
            'booking_id_code' => 'nullable|string',
            'remarks' => 'nullable|string',
            'gross_amount' => 'nullable|string',
            
            'breakfast_plans' => 'nullable|string',
            'room_types' => 'nullable|string',
            'booking_types' => 'nullable|string',
            'payment_modes' => 'nullable|string',
            
            'commission_percentage' => 'sometimes|numeric',
            'gst_on_commission_percentage' => 'sometimes|numeric',
            'tds_percentage' => 'sometimes|numeric',
            'tcs_percentage' => 'sometimes|numeric',
            'gst_percentage' => 'sometimes|numeric',

            // New fields
            // Person rates: null = not applicable (N/A), 0 = a real 0 rate
            'single_person_rate' => 'sometimes|nullable|numeric',
            'double_person_rate' => 'sometimes|nullable|numeric',
            'triple_person_rate' => 'sometimes|nullable|numeric',
            'quad_person_rate' => 'sometimes|nullable|numeric',
            'check_in_time' => 'nullable|string',
            'check_out_time' => 'nullable|string',
            'time_set' => 'nullable|string',
            'early_check_in_start_time' => 'nullable|string',
            'early_check_in_end_time' => 'nullable|string',
            'early_check_in_amount' => 'sometimes|numeric',
            'checkout_blinking_time' => 'nullable|string',
        ]);

        $exists = CompanyMaster::where('company_name', $validated['company_name'] ?? $companyMaster->company_name)
                     ->where('booking_type', $validated['booking_type'] ?? $companyMaster->booking_type)
                     ->where('room_type', $validated['room_type'] ?? $companyMaster->room_type)
                     ->where('payment_mode', $validated['payment_mode'] ?? $companyMaster->payment_mode)
                     ->where('food_plan', $validated['food_plan'] ?? $companyMaster->food_plan)
                     ->where('reference', $validated['reference'] ?? $companyMaster->reference)
                     ->where('remark', $validated['remark'] ?? $companyMaster->remark)
                     ->where('id', '!=', $companyMaster->id)
                     ->exists();
        
        if ($exists) {
            return response()->json(['message' => 'The combination of company name, booking type, room type, payment mode, food plan, reference, and remark already exists for another record.'], 422);
        }

        $companyMaster->update($validated);

        return response()->json($companyMaster);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(CompanyMaster $companyMaster)
    {
        $companyMaster->delete();
        return response()->json(['message' => 'Company Master deleted successfully']);
    }

    /**
     * Get a specific company by name.
     */
    public function getByName(Request $request, $name)
    {
        // Flexible matching for company name (ignores spaces and case)
        $cleanName = strtolower(str_replace(' ', '', $name));
        $query = CompanyMaster::whereRaw("LOWER(REPLACE(company_name, ' ', '')) = ?", [$cleanName]);

        if ($request->filled('booking_type')) {
            $cleanBT = strtolower(str_replace(' ', '', $request->booking_type));
            $query->whereRaw("LOWER(REPLACE(booking_type, ' ', '')) = ?", [$cleanBT]);
        }

        if ($request->filled('room_type')) {
            $cleanRT = strtolower(str_replace(' ', '', $request->room_type));
            $query->whereRaw("LOWER(REPLACE(room_type, ' ', '')) = ?", [$cleanRT]);
        }

        if ($request->filled('payment_mode')) {
            $cleanPM = strtolower(str_replace(' ', '', $request->payment_mode));
            $query->whereRaw("LOWER(REPLACE(payment_mode, ' ', '')) = ?", [$cleanPM]);
        }

        if ($request->filled('food_plan')) {
            $cleanFP = strtolower(str_replace(' ', '', $request->food_plan));
            $query->whereRaw("LOWER(REPLACE(food_plan, ' ', '')) = ?", [$cleanFP]);
        }

        if ($request->filled('reference')) {
            $query->where('reference', $request->reference);
        }

        if ($request->filled('remark')) {
            $query->where('remark', $request->remark);
        }

        $companies = $query->get();

        if ($companies->isEmpty()) {
            return response()->json([
                'message' => 'No matching records found for this company',
                'searched_params' => [
                    'company_name' => $name,
                    'booking_type' => $request->booking_type,
                    'room_type'    => $request->room_type
                ]
            ], 404);
        }

        // If filtering for one specific combination, return single object
        if ($request->filled('booking_type') && $request->filled('room_type') && $request->filled('payment_mode') && $request->filled('food_plan')) {
            return response()->json($companies->first());
        }

        return response()->json($companies);
    }

    /**
     * Get a specific configuration by name, booking type, and room type.
     */
    public function getConfig(Request $request)
    {
        $cleanName = strtolower(str_replace(' ', '', $request->company_name));
        $cleanBT = strtolower(str_replace(' ', '', $request->booking_type));
        $cleanRT = strtolower(str_replace(' ', '', $request->room_type));

        $query = CompanyMaster::whereRaw("LOWER(REPLACE(company_name, ' ', '')) = ?", [$cleanName])
                    ->whereRaw("LOWER(REPLACE(booking_type, ' ', '')) = ?", [$cleanBT])
                    ->whereRaw("LOWER(REPLACE(room_type, ' ', '')) = ?", [$cleanRT]);

        if ($request->filled('payment_mode')) {
            $query->whereRaw("LOWER(REPLACE(payment_mode, ' ', '')) = ?", [strtolower(str_replace(' ', '', $request->payment_mode))]);
        }

        if ($request->filled('food_plan')) {
            $query->whereRaw("LOWER(REPLACE(food_plan, ' ', '')) = ?", [strtolower(str_replace(' ', '', $request->food_plan))]);
        }

        $company = $query->first();

        if (!$company) {
            return response()->json(['message' => 'Configuration not found'], 404);
        }

        return response()->json($company);
    }
}
