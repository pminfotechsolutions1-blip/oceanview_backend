<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Masters -> Beverages: history of the UPI account that receives beverages UPI money (latest = current). */
class BeverageUpiAccount extends Model
{
    protected $fillable = ['account_name', 'user_name'];

    /** Account for beverages UPI now: the latest selection, else the first Account Names entry. */
    public static function current(): ?string
    {
        $acc = static::orderByDesc('id')->value('account_name')
            ?: AccountName::orderBy('id')->value('account_name');

        return $acc ? trim($acc) : null;
    }
}
