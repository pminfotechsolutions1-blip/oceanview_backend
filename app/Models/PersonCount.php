<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PersonCount extends Model
{
    /** @use HasFactory<PersonCountFactory> */
    use HasFactory;

    protected $fillable = [
        'number_of_persons',
    ];
}
