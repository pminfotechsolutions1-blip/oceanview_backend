<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockItem extends Model
{
    protected $fillable = [
        'item_name',
        'price',
    ];

    protected $casts = [
        'price' => 'decimal:2',
    ];
}
