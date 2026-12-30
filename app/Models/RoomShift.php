<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RoomShift extends Model
{
    protected $fillable = [
        'reservation_id',
        'guest_name',
        'booking_type',
        'room_type',
        'check_in_date',
        'check_out_date',
        'old_room_id',
        'new_room_id',
        'old_room_number',
        'new_room_number',
        'shift_date',
        'shift_time',
        'department_name',
        'category',
        'issue_type',
        'remarks',
        'company_name',
        'user_name',
        'tariff_by',
    ];

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }
}
