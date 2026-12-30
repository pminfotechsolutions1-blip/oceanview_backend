<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GuestAdditionalService extends Model
{
    use HasFactory;

    protected $fillable = [
        'reservation_id',
        'check_in_id',
        'room_number',
        'guest_name',
        'phone_number',
        'check_in_guest_name',
        'guest_phone_no',
        'company_name',
        'room_type',
        'booking_type',
        'service_name',
        'no_of_days',
        'price_per_day',
        'total_charges',
        'present_paid',
        'pending_paid', // Present Paid typed when saved as PENDING (not received yet)
        'remaining_balance',
        'check_in_date',
        'check_out_date',
        'transaction_date',
        'payment_mode',
        'start_time',
        'end_time',
        'tariff_by',
        'payment_status',
        'account_name',
    ];

    protected static function booted()
    {
        // No account chosen: take the one set for this service in Masters -> Additional Services
        static::saving(function ($svc) {
            if (trim((string) $svc->account_name) === '' && trim((string) $svc->service_name) !== '') {
                $master = AdditionalService::findByServiceName($svc->service_name);
                if ($master && trim((string) $master->account_name) !== '') {
                    $svc->account_name = trim($master->account_name);
                }
            }
        });
    }
}
