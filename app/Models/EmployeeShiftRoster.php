<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Attendance: which shift an employee works.
 *  type "monthly": days from_day..to_day of EVERY month (e.g. 1-10 SHIFT A)
 *  type "date":    one exact date (from_date = to_date), overrides the monthly pattern that day
 */
class EmployeeShiftRoster extends Model
{
    protected $fillable = ['employee_id', 'shift_timing_id', 'type', 'from_day', 'to_day', 'from_date', 'to_date', 'created_by'];

    protected $casts = ['from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d', 'from_day' => 'integer', 'to_day' => 'integer'];

    public function shiftTiming()
    {
        return $this->belongsTo(ShiftTiming::class);
    }

    /**
     * The row that decides the shift on a date: a date override first, else the monthly day range
     * (shorter range first, newest on a tie).
     */
    public static function activeFor(int $employeeId, string $date): ?self
    {
        $override = static::where('employee_id', $employeeId)->where('type', 'date')
            ->whereDate('from_date', '<=', $date)->whereDate('to_date', '>=', $date)
            ->orderByDesc('id')->first();
        if ($override) {
            return $override;
        }
        $day = Carbon::parse($date)->day;
        return static::where('employee_id', $employeeId)->where('type', 'monthly')
            ->where('from_day', '<=', $day)->where('to_day', '>=', $day)
            ->orderByRaw('(to_day - from_day) ASC')->orderByDesc('id')
            ->first();
    }
}
