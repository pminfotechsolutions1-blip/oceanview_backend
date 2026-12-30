<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CheckoutRequest extends Model
{
    protected $fillable = [
        'check_in_id',
        'reservation_id',
        'room_number',
        'guest_name',
        'guest_phone_no',
        'booking_type',
        'status',
        'requested_by',
        'requested_at',
        'completed_by',
        'completed_at',
        'remarks',
    ];

    protected $casts = [
        'requested_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function checkIn()
    {
        return $this->belongsTo(CheckIn::class);
    }
}
