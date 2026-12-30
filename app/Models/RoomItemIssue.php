<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A room item given to a room; returned_at null = not returned yet (pending). */
class RoomItemIssue extends Model
{
    protected $fillable = [
        'room_item_id', 'item_name', 'qty', 'check_in_id', 'room_number', 'guest_name',
        'remarks', 'issued_by', 'returned_at', 'returned_by',
        'pending_by', 'pending_role', 'pending_at', 'pending_shift_user',
    ];

    // plain datetime: sent as ISO with "Z", so the browser shows India time correctly
    protected $casts = [
        'returned_at' => 'datetime',
        'pending_at' => 'datetime',
    ];
}
