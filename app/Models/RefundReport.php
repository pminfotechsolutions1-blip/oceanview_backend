<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RefundReport extends Model
{
    /** Expenses account chosen in the Vocher popup (not a column; null = keep / find it) */
    public ?int $expenseAccountId = null;

    /** Every refund voucher is also an entry in Expenses: it is made, changed and deleted with the voucher */
    protected static function booted(): void
    {
        // its id is its VOC number: taken from the series shared with expenses
        static::creating(function (self $r) {
            if (!$r->id && ($n = \App\Http\Controllers\ExpenseController::nextVoucherNumber())) {
                $r->id = $n;
            }
        });
        static::saved(fn (self $r) => \App\Http\Controllers\ExpenseController::syncRefund($r));
        static::deleted(fn (self $r) => \App\Http\Controllers\ExpenseController::removeRefund((int) $r->id));
    }

    protected $fillable = [
        'room_number',
        'company_name',
        'booking_id',
        'reservation_id',
        'check_in_id',
        'refund_amount',
        'pay_mode',
        'phone_pay_number',
        'phone_pay_name',
        'pay_by',
        'date',
        'time',
        'remarks'
    ];
}
