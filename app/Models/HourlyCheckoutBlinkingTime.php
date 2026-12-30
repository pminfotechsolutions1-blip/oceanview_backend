<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HourlyCheckoutBlinkingTime extends Model
{
    use HasFactory;

    protected $table = 'hourly_checkout_blinking_times';

    protected $fillable = [
        'blinking_minutes',
        'is_active',
    ];

    protected $casts = [
        'blinking_minutes' => 'integer',
        'is_active'        => 'boolean',
    ];
}
