<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockSale extends Model
{
    protected $fillable = [
        'sale_date',
        'stock_item_id',
        'check_in_id',
        'item_name',
        'qty',
        'rate',
        'amount',
        'room_number',
        'guest_name',
        'pay_mode',
        'account_name',
        'remarks',
        'user_name',
    ];

    /**
     * A UPI sale takes the Beverages UPI account (Masters -> Beverages) of the moment it becomes UPI,
     * so changing that account later does not move older sales.
     */
    protected static function booted()
    {
        static::saving(function (StockSale $s) {
            if (strtoupper(trim((string) $s->pay_mode)) === 'UPI') {
                if (trim((string) $s->account_name) === '') {
                    $s->account_name = BeverageUpiAccount::current();
                }
            } else {
                $s->account_name = null;
            }
        });
    }

    protected $casts = [
        'sale_date' => 'date:Y-m-d',
        'qty' => 'integer',
        'rate' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    /**
     * Status label in the reports: "Beverages (ITEM xN)", or "Pending Beverages (ITEM xN)" for a PENDING sale
     * that was moved to Pending (Pending Actions -> PENDING) or carried into a later shift / day.
     */
    public function reportLabel(bool $carried = false): string
    {
        $pending = strtoupper((string) $this->pay_mode) === 'PENDING' && ($carried
            || PendingAmount::where('original_id', 'STK-' . $this->id)->where('status', 'PENDING AMOUNT')->exists());

        return ($pending ? 'Pending Beverages (' : 'Beverages (') . $this->item_name . ' x' . (int) $this->qty . ')';
    }

    public function checkIn()
    {
        return $this->belongsTo(CheckIn::class, 'check_in_id');
    }

    /**
     * Booking id / company / phone of the stay this sale was entered for (dashboard room Beverages),
     * empty for a counter sale with no check-in.
     */
    public function stayInfo(): array
    {
        $ci = $this->check_in_id ? $this->checkIn : null;

        return [
            'booking_id' => $ci ? (string) ($ci->booking_id ?? '') : '',
            'company_name' => $ci ? (string) ($ci->company_name ?? '') : '',
            'phone' => $ci ? (string) ($ci->guest_phone_no ?? '') : '',
            'reservation_id' => $ci->reservation_id ?? null,
        ];
    }
}
