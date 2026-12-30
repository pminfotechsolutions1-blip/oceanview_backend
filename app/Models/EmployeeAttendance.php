<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Attendance: one employee, one shift date, IN / OUT photo with the exact time. */
class EmployeeAttendance extends Model
{
    protected $fillable = [
        'employee_id', 'attendance_date', 'shift_timing_id', 'shift_name', 'shift_in', 'shift_out', 'late_after',
        'in_at', 'in_photo', 'in_by', 'late_allowed_by', 'out_at', 'out_photo', 'out_by', 'early_out_allowed_by',
        'edited_by', 'edited_at', 'edit_note',
    ];

    protected $casts = ['attendance_date' => 'date:Y-m-d', 'in_at' => 'datetime', 'out_at' => 'datetime', 'edited_at' => 'datetime'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
