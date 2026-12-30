<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceSetting extends Model
{
    protected $fillable = ['check_in_offset', 'reservation_offset', 'prefix', 'start_number', 'padding'];
}
