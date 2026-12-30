<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Attendance: employee type master (FRONT OFFICE, HOUSE KEEPING, SERVICE BOY ...). */
class EmployeeType extends Model
{
    protected $fillable = ['type_name'];

    public function shiftTimings()
    {
        return $this->hasMany(ShiftTiming::class);
    }
}
