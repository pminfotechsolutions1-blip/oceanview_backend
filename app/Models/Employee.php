<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Attendance: an employee (type + shift, salary, weekly off, documents). */
class Employee extends Model
{
    public const DOCUMENTS = ['person_photo', 'aadhar_proof', 'bio_data', 'bank_details'];

    protected $fillable = [
        'employee_name', 'phone_no', 'email', 'designation', 'employee_type_id', 'shift_timing_id', 'shift_timing_ids', 'shift_times',
        'in_time', 'out_time', 'late_after',
        'weekly_off', 'join_date', 'salary', 'remark', 'person_photo', 'aadhar_proof', 'bio_data', 'bank_details', 'is_active',
    ];

    protected $casts = ['is_active' => 'boolean', 'salary' => 'float', 'weekly_off' => 'integer', 'shift_timing_ids' => 'array', 'shift_times' => 'array'];

    public function employeeType()
    {
        return $this->belongsTo(EmployeeType::class);
    }

    public function shiftTiming()
    {
        return $this->belongsTo(ShiftTiming::class);
    }
}
