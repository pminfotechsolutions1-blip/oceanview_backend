<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CheckInTime extends Model
{
    protected $table = 'check_in_times';

    protected $fillable = [
        'checkin_id',
        'time',
    ];
}
