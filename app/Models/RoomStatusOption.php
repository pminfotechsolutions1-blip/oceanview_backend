<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RoomStatusOption extends Model
{
    protected $fillable = [
        'name',
        'is_active',
    ];
}
