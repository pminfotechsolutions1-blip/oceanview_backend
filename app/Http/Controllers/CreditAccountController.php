<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\CreditAccount;

class CreditAccountController extends Controller
{
    /**
     * Display a listing of credit accounts (The Report).
     */
    public function index(Request $request)
    {
        $query = CreditAccount::query();

        // 1. Filter by Company Name: the credit (billing) company saved here, or the stay's own company
        //    (e.g. HOUSE GUEST billed to WELLFARE shows under both)
        if ($request->filled('company_name')) {
            $company = strtoupper(trim((string) $request->company_name));
            $stayIds = \App\Models\CheckIn::whereRaw('UPPER(TRIM(company_name)) = ?', [$company])->pluck('id');
            $query->where(function ($q) use ($company, $stayIds) {
                $q->whereRaw('UPPER(TRIM(company_name)) = ?', [$company])
                  ->orWhereIn('check_in_id', $stayIds);
            });
        }

        // 2. Filter by Date Range
        if ($request->filled('start_date')) {
            $query->where('date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->where('date', '<=', $request->end_date);
        }

        // 3. General Search (Guest Name, Phone, Invoice, Booking ID)
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('guest_name', 'LIKE', "%$search%")
                    ->orWhere('phone_no', 'LIKE', "%$search%")
                    ->orWhere('invoice_no', 'LIKE', "%$search%")
                    ->orWhere('booking_id', 'LIKE', "%$search%");
            });
        }

        // 4. Filter by Status (PENDING, PAID)
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $results = $query->orderBy('date', 'desc')->get();

        // Only checked-out stays, one row per stay. A stay can have two rows: one saved before checkout (at
        // reservation / check-in, no invoice) and the checkout one (invoice no + times) — keep the checkout one.
        $stayStatus = \App\Models\CheckIn::whereIn('id', $results->pluck('check_in_id')->filter()->unique())
            ->pluck('status', 'id')->map(fn ($s) => strtoupper(str_replace('_', '-', trim((string) $s))));
        $results = $results
            ->filter(fn ($r) => $r->check_in_id && ($stayStatus[$r->check_in_id] ?? '') === 'CHECKED-OUT')
            ->groupBy('check_in_id')
            ->map(fn ($rows) => $rows->sortByDesc(fn ($r) => (!empty($r->invoice_no) ? '1' : '0') . sprintf('%010d', $r->id))->first())
            ->sortByDesc(fn ($r) => (string) $r->date . sprintf('%010d', $r->id))
            ->values();

        // credit_accounts.company_name holds the credit (billing) company. Show it as credit_company and
        // the stay's own company (e.g. WALKIN) as company_name.
        $stays = \App\Models\CheckIn::whereIn('id', $results->pluck('check_in_id')->filter()->unique())
            ->get(['id', 'company_name', 'print_bill', 'invoice_no',
                'check_in_date', 'check_in_time', 'original_check_in_date', 'original_check_in_time',
                'check_out_date', 'check_out_time'])->keyBy('id');
        $ymd = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('Y-m-d') : null;
        $his = fn ($v) => $v ? date('H:i:s', strtotime($v)) : null;
        $results->each(function ($row) use ($stays, $ymd, $his) {
            $stay = $stays[$row->check_in_id] ?? null;
            $creditCompany = $row->company_name;
            $row->setAttribute('credit_company', $creditCompany);
            $row->setAttribute('company_name', $stay->company_name ?? $creditCompany);
            // Invoice no only for a stay with Print Bill on (its real one; old rows saved "INV-<id>" for every stay)
            if ($stay) {
                $row->setAttribute('invoice_no', $stay->print_bill ? ($stay->invoice_no ?: null) : null);

                // Times come from the stay itself: the credit row saved the time it was written (often the
                // checkout moment, for both in and out) or nothing. Check-in = actual arrival (as in the booking bar).
                $inDate = $stay->getRawOriginal('original_check_in_date') ?: $stay->getRawOriginal('check_in_date');
                $inTime = $stay->original_check_in_time ?: $stay->check_in_time;
                if ($inDate) $row->setAttribute('check_in_date', $ymd($inDate));
                if ($inTime) $row->setAttribute('check_in_time', $his($inTime));
                if ($stay->getRawOriginal('check_out_date')) $row->setAttribute('check_out_date', $ymd($stay->getRawOriginal('check_out_date')));
                if ($stay->check_out_time) $row->setAttribute('check_out_time', $his($stay->check_out_time));
            }
        });

        return response()->json($results);
    }

    /**
     * Update the status of a credit account (Settling the debt).
     */
    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:PENDING,PAID',
            'paid_amount' => 'nullable|numeric|min:0'
        ]);

        $credit = CreditAccount::findOrFail($id);

        $updateData = ['status' => $validated['status']];
        if (isset($validated['paid_amount'])) {
            $updateData['paid_amount'] = $validated['paid_amount'];
            $updateData['balance_amount'] = $credit->total_bill - $credit->advance_paid - $validated['paid_amount'];
        }

        if ($validated['status'] === 'PAID') {
            $updateData['balance_amount'] = 0;
            $updateData['paid_amount'] = $credit->total_bill - $credit->advance_paid;
        }

        $credit->update($updateData);

        return response()->json([
            'message' => 'Credit account updated successfully',
            'data' => $credit
        ]);
    }

    /**
     * Store a newly created credit account manually (Independent of Checkout).
     */
    public function store(Request $request)
    {
        try {
            // 1. If check_in_id is provided, try to fetch its data
            $autoData = [];
            if ($request->filled('check_in_id')) {
                $checkIn = \App\Models\CheckIn::find($request->check_in_id);
                if (!$checkIn) {
                    return response()->json(['error' => 'Check-in record not found for ID: ' . $request->check_in_id], 404);
                }

                $autoData = [
                    'check_in_id' => $checkIn->id,
                    'reservation_id' => $checkIn->reservation_id,
                    'guest_name' => $checkIn->check_in_guest_name,
                    'room_number' => $checkIn->room_number,
                    'company_name' => $checkIn->credit_company ?? $checkIn->company_name,
                    'booking_id' => $checkIn->booking_id,
                    'phone_no' => $checkIn->guest_phone_no,
                    'check_in_date' => $checkIn->check_in_date,
                    'check_out_date' => $checkIn->check_out_date,
                    'check_in_time' => date('H:i:s'),
                    'check_out_time' => date('H:i:s'),
                    'pax' => $checkIn->no_of_guests ?? 0,
                    'room_type' => $checkIn->room_type,
                    'booking_type' => $checkIn->booking_type,
                    'tariff' => $checkIn->room_charges ?? 0,
                    'nights' => $checkIn->no_of_nights ?? 1,
                    'total_rent' => $checkIn->total_gross ?? 0,
                    'total_tax' => $checkIn->total_tax ?? 0,
                    'total_bill' => $checkIn->total_charges,
                    'advance_paid' => $checkIn->advance_amt,
                    'balance_amount' => $checkIn->balance_amt,
                ];
            }

            // 2. Merge AutoData with User Request and Validate
            $finalData = array_merge($autoData, $request->all());

            // Standard Laravel Validation
            $validator = \Illuminate\Support\Facades\Validator::make($finalData, [
                'guest_name' => 'required|string',
                'room_number' => 'nullable|string',
                'company_name' => 'nullable|string',
                'total_bill' => 'required|numeric',
                'balance_amount' => 'required|numeric',
            ]);

            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            $validated = $validator->validated();

            // Default date if not present
            if (!isset($finalData['date'])) {
                $finalData['date'] = date('Y-m-d');
            }

            // Include stay details if they were auto-filled or passed
            $finalFields = array_merge($finalData, $validated);

            // Invoice no only for a stay with Print Bill on: its real invoice no (given at checkout), never a
            // made-up "INV-<id>"; a stay without Print Bill has no invoice no
            if (!empty($finalFields['check_in_id'])) {
                $stay = \App\Models\CheckIn::find($finalFields['check_in_id']);
                if ($stay) {
                    $finalFields['invoice_no'] = $stay->print_bill ? ($stay->invoice_no ?: null) : null;
                }
            }

            $credit = CreditAccount::create($finalFields);

            // CRITICAL: Update CheckIn to mark it as a Credit Booking
            if ($request->filled('check_in_id')) {
                $checkIn = \App\Models\CheckIn::find($request->check_in_id);
                if ($checkIn) {
                    $checkIn->update(['is_credit' => true]);
                    // Sync Ledger immediately
                    \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);
                }
            }

            return response()->json([
                'message' => 'Credit posted successfully',
                'data' => $credit,
                'is_credit_updated' => true
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Internal Server Error',
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
