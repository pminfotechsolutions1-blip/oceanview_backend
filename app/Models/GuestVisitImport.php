<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An old guest visit uploaded from Excel (shown in Customer Visits History only). */
class GuestVisitImport extends Model
{
    protected $fillable = [
        'guest_name', 'phone_no', 'phone_key', 'room_no', 'company_name', 'booking_id', 'check_in_date', 'check_out_date',
        'visiting_purpose', 'booking_type', 'room_type', 'ep_cp', 'oneday_rate', 'nights', 'gross', 'id_proof_type', 'id_proof_no', 'source_file', 'uploaded_by',
    ];

    protected $casts = [
        'check_in_date' => 'date:Y-m-d',
        'check_out_date' => 'date:Y-m-d',
    ];
}
