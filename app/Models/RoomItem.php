<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Masters -> Room Items: things lent to a room (ALL OUT, IRON BOX ...); total_qty = how many the hotel has.
 * remind_from / remind_to / remind_count: every day in that time window the "COLLECT ITEM" popup comes remind_count times.
 */
class RoomItem extends Model
{
    protected $fillable = ['item_name', 'total_qty', 'remind_from', 'remind_to', 'remind_count'];
}
