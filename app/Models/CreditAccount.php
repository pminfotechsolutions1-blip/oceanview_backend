<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditAccount extends Model
{
    protected $fillable = [
        'check_in_id',
        'reservation_id',
        'invoice_no',
        'guest_name',
        'room_number',
        'company_name',
        'booking_id',
        'phone_no',
        'check_in_date',
        'check_out_date',
        'check_in_time',
        'check_out_time',
        'pax',
        'room_type',
        'booking_type',
        'tariff',
        'nights',
        'ex_adult',
        'ad_nights',
        'total_rent',
        'total_tax',
        'total_bill',
        'advance_paid',
        'paid_amount',
        'balance_amount',
        'status',
        'date',
    ];
    /**
     * Sync a check-in record to the credit_accounts table.
     */
    public static function syncFromCheckIn($checkInId)
    {
        $ci = \App\Models\CheckIn::find($checkInId);
        if (!$ci) return;

        // Only sync to CreditAccount if it's a non-WALKIN company or explicitly a credit company
        $company = $ci->credit_company ?? $ci->company_name;
        if (!$company || strtoupper($company) === 'WALKIN') {
             // Optional: If they want to track WALKIN in credits too, remove this if
             return; 
        }

        // Calculate totals (including services)
        $services = \App\Models\GuestAdditionalService::where('check_in_id', $ci->id)->get();
        $addlServ = (float)$services->sum('total_charges');
        $totalBill = (float)$ci->total_gross + $addlServ;

        // Calculate all payments made so far
        $transactions = \App\Models\DayAmountTransaction::where(function($q) use ($ci) {
            if ($ci->reservation_id) {
                $q->where('reservation_id', $ci->reservation_id);
            } else {
                $q->where('room_number', $ci->room_number)
                  ->where('guest_name', $ci->check_in_guest_name)
                  ->where('date', '>=', $ci->check_in_date);
            }
        })->get();

        $totalPaid = (float)$transactions->sum('cash') + (float)$transactions->sum('upi') + 
                     (float)$transactions->sum(function($t) {
                         $pm = strtoupper(trim((string)($t->old_pay_mode ?: $t->adv_type ?: $t->payment_type ?: '')));
                         if (in_array($pm, ['BANK', 'ONLINE']) || str_contains($pm, 'BANK') || str_contains(strtoupper((string)$t->receipt_no), 'BANK')) {
                             return (float)($t->old_amount > 0 ? $t->old_amount : ((is_numeric($t->bank) && (float)$t->bank > 0) ? $t->bank : 0));
                         }
                         return 0; // on cash / UPI rows `bank` is the receiving account's id, not money
                     }) + (float)$transactions->sum('card') + (float)$transactions->sum('cheque');

        $balance = $totalBill - $totalPaid;

        return self::updateOrCreate(
            ['check_in_id' => $ci->id],
            [
                'reservation_id' => $ci->reservation_id,
                'guest_name'     => $ci->check_in_guest_name,
                'room_number'    => $ci->room_number,
                'company_name'   => $company,
                'booking_id'     => $ci->booking_id,
                'phone_no'       => $ci->guest_phone_no,
                'check_in_date'  => $ci->check_in_date,
                'check_out_date' => $ci->check_out_date,
                'total_bill'     => $totalBill,
                'advance_paid'   => $totalPaid,
                'balance_amount' => max(0, $balance),
                'status'         => ($balance <= 0) ? 'PAID' : 'PENDING',
                'pax'            => $ci->no_of_guests,
                'room_type'      => $ci->room_type,
                'booking_type'   => $ci->booking_type,
                'total_rent'     => $ci->total_gross,
                'total_tax'      => $ci->total_tax,
                'date'           => date('Y-m-d')
            ]
        );
    }
}
