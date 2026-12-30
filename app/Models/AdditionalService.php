<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AdditionalService extends Model
{
    use HasFactory;

    protected $fillable = [
        'service_name',
        'amount',
        'calculation_type',
        'account_name',
    ];

    /**
     * Master row for a guest service name. Exact name first, then a loose match that ignores spaces,
     * hyphens and a trailing "CHARGES" — so "EARLY CHECK-IN CHARGES" (saved at check-in) finds "EARLY CHECKIN".
     */
    public static function findByServiceName($name)
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }
        $exact = self::whereRaw('LOWER(service_name) = ?', [strtolower($name)])->first();
        if ($exact) {
            return $exact;
        }
        $norm = fn ($s) => preg_replace('/CHARGES?$/', '', preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $s)));
        $key = $norm($name);
        return $key === '' ? null : self::all()->first(fn ($m) => $norm($m->service_name) === $key);
    }
}
