<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyMaster extends Model
{
    protected $fillable = [
        'company_name',
        'booking_type',
        'room_type',
        'payment_mode',
        'food_plan',
        'reference',
        'remark',
        'payment_type',
        'bill_generate',
        'complimentary_water_bottle',
        'guest_name',
        'phone_no',
        'booking_id_method',
        'booking_id_code',
        'remarks',
        'reference',
        'gross_amount',
        'breakfast_plans',
        'room_types',
        'booking_types',
        'payment_modes',
        'commission_percentage',
        'gst_on_commission_percentage',
        'tds_percentage',
        'tcs_percentage',
        'gst_percentage',

        // Rates
        'single_person_rate',
        'double_person_rate',
        'triple_person_rate',
        'quad_person_rate',

        // Timings
        'check_in_time',
        'check_out_time',
        'time_set',

        // Early Check In Settings
        'early_check_in_start_time',
        'early_check_in_end_time',
        'early_check_in_amount',
        'checkout_blinking_time',
    ];

    protected $casts = [
        'commission_percentage' => 'decimal:2',
        'gst_on_commission_percentage' => 'decimal:2',
        'tds_percentage' => 'decimal:2',
        'tcs_percentage' => 'decimal:2',
        'gst_percentage' => 'decimal:2',
        'single_person_rate' => 'decimal:2',
        'double_person_rate' => 'decimal:2',
        'triple_person_rate' => 'decimal:2',
        'quad_person_rate' => 'decimal:2',
        'early_check_in_amount' => 'decimal:2',
    ];
}
