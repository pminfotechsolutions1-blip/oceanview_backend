<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Money received from outside (not a room guest): saved here and as one Day Amount Transaction row. */
class PaymentReceipt extends Model
{
    protected $fillable = [
        'receipt_no', 'name', 'address', 'description', 'receipt_date', 'receipt_time', 'amount', 'pay_mode',
        'account_id', 'account_name', 'user_name', 'day_amount_transaction_id',
    ];

    protected $casts = [
        'receipt_date' => 'date:Y-m-d',
        'amount' => 'decimal:2',
    ];
}
