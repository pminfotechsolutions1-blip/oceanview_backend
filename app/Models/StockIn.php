<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockIn extends Model
{
    protected $fillable = [
        'entry_date',
        'remarks',
        'total_qty',
        'total_amount',
        'user_name',
    ];

    protected $casts = [
        'entry_date' => 'date:Y-m-d',
        'total_qty' => 'integer',
        'total_amount' => 'decimal:2',
    ];

    public function items()
    {
        return $this->hasMany(StockInItem::class);
    }
}
