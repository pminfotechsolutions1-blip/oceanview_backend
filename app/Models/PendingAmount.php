<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PendingAmount extends Model
{
    use HasFactory;

    protected $fillable = [
        'original_id',
        'room_number',
        'company_name',
        'booking_id',
        'guest_name',
        'status',
        'bill_amt',
        'pay',
        'total_balance',
        'type',
        'shift_id',
        'user_name', // who marked it pending: kept as is when the shift changes
    ];
}
