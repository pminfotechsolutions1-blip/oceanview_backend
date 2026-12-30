<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShiftHandover extends Model
{
    protected $fillable = [
        'shift_id',
        'handed_over_to',
        'expected_cash',
        'actual_cash',
        'expected_upi',
        'actual_upi',
        'expected_card',
        'actual_card',
        'difference_amount',
        'notes',
    ];

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }
}
