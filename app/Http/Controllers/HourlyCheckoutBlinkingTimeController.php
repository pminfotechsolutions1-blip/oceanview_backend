<?php

namespace App\Http\Controllers;

use App\Models\HourlyCheckoutBlinkingTime;
use Illuminate\Http\Request;

class HourlyCheckoutBlinkingTimeController extends Controller
{
    /**
     * List all blinking time configs.
     * GET /hourly-checkout-blinking-times
     */
    public function index()
    {
        return response()->json(HourlyCheckoutBlinkingTime::all());
    }

    /**
     * Create a new blinking time config.
     * POST /hourly-checkout-blinking-times
     * Body: { blinking_minutes, is_active? }
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'blinking_minutes' => 'required|integer|min:1|max:1440',
            'is_active'        => 'nullable|boolean',
        ]);

        $validated['is_active'] = $validated['is_active'] ?? true;

        $config = HourlyCheckoutBlinkingTime::create($validated);

        return response()->json($config, 201);
    }

    /**
     * Show single config.
     * GET /hourly-checkout-blinking-times/{id}
     */
    public function show(HourlyCheckoutBlinkingTime $hourlyCheckoutBlinkingTime)
    {
        return response()->json($hourlyCheckoutBlinkingTime);
    }

    /**
     * Update config (partial update).
     * PUT/PATCH /hourly-checkout-blinking-times/{id}
     */
    public function update(Request $request, HourlyCheckoutBlinkingTime $hourlyCheckoutBlinkingTime)
    {
        $validated = $request->validate([
            'blinking_minutes' => 'sometimes|integer|min:1|max:1440',
            'is_active'        => 'nullable|boolean',
        ]);

        $onlyProvided = array_filter(
            $validated,
            fn($key) => $request->has($key),
            ARRAY_FILTER_USE_KEY
        );

        if (empty($onlyProvided)) {
            return response()->json(['message' => 'No fields provided to update.'], 422);
        }

        $hourlyCheckoutBlinkingTime->update($onlyProvided);

        return response()->json($hourlyCheckoutBlinkingTime->fresh());
    }

    /**
     * Delete config.
     * DELETE /hourly-checkout-blinking-times/{id}
     */
    public function destroy(HourlyCheckoutBlinkingTime $hourlyCheckoutBlinkingTime)
    {
        $hourlyCheckoutBlinkingTime->delete();

        return response()->json(['message' => 'Blinking time config deleted successfully.']);
    }
}
