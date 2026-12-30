<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockInItem extends Model
{
    protected $fillable = [
        'stock_in_id',
        'stock_item_id',
        'item_name',
        'qty',
        'amount',
    ];

    protected $casts = [
        'qty' => 'integer',
        'amount' => 'decimal:2',
    ];

    public function stockIn()
    {
        return $this->belongsTo(StockIn::class);
    }
}
