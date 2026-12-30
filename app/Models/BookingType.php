<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class BookingType extends Model
{
    /** @use HasFactory<BookingTypeFactory> */
    use HasFactory;

    protected $fillable = [
        'type_name',
    ];
}
