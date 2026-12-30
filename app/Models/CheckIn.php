<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CheckIn extends Model
{
    protected $fillable = [
        // commission amounts edited on the Invoice Modification page (NULL = use company master %)
        'inv_commission',
        'inv_comm_gst',
        'inv_tcs',
        'inv_tds',
        'reservation_id',
        'room_id',
        'room_number',
        'booking_guest_name',
        'booking_phone_no',
        'check_in_guest_name',
        'guest_phone_no',
        'id_proof_no',
        'id_proof_type',
        'state',
        'district_name',
        'address',
        'check_in_date',
        'check_in_time',
        'check_out_date',
        'check_out_time',
        'visiting_purpose',
        'booking_type',
        'room_type',
        'ep_cp_plan',
        'company_name',
        'booking_id',
        'no_of_nights',
        'no_of_guests',
        'child',
        'citizenship',
        'country_name',
        'status',
        'cust_gst_company',
        'customer_gst_no',
        'credit_company',
        'is_credit',
        'total_gross',
        'original_gross',
        'hike_price',
        'total_tax',
        'total_charges',
        'room_charges',
        'advance_amt',
        'balance_amt',
        'credit',
        'pay_mode',
        'remarks',
        'reference',
        'payment_status',
        'bank',
        'original_check_in_time',
        'original_check_out_time',
        'original_check_in_date',
        'original_check_out_date',
        'print_bill',
        'guest_images',
        'breakfast_shifted_to_today',
        'tariff_by',
        'low_price',
        'low_price_approved',
        'low_price_changed_by',
    ];

    protected $appends = ['visit_count'];

    public function getVisitCountAttribute()
    {
        return self::visitNumber($this->guest_phone_no ?: $this->booking_phone_no, $this->check_in_date, $this->reservation_id);
    }

    /**
     * Paid amount of this room when its booking has other rooms too (the booking's advance is shared by them);
     * null for a single-room booking.
     */
    public function sharedBookingPaid(): ?float
    {
        if (!$this->reservation_id) {
            return null;
        }
        $shared = static::where('reservation_id', $this->reservation_id)->where('id', '!=', $this->id)->exists()
            || Reservation::where('id', $this->reservation_id)->where('no_of_rooms', '>', 0)
                ->whereNotIn('status', ['Checked-In', 'Checked-Out'])->exists();

        return $shared ? (float) $this->advance_amt : null;
    }

    /**
     * Which visit of the guest this stay is (1 = first time): the earlier days the phone's owner really checked
     * in, plus this one. Bookings never checked in, other rooms / bookings of the same day and bookings made for
     * others with a shared number (the hotel's own phone, an agent's) are not visits.
     */
    public static function visitNumber($phone, $date, $reservationId): int
    {
        if (empty($phone) || empty($date)) {
            return 1;
        }

        // One query per phone number in a request
        static $stays = [];
        $stays[$phone] ??= self::where('guest_phone_no', $phone)->toBase()->get(['reservation_id', 'check_in_date']);

        $day = \Carbon\Carbon::parse($date)->format('Y-m-d');

        return 1 + $stays[$phone]
            ->filter(fn ($s) => $s->reservation_id != $reservationId && substr((string) $s->check_in_date, 0, 10) < $day)
            ->map(fn ($s) => substr((string) $s->check_in_date, 0, 10))
            ->unique()
            ->count();
    }

    /**
     * Date the stay's nights are counted from: the reservation date when it is earlier than the actual
     * check-in date (reserved for the 5th, arrived on the 6th: charged from the 5th), else check_in_date.
     */
    public function stayStartDate(): ?string
    {
        if (empty($this->check_in_date)) {
            return null;
        }
        $ciDate = \Carbon\Carbon::parse($this->check_in_date)->format('Y-m-d');
        if ($this->reservation_id) {
            static $resDates = [];
            if (!array_key_exists($this->reservation_id, $resDates)) {
                $resDates[$this->reservation_id] = \App\Models\Reservation::where('id', $this->reservation_id)->value('check_in_date');
            }
            $resDate = $resDates[$this->reservation_id];
            if ($resDate) {
                $resDate = \Carbon\Carbon::parse($resDate)->format('Y-m-d');
                if ($resDate < $ciDate) {
                    return $resDate;
                }
            }
        }
        return $ciDate;
    }

    /**
     * The stay's check-out time was updated (a "CH-OUT (TIME UPDATE)" row exists): the guest agreed a new
     * check-out time, so checking out by it is a normal Check Out, never "Check Out (Early)".
     */
    public function hasCheckoutTimeUpdate(): bool
    {
        static $cache = [];
        $key = $this->id ?? spl_object_id($this);
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $q = \App\Models\DayAmountTransaction::where('room_number', (string) $this->room_number)
            ->where(function ($w) {
                $w->whereRaw("UPPER(COALESCE(payment_type,'')) LIKE '%TIME UPDATE%'")
                  ->orWhereRaw("UPPER(COALESCE(adv_type,'')) LIKE '%TIME UPDATE%'")
                  ->orWhereRaw("UPPER(COALESCE(payment_type,'')) LIKE '%CHECKOUTTIME%'");
            });
        if ($this->reservation_id) {
            $q->where('reservation_id', $this->reservation_id);
        } elseif ($this->booking_id) {
            $q->where('booking_id', $this->booking_id);
        } else {
            return $cache[$key] = false;
        }

        return $cache[$key] = $q->exists();
    }

    /**
     * After a tariff/gross change on a checked-out CREDIT stay, re-derive the credit amount
     * (gross - everything paid) and push it to every place that stores it: check_ins.credit,
     * the checkout credit DAT row, credit_accounts and room_wise_ledgers.
     * Audit DAT rows (edits / time updates) never carry money, so their credit is cleared.
     */
    public function syncCreditTotals(): void
    {
        $isCheckedOut = in_array(strtoupper(trim((string) $this->status)), ['CHECKED-OUT', 'CHECKED OUT']);
        $isCredit = (bool) $this->is_credit || strtoupper((string) $this->pay_mode) === 'CREDIT';
        if (!$isCheckedOut || !$isCredit) {
            return;
        }

        $gross = (float) ($this->total_gross ?? 0);
        $paid = (float) ($this->advance_amt ?? 0);
        $credit = round(max(0, $gross - $paid), 2);

        // A multi-room reservation shares its reservation id: this room's rows only, or editing room 204
        // updates room 203's checkout credit row and 204 never gets its own. A single-room reservation keeps
        // matching on the reservation alone (its rows may carry the room it was shifted from).
        $isMultiRoom = $this->reservation_id
            && CheckIn::where('reservation_id', $this->reservation_id)->count() > 1;

        \Illuminate\Support\Facades\DB::transaction(function () use ($credit, $gross, $isMultiRoom) {
            CheckIn::where('id', $this->id)->update(['credit' => $credit, 'balance_amt' => 0, 'is_credit' => true]);
            $this->credit = $credit;
            $this->balance_amt = 0;
            $this->is_credit = true;

            $txScope = function ($q) use ($isMultiRoom) {
                if ($this->reservation_id) {
                    $q->where('reservation_id', $this->reservation_id);
                    if ($isMultiRoom) {
                        $q->where('room_number', (string) $this->room_number);
                    }
                } else {
                    $q->where('booking_id', $this->booking_id)->where('room_number', (string) $this->room_number);
                }
            };

            // Checkout credit row (Check Out / Check Out (Early) / Late Checkout / CHECKOUT PAY), latest one
            $checkoutTx = \App\Models\DayAmountTransaction::where($txScope)
                ->where(function ($q) {
                    $q->whereRaw("UPPER(payment_type) LIKE 'CHECK OUT%'")
                        ->orWhereRaw("UPPER(payment_type) LIKE 'CHECKOUT%'")
                        ->orWhereRaw("UPPER(payment_type) LIKE 'LATE CHECKOUT%'");
                })
                ->whereRaw("UPPER(payment_type) NOT LIKE '%TIME UPDATE%'")
                ->whereRaw("UPPER(payment_type) NOT LIKE '%ROLL%'")
                ->where(function ($q) {
                    $q->where('credit', '>', 0)->orWhereRaw("UPPER(COALESCE(old_pay_mode,'')) = 'CREDIT'");
                })
                ->orderByDesc('id')
                ->first();
            if ($checkoutTx) {
                \App\Models\DayAmountTransaction::where('id', $checkoutTx->id)
                    ->update(['credit' => $credit, 'old_amount' => $credit]);
            } elseif ($credit > 0) {
                // Checked out fully paid (no credit row), then the tariff was raised: the unpaid
                // part is credit, so log it as the stay's checkout credit transaction
                $isEarly = false;
                if (!empty($this->check_in_date) && (int) $this->no_of_nights > 0 && !empty($this->check_out_date)) {
                    $sched = \Carbon\Carbon::parse($this->stayStartDate())->addDays((int) $this->no_of_nights)->format('Y-m-d');
                    $isEarly = \Carbon\Carbon::parse($this->check_out_date)->format('Y-m-d') < $sched
                        && !$this->hasCheckoutTimeUpdate();
                }
                $user = \Illuminate\Support\Facades\Auth::user()?->name ?? ($this->tariff_by ?: 'FO');
                \App\Models\DayAmountTransaction::create([
                    'reservation_id'      => $this->reservation_id,
                    'booking_id'          => $this->booking_id,
                    'room_number'         => $this->room_number,
                    'company_name'        => $this->company_name,
                    'guest_name'          => $this->check_in_guest_name,
                    'check_in_guest_name' => $this->check_in_guest_name,
                    'guest_phone_no'      => $this->guest_phone_no,
                    'phone_number'        => $this->guest_phone_no,
                    'booking_type'        => $this->booking_type,
                    'room_type'           => $this->room_type,
                    'payment_type'        => $isEarly ? 'Check Out (Early)' : 'CHECKOUT PAY',
                    'adv_type'            => $isEarly ? 'CHECKOUT (EARLY)' : 'CHECKOUT PAY',
                    'user_name'           => $user,
                    'tariff_by'           => $user,
                    'receipt_date'        => $this->check_out_date,
                    'date'                => $this->check_out_date,
                    'time'                => $this->check_out_time,
                    'old_amount'          => $credit,
                    'old_pay_mode'        => 'CREDIT',
                    'cash'                => 0,
                    'upi'                 => 0,
                    'card'                => 0,
                    'cheque'              => 0,
                    'credit'              => $credit,
                    'bank'                => $this->bank,
                ]);
            }

            // Audit rows carry no money
            \App\Models\DayAmountTransaction::where($txScope)
                ->where('credit', '>', 0)
                ->where(function ($q) {
                    $q->whereRaw("UPPER(payment_type) LIKE '%TIME UPDATE%'")
                        ->orWhereRaw("UPPER(payment_type) LIKE '%(EDIT)%'")
                        ->orWhereRaw("UPPER(payment_type) LIKE '%NAME EDIT%'")
                        ->orWhereRaw("UPPER(payment_type) LIKE '%PHONE EDIT%'")
                        ->orWhereRaw("UPPER(payment_type) LIKE '%TARIFF%'")
                        ->orWhereRaw("UPPER(payment_type) LIKE 'CHECK IN UPDATE%'")
                        ->orWhereRaw("UPPER(payment_type) LIKE 'CHECK IN CONTINUE%'");
                })
                ->update(['credit' => 0, 'old_pay_mode' => null]);

            foreach (\App\Models\CreditAccount::where('check_in_id', $this->id)->get() as $ca) {
                $ca->update([
                    'tariff'         => $this->room_charges ?? $ca->tariff,
                    'total_rent'     => $gross,
                    'total_tax'      => $this->total_tax ?? $ca->total_tax,
                    'total_bill'     => $gross,
                    'advance_paid'   => (float) ($this->advance_amt ?? 0),
                    'balance_amount' => round(max(0, $credit - (float) ($ca->paid_amount ?? 0)), 2),
                ]);
            }
        });

        \App\Models\RoomWiseLedger::syncFromCheckIn($this->id);
    }

    protected $casts = [
        'original_gross' => 'decimal:2',
        'hike_price' => 'decimal:2',
        'is_credit' => 'boolean',
        'print_bill' => 'boolean',
        'breakfast_shifted_to_today' => 'boolean',
        'low_price' => 'boolean',
        'low_price_approved' => 'boolean',
        'original_check_in_date' => 'date:Y-m-d',
        'original_check_out_date' => 'date:Y-m-d',
        'guest_images' => 'array',
    ];
}
