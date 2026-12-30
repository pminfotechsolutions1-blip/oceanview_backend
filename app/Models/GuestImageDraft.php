<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GuestImageDraft extends Model
{
    protected $fillable = [
        'phone_number',
        'guest_name',
        'room_number',
        'images',
        'user_name',
        'notes',
        'status',
        'moved_to_id',
        'moved_at',
    ];

    protected $casts = [
        'images' => 'array',
        'moved_at' => 'datetime',
    ];
}
