<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditClearance extends Model
{
    protected $fillable = ['amount', 'trans_date', 'trans_no', 'receipt_no', 'pay_mode', 'credit_company', 'total_paid', 'user_id', 'user_name'];

    public function items()
    {
        return $this->hasMany(CreditClearanceItem::class);
    }
}
