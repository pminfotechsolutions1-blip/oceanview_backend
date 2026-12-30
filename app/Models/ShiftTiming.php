<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Attendance: shift timings master (A / B / C per employee type, with in / out / late-after times). */
class ShiftTiming extends Model
{
    protected $fillable = ['employee_type_id', 'shift_name', 'in_time', 'out_time', 'late_after', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function employeeType()
    {
        return $this->belongsTo(EmployeeType::class);
    }
}
