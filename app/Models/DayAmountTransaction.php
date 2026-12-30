<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DayAmountTransaction extends Model
{
    protected $fillable = [
        'reservation_id',
        'booking_id',
        'phone_number',
        'room_number',
        'shifted_from',
        'company_name',
        'guest_name',
        'check_in_guest_name',
        'guest_phone_no',
        'booking_type',
        'room_type',
        'payment_type',
        'cash',
        'upi',
        'card',
        'credit',
        'cheque',
        'refund',
        'old_amount',
        'old_pay_mode',
        'adv_type',
        'tariff_by',
        'receipt_date',
        'user_name',
        'bank',
        'date',
        'time',
        'receipt_no',
        'guest_additional_service_id',
    ];

    protected $casts = [
        'cash'        => 'decimal:2',
        'upi'         => 'decimal:2',
        'card'        => 'decimal:2',
        'credit'      => 'decimal:2',
        'cheque'      => 'decimal:2',
        'refund'      => 'decimal:2',
        'old_amount'  => 'decimal:2',
        'date'        => 'date:Y-m-d',
        'receipt_date'=> 'date:Y-m-d',
    ];

    protected $appends = ['status', 'account_name'];

    /** REFUND row deleted alone (e.g. Shift History): the expense of its voucher goes too */
    protected static function booted(): void
    {
        static::deleted(function (self $t) {
            if (strtoupper(trim((string) $t->payment_type)) === 'REFUND' && preg_match('/^VOC-(\d+)/i', (string) $t->receipt_no, $m)) {
                \App\Http\Controllers\ExpenseController::removeRefund((int) $m[1]);
            }
        });
    }





    public function toArray()
    {
        $array = parent::toArray();
        
        // Fix for frontend: 'bank' column stores the bank ID/Name, but frontend expects the bank amount.
        $array['bank_id'] = $this->bank;

        $hasOtherPayMode = ((float)($this->cash ?? 0) > 0) 
                        || ((float)($this->upi ?? 0) > 0) 
                        || ((float)($this->card ?? 0) > 0) 
                        || ((float)($this->cheque ?? 0) > 0) 
                        || ((float)($this->credit ?? 0) > 0);

        $payModeUpper = strtoupper(trim((string)($this->old_pay_mode ?: $this->adv_type ?: $this->payment_type ?: '')));
        $isBankMode = !$hasOtherPayMode && (in_array($payModeUpper, ['BANK', 'ONLINE']) || str_contains($payModeUpper, 'BANK'));

        if ($isBankMode) {
            $bankAmt = (float)($this->old_amount > 0 ? $this->old_amount : 0);
            $array['bank'] = number_format($bankAmt, 2, '.', '');
        } else {
            $array['bank'] = '0.00';
        }

        // CRITICAL FIX: For mock transactions (maintenance, room shifts, etc.),
        // Laravel's accessor pipeline overwrites our manually-set status with "Active".
        // We forcefully stamp the raw attribute value AFTER parent::toArray() has run,
        // so no accessor can interfere.
        if (array_key_exists('status', $this->attributes) && !empty($this->attributes['status'])) {
            $array['status'] = $this->attributes['status'];
        }
        
        return $array;
    }

    public function getStatusAttribute($value = null)
    {
        if ($value !== null) {
            return $value;
        }

        $pType = $this->attributes['payment_type'] ?? '';
        $pTypeUpper = strtoupper(trim((string)$pType));
        if ($pTypeUpper !== '' && (
            str_contains($pTypeUpper, 'GUEST') ||
            str_contains($pTypeUpper, 'EDIT') ||
            str_contains($pTypeUpper, 'BREAKFAST') ||
            str_contains($pTypeUpper, 'CANCEL') ||
            str_contains($pTypeUpper, 'TIME UPDATE') ||
            str_contains($pTypeUpper, 'CHECKOUTTIME') ||
            str_contains($pTypeUpper, 'CHECKOUT') ||
            str_contains($pTypeUpper, 'SETTLEMENT') ||
            str_contains($pTypeUpper, 'EARLY CHECK') ||
            str_contains($pTypeUpper, 'EXTRA') ||
            in_array($pTypeUpper, ['CHECKOUT (TIME UPDATE)', 'CHECKOUT (TTIME UPDATE)', 'CHECKOUTTIME(UPDATE)', 'CH-OUT (TIME UPDATE)', 'CH-OUT(TIME UPDATE)', 'CH OUT (TIME UPDATE)', 'GUEST (GST NO & COMPANY NAME)', 'GUEST (COMPANY NAME)', 'GUEST (GST NO)', 'BREAKFAST (TODAY)', 'CHECK IN (EDIT)', 'CHECK IN (NAME EDIT)', 'CHECK IN (PHONE EDIT)', 'RESERVATION (CANCEL)'])
        )) {
            return $pType;
        }

        if (array_key_exists('status', $this->attributes) && !empty($this->attributes['status'])) {
            return $this->attributes['status'];
        }

        // Bypassing fallback logic for mock transactions generated in shift reports.
        // Mock transactions have non-numeric IDs like 'MNT-123' or 'SF-123'.
        if (is_string($this->id) && !is_numeric($this->id)) {
            return $this->attributes['status'] ?? 'Active';
        }

        if ($this->reservation_id) {
            $checkIn = \App\Models\CheckIn::where('reservation_id', $this->reservation_id)->latest('id')->first();
            if ($checkIn) {
                return $checkIn->status;
            }
            $res = \App\Models\Reservation::find($this->reservation_id);
            if ($res) {
                return $res->status;
            }
        }

        return $pType ?: 'Active';
    }

    public function getAccountNameAttribute()
    {
        // 1. If explicit attribute is set, return it
        if (array_key_exists('account_name', $this->attributes) && !empty($this->attributes['account_name'])) {
            return $this->attributes['account_name'];
        }

        // 2. If bank is set, resolve it
        if ($this->bank && trim((string)$this->bank) !== '' && trim((string)$this->bank) !== '0') {
            if (is_numeric($this->bank)) {
                static $accountsCache = [];
                $bankId = (int)$this->bank;
                if (!isset($accountsCache[$bankId])) {
                    $acc = \App\Models\AccountName::find($bankId);
                    $accountsCache[$bankId] = $acc ? $acc->account_name : $this->bank;
                }
                return $accountsCache[$bankId];
            }
            return $this->bank;
        }

        // 3. Fallback to Extra Services if adv_type is EXTRA
        if (strtoupper(trim((string)$this->adv_type)) === 'EXTRA') {
            $service = \App\Models\GuestAdditionalService::where('room_number', $this->room_number)
                ->where('service_name', $this->payment_type)
                ->whereDate('transaction_date', $this->date)
                ->first();
            if ($service && trim((string)$service->account_name) !== '') {
                return trim($service->account_name);
            }
        }

        // 4. Resolve from Company Master based on company_name
        $compName = trim((string)($this->company_name ?? ''));
        if (empty($compName) && $this->reservation_id) {
            $compName = trim((string)(\App\Models\CheckIn::where('reservation_id', $this->reservation_id)->value('company_name') ?? ''));
            if (empty($compName)) {
                $compName = trim((string)(\App\Models\Reservation::where('id', $this->reservation_id)->value('company_name') ?? ''));
            }
        }
        if (empty($compName) && $this->room_number) {
            $compName = trim((string)(\App\Models\CheckIn::where('room_number', $this->room_number)->latest()->value('company_name') ?? ''));
        }

        if (!empty($compName)) {
            static $companyCache = [];
            $compKey = strtoupper($compName);
            if (!array_key_exists($compKey, $companyCache)) {
                $companyCache[$compKey] = \App\Models\Company::whereRaw('UPPER(company_name) = ?', [$compKey])->first();
            }
            // the company's account when this transaction was made, not the one it has now
            $account = $companyCache[$compKey]?->accountNameAt($this->attributes['created_at'] ?? null);
            if (!empty($account)) {
                return $account;
            }
        }

        return null;
    }

    /**
     * Leave out credit-only rows (e.g. "Check Out (Early)" on credit) of a room whose credit was cleared in
     * Credit Clearance: that money now shows as the CREDIT CLEARANCE row, so the credit must not count twice.
     * The rows stay in the table (deleting the clearance brings them back).
     */
    public function scopeWithoutClearedCredit($query)
    {
        $t = $this->getTable();
        return $query->whereRaw("NOT (
            COALESCE({$t}.credit, 0) > 0
            AND COALESCE({$t}.cash, 0) + COALESCE({$t}.upi, 0) + COALESCE({$t}.card, 0) + COALESCE({$t}.cheque, 0) = 0
            AND UPPER(COALESCE({$t}.payment_type, '')) <> 'CREDIT CLEARANCE'
            AND EXISTS (
                SELECT 1 FROM credit_clearance_items cci
                LEFT JOIN check_ins cci_ci ON cci_ci.id = cci.check_in_id
                WHERE cci.room_number = {$t}.room_number
                  AND (
                    ({$t}.reservation_id IS NOT NULL AND cci_ci.reservation_id = {$t}.reservation_id)
                    OR ({$t}.reservation_id IS NULL AND cci.booking_id = {$t}.booking_id)
                  )
            )
        )");
    }

    /**
     * ROOM ADVANCE: everything the room has paid up to this payment = its share of the booking's reservation advance
     * + its room advances so far (this one included). null when it has no check-in.
     */
    public static function roomPaidSoFar($id): ?float
    {
        $tx = static::query()->whereKey($id)->toBase()->first();
        $stays = $tx && $tx->reservation_id ? CheckIn::where('reservation_id', $tx->reservation_id)->count() : 0;
        if (!$stays) {
            return null;
        }
        $waiting = (int) Reservation::where('id', $tx->reservation_id)
            ->whereNotIn('status', ['Checked-In', 'Checked-Out'])->value('no_of_rooms');
        $rooms = $stays + max(0, $waiting);

        $paid = fn ($types) => static::where('reservation_id', $tx->reservation_id)->whereIn('payment_type', $types)->where('old_amount', '>', 0);
        $share = (float) $paid(['RESERVATION ADVANCE', 'RESERVATION UPDATE ADVANCE'])->sum('old_amount') / $rooms;
        $own = (float) $paid(['ROOM ADVANCE'])->where('id', '<=', $tx->id)
            ->when($rooms > 1, fn ($q) => $q->where('room_number', $tx->room_number))
            ->sum('old_amount');

        return round($share + $own, 2);
    }
}
