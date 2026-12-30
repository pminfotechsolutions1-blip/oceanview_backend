<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// How many CP guests of a stay ate / did not eat the complimentary breakfast on a date
class ComplimentaryBreakfast extends Model
{
    protected $fillable = [
        'date',
        'check_in_id',
        'booking_id',
        'room_number',
        'persons',
        'ate',
        'not_ate',
        'user_name',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'persons' => 'integer',
        'ate' => 'integer',
        'not_ate' => 'integer',
    ];
}
