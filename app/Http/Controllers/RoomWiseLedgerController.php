<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class RoomWiseLedgerController extends Controller
{
    public function index(Request $request)
    {
        $query = \App\Models\RoomWiseLedger::query()
            ->select('room_wise_ledgers.*')
            ->join('check_ins', 'room_wise_ledgers.check_in_id', '=', 'check_ins.id');

        // 1. Filter Logic: Show everyone who was in-house on the selected date
        if ($request->filled('from_date') && $request->filled('to_date')) {
            // Date range filter
            $query->where(function($q) use ($request) {
                $q->whereBetween('check_ins.check_in_date', [$request->from_date, $request->to_date])
                  ->orWhere(function($sub) use ($request) {
                      // Guests whose stay overlaps the range (including NULL checkout date or still checked-in)
                      $sub->where('check_ins.check_in_date', '<=', $request->to_date)
                          ->where(function($s2) use ($request) {
                              $s2->where('check_ins.check_out_date', '>=', $request->from_date)
                                 ->orWhereNull('check_ins.check_out_date')
                                 ->orWhere('check_ins.status', 'Checked-In')
                                 ->orWhere('check_ins.status', 'CHECKED-IN');
                          });
                  });
            });
        } elseif ($request->filled('date')) {
            // Specific date filter — show guests whose stay includes this date
            // Also include guests with NULL check_out_date or who are STILL checked-in
            $date = $request->get('date');
            $query->where('check_ins.check_in_date', '<=', $date)
                  ->where(function($q) use ($date) {
                      $q->where('check_ins.check_out_date', '>=', $date)
                        ->orWhereNull('check_ins.check_out_date');
                  });
        }
        // No date params = no date filter; status filter below handles "currently checked-in"

        // Filter by Status if requested (defaults to Checked-In for "Live" view)
        if ($request->boolean('checked_in_only', true)) {
            $query->where(function($q) {
                $q->where('check_ins.status', 'Checked-In')
                  ->orWhere('check_ins.status', 'CHECKED-IN');
            });
            
            // Strictly exclude "ghost" check-ins (guests who physically checked out but their status is stuck as Checked-In)
            // A check-in is considered a ghost if there is a NEWER check-in for the SAME room from a DIFFERENT reservation.
            $query->whereNotExists(function ($sub) {
                $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from('check_ins as newer_ci')
                    ->whereColumn('newer_ci.room_number', 'check_ins.room_number')
                    ->whereIn('newer_ci.status', ['Checked-In', 'CHECKED-IN'])
                    ->whereColumn('newer_ci.id', '>', 'check_ins.id')
                    ->where(function($q) {
                        $q->whereColumn('newer_ci.reservation_id', '!=', 'check_ins.reservation_id')
                          ->orWhereNull('newer_ci.reservation_id')
                          ->orWhereNull('check_ins.reservation_id');
                    });
            });

            // Also exclude abandoned/ghost records where the reservation is cancelled or deleted
            $query->whereExists(function ($sub) {
                $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from('reservations')
                    ->whereColumn('reservations.id', 'check_ins.reservation_id')
                    ->whereNotIn('reservations.status', ['Cancelled', 'CANCELLED']);
            });

            // The check-in MUST have at least one valid calendar block in RoomMaster for this room.
            // If it was manually deleted from Room Master, it's a ghost and shouldn't be here.
            $query->whereExists(function ($sub) {
                $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from('room_masters')
                    ->whereColumn('room_masters.reservation_id', 'check_ins.reservation_id')
                    ->whereColumn('room_masters.room_number', 'check_ins.room_number');
            });
        }

        // Search by room number, guest name, or booking id
        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(function($q) use ($search) {
                $q->where('room_wise_ledgers.room_number', 'LIKE', "%{$search}%")
                  ->orWhere('room_wise_ledgers.guest_name', 'LIKE', "%{$search}%")
                  ->orWhere('room_wise_ledgers.booking_id', 'LIKE', "%{$search}%");
            });
        }

        $ledgers = $query->orderBy('room_number', 'asc')->get();

        // 2. Enrich Data and Calculate 'pay' per record
        $ledgers->map(function($ledger) {
            $ci = \App\Models\CheckIn::find($ledger->check_in_id);
            $ledger->booking_type = $ci->booking_type ?? 'N/A';
            $ledger->room_type    = $ci->room_type    ?? 'N/A';
            $ledger->food_plan    = $ci->ep_cp_plan   ?? 'N/A';
            $ledger->phone_no     = $ci->guest_phone_no ?? 'N/A';
            $ledger->check_in_guest_name = $ci->check_in_guest_name ?? null;
            
            $shiftedFrom = null;
            if ($ci && $ci->reservation_id) {
                $roomShift = \DB::table('room_shifts')->where('reservation_id', $ci->reservation_id)
                    ->orderBy('id', 'desc')
                    ->first();
                $shiftedFrom = $roomShift ? $roomShift->old_room_number : null;
            }
            $ledger->shifted_from = $shiftedFrom;

            // Calculate total paid for this specific record
            $ledger->pay = round((float)$ledger->cash + (float)$ledger->upi + (float)$ledger->bank, 2);
            
            return $ledger;
        });

        // 3. Calculate Totals for Summary Section
        $totals = [
            'cash_total'     => round($ledgers->sum('cash'), 2),
            'upi_total'      => round($ledgers->sum('upi'), 2),
            'bank_total'     => round($ledgers->sum('bank'), 2),
            'pay_total'      => round($ledgers->sum('cash') + $ledgers->sum('upi') + $ledgers->sum('bank'), 2),
            'balance_total'  => round($ledgers->sum('balance'), 2),
            'addl_serv_total'=> round($ledgers->sum('addl_serv'), 2),
            'addl_paid_total'=> round($ledgers->sum('addl_paid'), 2),
            'addl_bal_total' => round($ledgers->sum('addl_bal'), 2),
            'total_balance_total' => round($ledgers->sum('balance') + $ledgers->sum('addl_bal'), 2),
            'btc_total'      => round($ledgers->sum('btc'), 2),
            'count'          => $ledgers->count()
        ];
            
        return response()->json([
            'summary' => $totals,
            'data'    => $ledgers
        ]);
    }

    /**
     * Get detailed transaction history for a specific ledger record.
     */
    public function getTransactionHistory($id)
    {
        $ledger = \App\Models\RoomWiseLedger::findOrFail($id);
        $checkIn = \App\Models\CheckIn::find($ledger->check_in_id);
        
        if (!$checkIn) {
            return response()->json(['error' => 'Check-in record not found'], 404);
        }

        $history = [];

        // 1. Add Room Rent Charge
        $history[] = [
            'date'        => (string)$checkIn->check_in_date,
            'description' => 'Room Rent (' . $checkIn->room_type . ')',
            'type'        => 'Charge',
            'amount'      => (float)$checkIn->total_gross,
            'pay_mode'    => '-',
            'category'    => 'Room',
            'user_name'   => 'SYSTEM'
        ];

        // 2. Add Additional Services (Charges)
        $services = \App\Models\GuestAdditionalService::where(function($q) use ($checkIn) {
            $q->where('check_in_id', $checkIn->id);
            if ($checkIn->reservation_id) {
                $q->orWhere('reservation_id', $checkIn->reservation_id);
            }
        })->get();
        foreach ($services as $service) {
            $history[] = [
                'date'        => date('Y-m-d', strtotime($service->transaction_date)),
                'description' => $service->service_name,
                'type'        => 'Charge',
                'amount'      => (float)$service->total_charges,
                'pay_mode'    => '-',
                'category'    => 'Service',
                'user_name'   => $service->tariff_by ?? 'ADMIN'
            ];
        }

        // 3. Add All Payments (Advances and Service Payments from DayAmountTransaction)
        $transactions = \App\Models\DayAmountTransaction::where(function($q) use ($checkIn) {
            if ($checkIn->reservation_id) {
                $q->where('reservation_id', $checkIn->reservation_id);
            } else {
                $q->where('room_number', $checkIn->room_number)
                  ->where('guest_name', $checkIn->check_in_guest_name)
                  ->where('date', '>=', $checkIn->check_in_date);
            }
        })->get();

        foreach ($transactions as $tx) {
            $payMode = 'CASH';
            if ($tx->upi > 0) $payMode = 'UPI';
            elseif ($tx->bank > 0 || $tx->card > 0 || $tx->cheque > 0) $payMode = 'BANK/CARD';

            $amount = (float)($tx->cash + $tx->upi + $tx->bank + $tx->card + $tx->cheque);

            if ($amount > 0) {
                // Ensure date is formatted as a simple string without extra 00:00:00
                $cleanDate = is_string($tx->date) ? substr($tx->date, 0, 10) : $tx->date->format('Y-m-d');
                
                $history[] = [
                    'date'        => $cleanDate . ' ' . ($tx->time ?? '00:00:00'),
                    'description' => $tx->payment_type ?? 'Payment Received',
                    'type'        => 'Payment',
                    'amount'      => $amount,
                    'pay_mode'    => $payMode,
                    'category'    => 'Payment',
                    'user_name'   => $tx->user_name ?? 'ADMIN'
                ];
            }
        }

        // Sort by date
        usort($history, function($a, $b) {
            return strtotime($a['date']) <=> strtotime($b['date']);
        });

        // 4. Calculate Summary and Running Balance
        $totalCharges = 0;
        $totalPayments = 0;
        $runningBalance = 0;

        foreach ($history as &$item) {
            if ($item['type'] === 'Charge') {
                $totalCharges += $item['amount'];
                $runningBalance += $item['amount'];
            } else {
                $totalPayments += $item['amount'];
                $runningBalance -= $item['amount'];
            }
            $item['running_balance'] = round($runningBalance, 2);
        }

        $ledger_data = $ledger->toArray();
        $ledger_data['booking_type'] = $checkIn->booking_type ?? 'N/A';
        $ledger_data['room_type']    = $checkIn->room_type    ?? 'N/A';
        $ledger_data['food_plan']    = $checkIn->ep_cp_plan   ?? 'N/A';
        $ledger_data['phone_no']     = $checkIn->guest_phone_no ?? 'N/A';
        $ledger_data['check_in_guest_name'] = $checkIn->check_in_guest_name ?? null;

        // --- NEW SECTIONS FOR PAYMENT HISTORY UI ---
        // 1. Room Advance History
        $room_advance_history = [];
        foreach ($transactions as $tx) {
            if (isset($tx->adv_type) && $tx->adv_type === 'EXTRA') {
                continue; // Skip extra services, they go to the other table
            }
            // Some old records might not have adv_type properly set, so we can also check payment_type if needed, 
            // but adv_type is usually 'EXTRA' for services based on GuestAdditionalServiceController.

            $payMode = 'CASH';
            if ($tx->upi > 0) $payMode = 'UPI';
            elseif ($tx->bank > 0 || $tx->card > 0 || $tx->cheque > 0) $payMode = 'BANK/CARD';

            $amount = (float)($tx->cash + $tx->upi + $tx->bank + $tx->card + $tx->cheque);

            if ($amount > 0) {
                $cleanDate = is_string($tx->date) ? substr($tx->date, 0, 10) : $tx->date->format('Y-m-d');
                $date_val = $cleanDate . ' ' . ($tx->time ?? '00:00:00');
                
                $room_advance_history[] = [
                    'user_name'    => $tx->user_name ?? 'ADMIN',
                    'date'         => $date_val,
                    'payment_type' => $tx->payment_type ?? 'Payment Received',
                    'amount'       => $amount,
                    'mode'         => $payMode
                ];
            }
        }
        usort($room_advance_history, function($a, $b) {
            return strtotime($a['date']) <=> strtotime($b['date']);
        });

        // 2. Additional Services History
        $additional_services_history = [];
        foreach ($services as $service) {
            $date_val = (strlen($service->transaction_date) <= 10) 
                ? $service->transaction_date . ' 00:00:00' 
                : date('Y-m-d H:i:s', strtotime($service->transaction_date));

            $additional_services_history[] = [
                'user_name'    => $service->tariff_by ?? 'ADMIN',
                'date'         => $date_val,
                'payment_type' => $service->service_name,
                'tarif'        => (float)$service->total_charges,
                'amount'       => (float)$service->present_paid,
                'mode'         => strtoupper($service->payment_mode ?? 'CASH')
            ];
        }
        usort($additional_services_history, function($a, $b) {
            return strtotime($a['date']) <=> strtotime($b['date']);
        });

        return response()->json([
            'ledger_summary' => $ledger_data,
            'financial_summary' => [
                'total_charges'  => round($totalCharges, 2),
                'total_payments' => round($totalPayments, 2),
                'final_balance'  => round($runningBalance, 2)
            ],
            'history' => $history,
            'room_advance_history' => $room_advance_history,
            'additional_services_history' => $additional_services_history
        ]);
    }

    /**
     * Settle a payment for a ledger record.
     */
    public function settle(Request $request, $id)
    {
        $ledger = \App\Models\RoomWiseLedger::findOrFail($id);
        $checkIn = \App\Models\CheckIn::find($ledger->check_in_id);

        if (!$checkIn) {
            return response()->json(['error' => 'Check-in not found'], 404);
        }

        $user = \Illuminate\Support\Facades\Auth::user();
        $performingUser = $user ? $user->name : ($request->input('user_name') ?? $request->input('username') ?? $request->input('tariff_by') ?? ($checkIn->tariff_by ?? 'FO'));

        // 1. Fetch pending services to be settled
        $servicesToSettle = \App\Models\GuestAdditionalService::where(function($q) use ($checkIn) {
                $q->where('check_in_id', $checkIn->id);
                if ($checkIn->reservation_id) {
                    $q->orWhere('reservation_id', $checkIn->reservation_id);
                }
            })
            ->where('remaining_balance', '!=', 0)
            ->get()
            // Only this room's charges (and shared ones with no / several rooms): settling room 601 must not
            // settle room 602's charge of the same booking
            ->filter(function ($s) use ($checkIn) {
                $room = trim((string) $s->room_number);
                if ($room === '' || strpos($room, ',') !== false) {
                    return true;
                }
                return $room === trim((string) $checkIn->room_number);
            })
            ->values();

        // Zero out pending services
        \App\Models\GuestAdditionalService::whereIn('id', $servicesToSettle->pluck('id'))->update([
            'payment_status'    => 'SETTLED',
            'remaining_balance' => 0,
            'total_charges'     => \Illuminate\Support\Facades\DB::raw('COALESCE(present_paid, 0)')
        ]);

        // 2. Log Settlement Transaction in DayAmountTransaction for User Date Wise Entry Report
        if ($servicesToSettle->isNotEmpty()) {
            foreach ($servicesToSettle as $srv) {
                $srvNameUpper = strtoupper(trim($srv->service_name ?? ''));
                $baseLabel = str_contains($srvNameUpper, 'EARLY CHECK') ? 'EARLY CHECKIN' : (in_array($srvNameUpper, ['EXTRA PERSON', 'EXTRA', 'EXTRA_PERSON']) ? 'EXTRA PERSON' : ($srv->service_name ?? 'SETTLEMENT'));
                $settlePaymentType = $baseLabel . ' (SETTLEMENT)';

                $srvPayMode = !empty($srv->payment_mode) ? strtoupper(trim($srv->payment_mode)) : 'CASH';

                $tx = \App\Models\DayAmountTransaction::create([
                    'reservation_id'      => $checkIn->reservation_id,
                    'booking_id'          => $checkIn->booking_id,
                    'phone_number'        => $checkIn->guest_phone_no ?? $checkIn->booking_phone_no,
                    'room_number'         => $checkIn->room_number,
                    'company_name'        => $checkIn->company_name,
                    'guest_name'          => $checkIn->booking_guest_name ?? $checkIn->check_in_guest_name,
                    'check_in_guest_name' => $checkIn->check_in_guest_name,
                    'guest_phone_no'      => $checkIn->guest_phone_no ?? $checkIn->booking_phone_no,
                    'booking_type'        => $checkIn->booking_type,
                    'room_type'           => $checkIn->room_type,
                    'payment_type'        => $settlePaymentType,
                    'user_name'           => $performingUser,
                    'tariff_by'           => $performingUser,
                    'date'                => date('Y-m-d'),
                    'time'                => date('H:i:s'),
                    'receipt_date'        => date('Y-m-d'),
                    'adv_type'            => $settlePaymentType,
                    'total_gross'         => 0,
                    'old_amount'          => 0,
                    'cash'                => 0,
                    'upi'                 => 0,
                    'card'                => 0,
                    'bank'                => 0,
                    'credit'              => 0,
                    'refund'              => 0,
                    'old_pay_mode'        => $srvPayMode,
                ]);
                $tx->receipt_no = 'Rcp-' . str_pad($tx->id, 4, '0', STR_PAD_LEFT) . '-SETTLEMENT';
                $tx->save();
            }
        } else {
            $tx = \App\Models\DayAmountTransaction::create([
                'reservation_id'      => $checkIn->reservation_id,
                'booking_id'          => $checkIn->booking_id,
                'phone_number'        => $checkIn->guest_phone_no ?? $checkIn->booking_phone_no,
                'room_number'         => $checkIn->room_number,
                'company_name'        => $checkIn->company_name,
                'guest_name'          => $checkIn->booking_guest_name ?? $checkIn->check_in_guest_name,
                'check_in_guest_name' => $checkIn->check_in_guest_name,
                'guest_phone_no'      => $checkIn->guest_phone_no ?? $checkIn->booking_phone_no,
                'booking_type'        => $checkIn->booking_type,
                'room_type'           => $checkIn->room_type,
                'payment_type'        => 'SETTLEMENT',
                'user_name'           => $performingUser,
                'tariff_by'           => $performingUser,
                'date'                => date('Y-m-d'),
                'time'                => date('H:i:s'),
                'receipt_date'        => date('Y-m-d'),
                'adv_type'            => 'SETTLEMENT',
                'total_gross'         => 0,
                'old_amount'          => 0,
                'cash'                => 0,
                'upi'                 => 0,
                'card'                => 0,
                'bank'                => 0,
                'credit'              => 0,
                'refund'              => 0,
                'old_pay_mode'        => 'CASH',
            ]);
            $tx->receipt_no = 'Rcp-' . str_pad($tx->id, 4, '0', STR_PAD_LEFT) . '-SETTLEMENT';
            $tx->save();
        }

        // 3. Trigger Sync to update addl_bal in the ledger record (every room of the booking: shared
        // charges are split across its rooms)
        if ($checkIn->reservation_id) {
            foreach (\App\Models\CheckIn::where('reservation_id', $checkIn->reservation_id)->pluck('id') as $ciId) {
                \App\Models\RoomWiseLedger::syncFromCheckIn($ciId);
            }
        } else {
            \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);
        }

        return response()->json([
            'message' => 'Additional Balance zeroed out successfully',
            'ledger'  => \App\Models\RoomWiseLedger::find($id)
        ]);
    }

    /**
     * Toggle the credit status of a ledger record using Check-In ID.
     */
    public function toggleCreditByCheckIn(Request $request, $checkInId)
    {
        $checkIn = \App\Models\CheckIn::findOrFail($checkInId);

        $user = \Illuminate\Support\Facades\Auth::user();
        $performingUser = $user ? $user->name : ($request->input('user_name') ?? $request->input('username') ?? $request->input('tariff_by') ?? 'Admin');

        // Toggle the flag
        $checkIn->is_credit = !$checkIn->is_credit;

        $outStanding = (float)$checkIn->total_gross - (float)$checkIn->advance_amt;
        if ($checkIn->is_credit) {
            // When enabling credit, set credit field to outstanding and balance_amt to 0
            $checkIn->credit = round($outStanding, 2);
            $checkIn->balance_amt = 0;
            $checkIn->pay_mode = 'CREDIT';
        } else {
            // When disabling credit, ensure balance_amt is correct and clear credit
            $checkIn->balance_amt = round($outStanding, 2);
            $checkIn->credit = 0;
            // Credit Cancel also clears the credit company; it is selected again (Check-In Update) when re-crediting.
            // Left in place, the next check-in update would turn credit back on by itself.
            $checkIn->credit_company = null;
            if ($checkIn->pay_mode === 'CREDIT') {
                $checkIn->pay_mode = 'CASH'; // Reset to default if it was CREDIT
            }
        }
        
        $checkIn->save();

        if ($checkIn->is_credit) {
            \App\Models\DayAmountTransaction::create([
                'reservation_id'      => $checkIn->reservation_id,
                'booking_id'          => $checkIn->booking_id,
                'phone_number'        => $checkIn->guest_phone_no ?? $checkIn->booking_phone_no,
                'room_number'         => $checkIn->room_number,
                'company_name'        => $checkIn->company_name,
                'guest_name'          => $checkIn->booking_guest_name ?? $checkIn->check_in_guest_name,
                'check_in_guest_name' => $checkIn->check_in_guest_name,
                'guest_phone_no'      => $checkIn->guest_phone_no ?? $checkIn->booking_phone_no,
                'booking_type'        => $checkIn->booking_type,
                'room_type'           => $checkIn->room_type,
                'payment_type'        => 'CHECK IN (CREDIT)',
                'user_name'           => $performingUser,
                'tariff_by'           => $performingUser,
                'date'                => date('Y-m-d'),
                'time'                => date('H:i:s'),
                'receipt_date'        => date('Y-m-d'),
                'adv_type'            => 'CHECK IN (CREDIT)',
                'total_gross'         => $checkIn->total_gross ?? 0,
                'old_amount'          => $checkIn->total_gross ?? 0,
                'cash'                => 0,
                'upi'                 => 0,
                'card'                => 0,
                'bank'                => 0,
                'credit'              => $checkIn->credit > 0 ? $checkIn->credit : ($checkIn->total_gross ?? 0),
                'old_pay_mode'        => 'CREDIT',
            ]);
        }

        // If credit is cancelled, remove from CreditAccount table
        if (!$checkIn->is_credit) {
            \App\Models\CreditAccount::where('check_in_id', $checkIn->id)->delete();
        }

        // Re-sync the ledger (this will move amount between BTC and Balance columns)
        $ledger = \App\Models\RoomWiseLedger::syncFromCheckIn($checkIn->id);

        return response()->json([
            'message' => $checkIn->is_credit ? 'Credit status enabled' : 'Credit status cancelled',
            'ledger'  => $ledger
        ]);
    }
}
