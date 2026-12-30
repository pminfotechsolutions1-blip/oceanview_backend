<?php

namespace App\Http\Controllers;

use App\Models\GuestAdditionalService;
use App\Models\RoomMaster;
use App\Models\Reservation;
use App\Models\CheckIn;
use App\Models\DayAmountTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GuestAdditionalServiceController extends Controller
{
    public function index(Request $request)
    {
        $query = GuestAdditionalService::query();

        if ($request->has('reservation_id')) {
            $query->where('reservation_id', $request->reservation_id);
        }
        
        if ($request->has('check_in_id')) {
            $query->where('check_in_id', $request->check_in_id);
        }
        
        // If they only pass room_number, smartly find the current active guest to avoid mixing up past receipts
        if ($request->has('room_number') && !$request->has('reservation_id') && !$request->has('check_in_id')) {
            $date = date('Y-m-d');
            $time = date('H:i:s');
            $roomNumber = $request->room_number;
            
            // Resolve current IDs from RoomMaster or CheckIn
            $roomMaster = \App\Models\RoomMaster::where('room_number', $roomNumber)
                ->where('date', $date)
                ->where('start_time', '<=', $time)
                ->where('end_time', '>', $time)
                ->whereNotNull('reservation_id')
                ->first();
                
            $checkIn = \App\Models\CheckIn::where('room_number', $roomNumber)
                ->where('check_in_date', '<=', $date)
                ->where('status', 'Checked-In')
                ->latest()
                ->first();

            $resId = $roomMaster ? $roomMaster->reservation_id : ($checkIn ? $checkIn->reservation_id : null);
            $ciId = $checkIn ? $checkIn->id : null;

            if ($resId || $ciId) {
                $query->where(function($q) use ($resId, $ciId, $roomNumber) {
                    if ($resId) {
                        $q->where('reservation_id', $resId)
                          ->where(function($sq) use ($roomNumber) {
                              $sq->whereNull('room_number')
                                 ->orWhere('room_number', '')
                                 ->orWhere('room_number', $roomNumber);
                          });
                    }
                    if ($ciId) {
                        $q->orWhere('check_in_id', $ciId);
                    }
                });
            } else {
                $query->where('room_number', $roomNumber); // Fallback
            }
        }
        
        return response()->json($query->orderBy('id', 'desc')->get());
    }

    /**
     * ALL OUTs (Additional Services) still in the rooms: guest is checked in and it is not collected yet.
     * Each record gets its check-in as `stay`.
     */
    private function openAllOuts()
    {
        $stays = CheckIn::where('status', 'Checked-In')->get();

        return GuestAdditionalService::whereRaw("REPLACE(UPPER(service_name), ' ', '') = 'ALLOUT'")
            ->whereNull('collected_at')
            ->whereIn('room_number', $stays->pluck('room_number'))
            ->get()
            ->each(function ($s) use ($stays) {
                // by room: with several rooms in one reservation, check_in_id can point to another room
                $s->setRelation('stay', $stays->first(fn ($c) => (string) $c->room_number === (string) $s->room_number
                    && ($c->id == $s->check_in_id || ($s->reservation_id && $c->reservation_id == $s->reservation_id))));
            })
            ->filter(fn ($s) => $s->stay)
            ->values();
    }

    /**
     * Rooms to collect an ALL OUT from. `reminder=1` (the repeating popup) leaves out the ones given
     * today after 12 noon: those are for tonight, so their reminder starts the next morning.
     */
    public function allOutRooms(Request $request)
    {
        $services = $this->openAllOuts();
        if ($request->boolean('reminder')) {
            $services = $services->filter(fn ($s) => $s->created_at < today()->setTime(12, 0));
        }

        return response()->json($services->pluck('stay')->unique('id')->sortBy('room_number')->values()->map(fn ($c) => [
            'check_in_id' => $c->id,
            'room_number' => $c->room_number,
            'guest_name'  => $c->check_in_guest_name,
        ]));
    }

    /**
     * YES in the popup: the room's ALL OUT is collected, do not ask again.
     */
    public function collectAllOut($checkInId)
    {
        $ids = $this->openAllOuts()->filter(fn ($s) => $s->stay->id == $checkInId)->pluck('id');
        DB::table('guest_additional_services')->whereIn('id', $ids)->update(['collected_at' => now()]);

        return response()->json(['collected' => $ids->count()]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'reservation_id'   => 'nullable|integer',
            'check_in_id'      => 'nullable|integer',
            'room_number'      => 'required|string',
            'guest_name'       => 'required|string',
            'phone_number'     => 'nullable|string',
            'company_name'     => 'nullable|string',
            'room_type'        => 'nullable|string',
            'booking_type'     => 'nullable|string',
            'service_name'     => 'required|string',
            'no_of_days'       => 'nullable|integer',
            'price_per_day'    => 'nullable|numeric',
            'total_charges'    => 'required|numeric',
            'present_paid'     => 'nullable|numeric',
            'remaining_balance'=> 'nullable|numeric',
            'check_in_date'    => 'nullable|date',
            'check_out_date'   => 'nullable|date',
            'transaction_date' => 'required',
            'payment_mode'     => 'nullable|string',
            'start_time'       => 'nullable|string',
            'end_time'         => 'nullable|string',
            'tariff_by'        => 'nullable|string',
            'payment_status'   => 'nullable|string',
            'account_name'     => 'nullable|string|max:255',
            'booking_id'       => 'nullable|string',
        ]);

        $fromServicesPage = $this->fromServicesPage($request);
        if ($err = $this->servicesPageGuard($request, $validated)) {
            return $err;
        }
        if ($fromServicesPage) {
            // paid more than the price: the charge becomes the paid amount (no minus balance)
            $validated['total_charges'] = max((float) $validated['total_charges'], (float) ($validated['present_paid'] ?? 0));
        }
        if ($fromServicesPage && (float) ($validated['present_paid'] ?? 0) <= 0) {
            // PENDING: nothing received; the Present Paid typed is kept to be paid later with UPDATE
            $validated['payment_mode'] = null;
            $validated['payment_status'] = 'PENDING';
            $pp = round((float) $request->input('pending_paid', 0), 2);
            $validated['pending_paid'] = $pp > 0 ? min($pp, (float) $validated['total_charges']) : null;
        } elseif (!$fromServicesPage && (float) ($validated['present_paid'] ?? 0) <= 0 && (float) $request->input('pending_paid', 0) > 0) {
            // Early Check-In "Payment Pending": keep the amount typed, so Additional Services shows it when it is paid
            $pp = round((float) $request->input('pending_paid', 0), 2);
            $validated['pending_paid'] = min($pp, (float) ($validated['total_charges'] ?? $pp));
        }

        DB::beginTransaction();
        try {
            // Automatically set tariff_by if not provided or set to SELF
            if (empty($validated['tariff_by']) || strtoupper(trim($validated['tariff_by'])) === 'SELF') {
                $authUser = \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : null;
                $validated['tariff_by'] = $authUser ?: ($request->input('user_name') ?: ($request->header('X-User-Name') ?: null));
            }

            // 1. Auto-calculate remaining_balance (do not rely on frontend value)
            $validated['remaining_balance'] = round(
                (float)($validated['total_charges'] ?? 0) - (float)($validated['present_paid'] ?? 0),
                2
            );

            $validated['check_in_guest_name'] = $validated['check_in_guest_name'] ?? $validated['guest_name'];
            $validated['guest_phone_no'] = $validated['guest_phone_no'] ?? ($validated['phone_number'] ?? null);

            // Auto-resolve reservation_id and check_in_id if missing
            if (empty($validated['reservation_id']) || empty($validated['check_in_id'])) {
                $date = date('Y-m-d');
                $time = date('H:i:s');
                $roomNumber = $validated['room_number'];
                
                $checkIn = \App\Models\CheckIn::where('room_number', $roomNumber)
                    ->where('check_in_date', '<=', $date)
                    ->where('status', 'Checked-In')
                    ->latest()
                    ->first();
                    
                $roomMaster = \App\Models\RoomMaster::where('room_number', $roomNumber)
                    ->where('date', $date)
                    ->where('start_time', '<=', $time)
                    ->where('end_time', '>', $time)
                    ->whereNotNull('reservation_id')
                    ->first();

                if ($checkIn) {
                    $validated['check_in_id'] = $validated['check_in_id'] ?? $checkIn->id;
                    $validated['reservation_id'] = $validated['reservation_id'] ?? $checkIn->reservation_id;
                    $validated['booking_id'] = $validated['booking_id'] ?? $checkIn->booking_id;
                    $validated['phone_number'] = $validated['phone_number'] ?? $checkIn->guest_phone_no;
                } elseif ($roomMaster) {
                    $validated['reservation_id'] = $validated['reservation_id'] ?? $roomMaster->reservation_id;
                    $res = \App\Models\Reservation::find($roomMaster->reservation_id);
                    if ($res) {
                        $validated['booking_id'] = $validated['booking_id'] ?? $res->booking_id;
                        $validated['phone_number'] = $validated['phone_number'] ?? $res->phone_no;
                    }
                }
            }

            if (empty($validated['booking_id'])) {
                $roomNumber = $validated['room_number'] ?? null;
                $gName = $validated['guest_name'] ?? null;
                if ($roomNumber) {
                    $cib = \App\Models\CheckIn::where('room_number', $roomNumber)
                        ->when($gName, function($q) use ($gName) {
                            $q->where(function($sub) use ($gName) {
                                $sub->where('check_in_guest_name', 'LIKE', '%'.$gName.'%')
                                    ->orWhere('booking_guest_name', 'LIKE', '%'.$gName.'%');
                            });
                        })
                        ->whereNotNull('booking_id')->where('booking_id', '!=', '')
                        ->latest()->value('booking_id');
                    if ($cib) {
                        $validated['booking_id'] = $cib;
                    } else {
                        $resb = \App\Models\Reservation::where('room_number', 'LIKE', '%'.$roomNumber.'%')
                            ->when($gName, function($q) use ($gName) {
                                $q->where('guest_name', 'LIKE', '%'.$gName.'%');
                            })
                            ->whereNotNull('booking_id')->where('booking_id', '!=', '')
                            ->latest()->value('booking_id');
                        if ($resb) {
                            $validated['booking_id'] = $resb;
                        }
                    }
                }
            }

            // Auto-resolve account_name from AdditionalService master if not provided
            if (empty($validated['account_name'])) {
                $additionalServiceMaster = \App\Models\AdditionalService::findByServiceName($validated['service_name']);
                if ($additionalServiceMaster && $additionalServiceMaster->account_name) {
                    $validated['account_name'] = $additionalServiceMaster->account_name;
                }
            }

            // A multi-room booking can send another room's check_in_id (e.g. the first room's): use the
            // check-in of the room this charge is for, so it lands on that room's ledger
            if (!empty($validated['room_number']) && strpos((string) $validated['room_number'], ',') === false) {
                $room = trim((string) $validated['room_number']);
                $given = !empty($validated['check_in_id']) ? \App\Models\CheckIn::find($validated['check_in_id']) : null;
                if (!$given || trim((string) $given->room_number) !== $room) {
                    $resForRoom = $given->reservation_id ?? ($validated['reservation_id'] ?? null);
                    if ($resForRoom) {
                        $roomCi = \App\Models\CheckIn::where('reservation_id', $resForRoom)
                            ->where('room_number', $room)->latest('id')->first();
                        if ($roomCi) {
                            $validated['check_in_id'] = $roomCi->id;
                        }
                    }
                }
            }

            // 2. Save the additional service record
            $service = GuestAdditionalService::create($validated);

            // 3. If there is a payment, sync to DayAmountTransaction
            if ($service->present_paid > 0) {
                $payMode = strtoupper($service->payment_mode ?? 'CASH');
                
                $bookingId = $validated['booking_id'] ?? null;
                if (!$bookingId) {
                    if ($service->check_in_id) {
                        $ci = \App\Models\CheckIn::find($service->check_in_id);
                        if ($ci) $bookingId = $ci->booking_id;
                    } elseif ($service->reservation_id) {
                        $res = \App\Models\Reservation::find($service->reservation_id);
                        if ($res) $bookingId = $res->booking_id;
                    }
                }

                $shiftedFrom = null;
                if ($service->reservation_id) {
                    $roomShift = \DB::table('room_shifts')->where('reservation_id', $service->reservation_id)
                        ->orderBy('id', 'desc')
                        ->first();
                    $shiftedFrom = $roomShift ? $roomShift->old_room_number : null;
                }

                $transactionData = [
                    'reservation_id'      => $service->reservation_id,
                    'booking_id'          => $bookingId,
                    'room_number'         => $service->room_number ?? $validated['room_number'] ?? null,
                    'shifted_from'        => $shiftedFrom,
                    'company_name'        => $service->company_name ?? $validated['company_name'] ?? null,
                    'guest_name'          => $service->guest_name ?? $validated['guest_name'] ?? null,
                    'check_in_guest_name' => $service->check_in_guest_name ?? $service->guest_name ?? null,
                    'guest_phone_no'      => $service->guest_phone_no ?? $service->phone_number ?? null,
                    'booking_type'        => $service->booking_type ?? $validated['booking_type'] ?? null,
                    'room_type'           => $service->room_type ?? $validated['room_type'] ?? null,
                    'payment_type'        => strtoupper($service->service_name),
                    'adv_type'            => 'EXTRA',
                    'old_amount'          => $service->total_charges,
                    'total_gross'         => $service->total_charges,
                    'old_pay_mode'        => $payMode,
                    'tariff_by'           => $service->tariff_by ?? (\Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : 'FO'),
                    'receipt_date'        => date('Y-m-d', strtotime($service->transaction_date)),
                    'date'                => date('Y-m-d', strtotime($service->transaction_date)),
                    'time'                => (strlen($service->transaction_date) <= 10) ? date('H:i:s') : date('H:i:s', strtotime($service->transaction_date)),
                    'user_name'           => \Illuminate\Support\Facades\Auth::user() ? \Illuminate\Support\Facades\Auth::user()->name : 'FO',
                    'bank'                => null,
                    'guest_additional_service_id' => $service->id,
                ];

                $column = strtolower($payMode);
                $transactionData[$column] = $service->present_paid;

                $adsTx = DayAmountTransaction::create($transactionData);
                // Common receipt: "Rcp-" + the transaction serial, same as every other payment receipt
                $adsTx->receipt_no = 'Rcp-' . str_pad($adsTx->id, 4, '0', STR_PAD_LEFT) . '-' . $payMode . ' ' . (float)$service->present_paid . '/-';
                $adsTx->save();
            }

            DB::commit();

            // 4. Sync to RoomWiseLedger
            if (class_exists('\App\Models\RoomWiseLedger')) {
                $resId = $service->reservation_id;
                if (!$resId && $service->check_in_id) {
                    $ci = \App\Models\CheckIn::find($service->check_in_id);
                    if ($ci) $resId = $ci->reservation_id;
                }
                
                if ($resId) {
                    $checkInsToSync = \App\Models\CheckIn::where('reservation_id', $resId)->get();
                    foreach ($checkInsToSync as $ciSync) {
                        \App\Models\RoomWiseLedger::syncFromCheckIn($ciSync->id);
                    }
                } elseif ($service->check_in_id) {
                    \App\Models\RoomWiseLedger::syncFromCheckIn($service->check_in_id);
                }
            }

            return response()->json($service, 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to save additional service', 'message' => $e->getMessage()], 500);
        }
    }

    private function fromServicesPage(Request $request): bool
    {
        return strtoupper((string) $request->input('source', '')) === 'ADDITIONAL_SERVICES';
    }

    /**
     * Additional Services page rules for users other than Super Admin:
     *  - Per Day Price: the master price (new charge) or the price already saved on the charge (update).
     *  - New charge: any Present Paid can be entered (more than the price raises Total Charges to it).
     *  - Saved charge (e.g. a PENDING one opened again): the amount on it is fixed — pay exactly that, or keep it pending.
     * Early check-in / check-in charges post here with their own computed price, so only that page is checked.
     */
    private function servicesPageGuard(Request $request, array $v, ?GuestAdditionalService $service = null)
    {
        $role = strtolower((string) ($request->user()->role ?? ''));
        if (!$this->fromServicesPage($request) || in_array($role, ['superadmin', 'super_admin'], true)) {
            return null;
        }
        if ($service && (float) $service->present_paid > 0) {
            // part / fully paid charge: the rest can be added (300 -> 800), the paid amount never goes down (no refund)
            $paid = round((float) ($v['present_paid'] ?? 0), 2);
            if ($paid + 0.009 < round((float) $service->present_paid, 2)) {
                return response()->json(['message' => 'Present Paid cannot be less than the amount already paid (₹' . number_format((float) $service->present_paid, 2) . '). Only Super Admin can lower it.'], 422);
            }
        } elseif ($service && (float) $service->pending_paid > 0) {
            // PENDING charge saved with a To Pay amount: paying it cannot be less than that (more is allowed)
            $paid = round((float) ($v['present_paid'] ?? 0), 2);
            if ($paid > 0.009 && $paid + 0.009 < round((float) $service->pending_paid, 2)) {
                return response()->json(['message' => 'Present Paid cannot be less than the To Pay amount (₹' . number_format((float) $service->pending_paid, 2) . ').'], 422);
            }
        } elseif (false && $service) {
            // (old rule, off: a PENDING charge's amount was fixed for users; now any part can be paid)
            $fixed = (float) $service->present_paid > 0
                ? (float) $service->present_paid
                : ((float) $service->pending_paid > 0 ? (float) $service->pending_paid : (float) $service->total_charges);
            $paid = round((float) ($v['present_paid'] ?? 0), 2);
            if ($paid > 0.009 && abs($paid - round($fixed, 2)) > 0.009) {
                return response()->json(['message' => 'The amount of this charge is fixed (₹' . number_format($fixed, 2) . '). Only Super Admin can change it.'], 422);
            }
        }
        $allowed = $service ? $service->price_per_day : null;
        if ($allowed === null) {
            $master = \App\Models\AdditionalService::whereRaw('LOWER(service_name) = ?', [strtolower(trim((string) ($v['service_name'] ?? '')))])->first();
            $allowed = $master ? $master->amount : null;
        }
        if ($allowed !== null && isset($v['price_per_day']) && abs((float) $v['price_per_day'] - (float) $allowed) > 0.009) {
            return response()->json(['message' => 'Only Super Admin can change the Per Day Price.'], 422);
        }
        return null;
    }

    private function syncLedger(GuestAdditionalService $service): void
    {
        $resId = $service->reservation_id;
        if (!$resId && $service->check_in_id) {
            $resId = \App\Models\CheckIn::where('id', $service->check_in_id)->value('reservation_id');
        }
        if ($resId) {
            foreach (\App\Models\CheckIn::where('reservation_id', $resId)->pluck('id') as $ciId) {
                \App\Models\RoomWiseLedger::syncFromCheckIn($ciId);
            }
        } elseif ($service->check_in_id) {
            \App\Models\RoomWiseLedger::syncFromCheckIn($service->check_in_id);
        }
    }

    /**
     * UPDATE from the Additional Services page: change price / nights / Present Paid / pay mode of a saved charge
     * (e.g. pay a PENDING one). Its Day Amount payment row follows: created, changed or removed when nothing is paid.
     */
    public function update(Request $request, $id)
    {
        $service = GuestAdditionalService::findOrFail($id);
        $v = $request->validate([
            'service_name'     => 'nullable|string',
            'no_of_days'       => 'nullable|integer|min:1',
            'price_per_day'    => 'nullable|numeric|min:0',
            'total_charges'    => 'required|numeric|min:0',
            'present_paid'     => 'nullable|numeric|min:0',
            'pending_paid'     => 'nullable|numeric|min:0',
            'payment_mode'     => 'nullable|string',
            'payment_status'   => 'nullable|string',
            'transaction_date' => 'nullable',
        ]);
        $v['service_name'] = $v['service_name'] ?? $service->service_name;
        if ($err = $this->servicesPageGuard($request, $v, $service)) {
            return $err;
        }
        $isSuper = in_array(strtolower((string) ($request->user()->role ?? '')), ['superadmin', 'super_admin'], true);
        if (!$isSuper && $this->fromServicesPage($request)) {
            // kept pending: the To Pay amount can be raised (800 -> 1000), never lowered
            $v['pending_paid'] = max((float) ($v['pending_paid'] ?? 0), (float) $service->pending_paid);
        }

        $total = round((float) $v['total_charges'], 2);
        $paid = round((float) ($v['present_paid'] ?? 0), 2);
        $mode = strtoupper(trim((string) ($v['payment_mode'] ?? '')));
        $total = max($total, $paid); // paid more than the price: the charge becomes the paid amount
        if ($paid > 0 && $mode === '') {
            return response()->json(['message' => 'Select payment mode'], 422);
        }
        $modeCols = ['cash', 'upi', 'bank', 'card', 'credit', 'cheque'];
        if ($paid > 0 && !in_array(strtolower($mode), $modeCols, true)) {
            return response()->json(['message' => "Pay mode {$mode} is not supported."], 422);
        }

        $pendingPaid = null;
        if ($paid <= 0) {
            $pp = round((float) ($v['pending_paid'] ?? 0), 2);
            $pendingPaid = $pp > 0 ? min($pp, $total) : null;
        }
        $tDate = !empty($v['transaction_date']) ? date('Y-m-d H:i:s', strtotime($v['transaction_date'])) : $service->transaction_date;

        DB::beginTransaction();
        try {
            $service->update([
                'service_name'      => $v['service_name'],
                'no_of_days'        => $v['no_of_days'] ?? $service->no_of_days,
                'price_per_day'     => $v['price_per_day'] ?? $service->price_per_day,
                'total_charges'     => $total,
                'present_paid'      => $paid,
                'pending_paid'      => $pendingPaid,
                'remaining_balance' => round($total - $paid, 2),
                'payment_mode'      => $paid > 0 ? $mode : null,
                'payment_status'    => $paid <= 0 ? 'PENDING' : ($paid + 0.009 >= $total ? 'PAID' : 'PARTIAL'),
                'transaction_date'  => $tDate,
            ]);

            $txs = DayAmountTransaction::where('guest_additional_service_id', $service->id)->orderBy('id')->get();
            if ($paid <= 0) {
                // nothing received: no payment row
                DayAmountTransaction::whereIn('id', $txs->pluck('id'))->delete();
            } else {
                $user = $request->user();
                $row = $txs->first() ?? new DayAmountTransaction([
                    'reservation_id'      => $service->reservation_id,
                    'booking_id'          => $service->booking_id ?? \App\Models\CheckIn::where('id', $service->check_in_id)->value('booking_id'),
                    'room_number'         => $service->room_number,
                    'company_name'        => $service->company_name,
                    'guest_name'          => $service->guest_name,
                    'check_in_guest_name' => $service->check_in_guest_name ?? $service->guest_name,
                    'guest_phone_no'      => $service->guest_phone_no ?? $service->phone_number,
                    'booking_type'        => $service->booking_type,
                    'room_type'           => $service->room_type,
                    'adv_type'            => 'EXTRA',
                    'tariff_by'           => $service->tariff_by ?? ($user->name ?? 'FO'),
                    'user_name'           => $user->name ?? 'FO',
                    'guest_additional_service_id' => $service->id,
                ]);
                foreach ($modeCols as $c) {
                    $row->{$c} = null;
                }
                $row->{strtolower($mode)} = $paid;
                $row->payment_type = strtoupper($service->service_name);
                $row->old_amount = $total;
                $row->old_pay_mode = $mode;
                $row->receipt_date = date('Y-m-d', strtotime($tDate));
                $row->date = date('Y-m-d', strtotime($tDate));
                $row->time = date('H:i:s', strtotime($tDate));
                $row->save();
                $row->receipt_no = 'Rcp-' . str_pad($row->id, 4, '0', STR_PAD_LEFT) . '-' . $mode . ' ' . (float) $paid . '/-';
                $row->save();
                // one payment row per charge
                DayAmountTransaction::whereIn('id', $txs->pluck('id')->reject(fn ($i) => $i == $row->id))->delete();
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to update additional service', 'message' => $e->getMessage()], 500);
        }

        $this->syncLedger($service);
        return response()->json($service->fresh());
    }

    public function show(GuestAdditionalService $guestAdditionalService)
    {
        return response()->json($guestAdditionalService);
    }

    public function getGuestDetailsByRoom(Request $request)
    {
        $roomNumber = $request->get('room_number');
        if (!$roomNumber) {
            return response()->json(['error' => 'Room number is required'], 422);
        }

        $date = date('Y-m-d');
        $time = date('H:i:s');

        // Resolve current guest from RoomMaster
        $roomMaster = RoomMaster::where('room_number', $roomNumber)
            ->where('date', $date)
            ->where('start_time', '<=', $time)
            ->where('end_time', '>', $time)
            ->whereNotNull('reservation_id')
            ->first();

        if (!$roomMaster) {
            return response()->json(['error' => 'No active guest found in room ' . $roomNumber], 404);
        }

        $reservation = Reservation::find($roomMaster->reservation_id);
        $checkIn = CheckIn::where('reservation_id', $reservation->id)->first();

        return response()->json([
            'reservation_id'   => $reservation->id,
            'check_in_id'      => $checkIn ? $checkIn->id : null,
            'guest_name'       => $reservation->guest_name,
            'phone_number'     => $reservation->phone_no,
            'company_name'     => $reservation->company_name,
            'room_type'        => $reservation->room_type,
            'booking_type'     => $reservation->booking_type,
            'check_in_date'    => $reservation->check_in_date,
            'check_out_date'   => $reservation->check_out_date,
            'no_of_days'       => $reservation->no_of_nights,
        ]);
    }

    public function destroy($id)
    {
        DB::beginTransaction();
        try {
            $service = GuestAdditionalService::findOrFail($id);
            
            // Delete associated day amount transaction
            DayAmountTransaction::where('guest_additional_service_id', $service->id)->delete();
            
            $resId = $service->reservation_id;
            $checkInId = $service->check_in_id;
            
            $service->delete();
            
            // Sync to RoomWiseLedger
            if (class_exists('\App\Models\RoomWiseLedger')) {
                if (!$resId && $checkInId) {
                    $ci = \App\Models\CheckIn::find($checkInId);
                    if ($ci) $resId = $ci->reservation_id;
                }
                
                if ($resId) {
                    $checkInsToSync = \App\Models\CheckIn::where('reservation_id', $resId)->get();
                    foreach ($checkInsToSync as $ciSync) {
                        \App\Models\RoomWiseLedger::syncFromCheckIn($ciSync->id);
                    }
                } elseif ($checkInId) {
                    \App\Models\RoomWiseLedger::syncFromCheckIn($checkInId);
                }
            }
            
            DB::commit();
            return response()->json(['message' => 'Additional service deleted successfully']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to delete additional service', 'message' => $e->getMessage()], 500);
        }
    }
}
