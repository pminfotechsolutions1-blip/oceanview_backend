<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OldSummaryReport extends Model
{
    protected $table = 'old_summary_reports';

    protected $fillable = [
        'invoice_no',
        'guest_name',
        'room_no',
        'company_name',
        'booking_id',
        'phone_no',
        'check_in_date',
        'check_in_time',
        'check_out_date',
        'check_out_time',
        'persons',
        'room_type',
        'booking_type',
        'food_plan',
        'charges',
        'nights',
        'total_charges',
        'total_gross',
        'total_tax',
        'total_invoice',
        'total_adv',
        'balance_amt',
        'advance_payment_details',
        'additional_services_details',
        'cash',
        'upi',
        'card',
        'cheque',
        'bank',
        'credit',
        'refund',
        'pay_mode',
        'user_name',
        'reference',
        'remark',
        'extra_data',
    ];

    protected $casts = [
        'extra_data' => 'array',
        'charges' => 'float',
        'total_charges' => 'float',
        'total_gross' => 'float',
        'total_tax' => 'float',
        'total_invoice' => 'float',
        'total_adv' => 'float',
        'balance_amt' => 'float',
        'cash' => 'float',
        'upi' => 'float',
        'card' => 'float',
        'cheque' => 'float',
        'bank' => 'float',
        'credit' => 'float',
        'nights' => 'integer',
        'persons' => 'integer',
    ];

    public function toArray()
    {
        $raw = parent::toArray();
        $extra = is_array($this->extra_data) ? $this->extra_data : [];

        // Extract values from DB & extra_data
        $invoice_no = $raw['invoice_no'] ?? '';
        $guest_name = $raw['guest_name'] ?? '';
        $room_no = $raw['room_no'] ?? '';
        $company_name = $raw['company_name'] ?? $extra['credit_company'] ?? $extra['credit_compan'] ?? '';
        $booking_id = $raw['booking_id'] ?? '';
        $phone_no = $raw['phone_no'] ?? '';
        $check_in_dt = $raw['check_in_date'] ?? $extra['check_in_dt'] ?? $extra['check_in'] ?? '';
        $c_in_tim = $raw['check_in_time'] ?? $extra['c_in_tim'] ?? $extra['c_in_ti'] ?? '';
        $check_out_dt = $raw['check_out_date'] ?? $extra['check_out_dt'] ?? $extra['check_out'] ?? '';
        $c_out_tim = $raw['check_out_time'] ?? $extra['c_out_tim'] ?? $extra['c_out_t'] ?? '';
        $pax = $raw['persons'] ?? 0;
        $room_type = $raw['room_type'] ?? '';
        $booking_type = $raw['booking_type'] ?? '';
        $food_plan = $raw['food_plan'] ?? $extra['food_pl'] ?? '';
        $tariff = $raw['charges'] ?? 0;
        $nights = $raw['nights'] ?? 0;
        $ex_adult = $extra['ex_adult'] ?? $extra['ex_adu'] ?? '0.00';
        $ex_nights = $extra['ex_nights'] ?? $extra['ex_nig'] ?? '0';
        $total_rent = $raw['total_gross'] ?? 0;
        $total_tax = $raw['total_tax'] ?? 0;
        $total_invoice = $raw['total_invoice'] ?? 0;
        $t_adv_amt = $raw['total_adv'] ?? 0;
        $advance_payment_details = $raw['advance_payment_details'] ?? '';
        $check_out_pay = $raw['balance_amt'] ?? 0;
        $checkout_payment_data = $extra['checkout_payment_data'] ?? $extra['checkout_payment_details'] ?? '';
        $addl_raw = $raw['additional_services_details'] ?? '';
        $extra_addl_service = $extra['additional_service'] ?? '';
        $extra_addl_to = $extra['addl_to'] ?? '';

        if (!empty($extra_addl_service)) {
            $additional_service = $extra_addl_service;
        } elseif (!empty($addl_raw) && (!is_numeric($addl_raw) || strlen($addl_raw) > 10)) {
            $additional_service = $addl_raw;
        } else {
            $additional_service = '';
        }

        if (!empty($extra_addl_to)) {
            $addl_to = $extra_addl_to;
        } else {
            $addl_to = !empty($addl_raw) ? $addl_raw : '0.00';
        }
        $cash = $raw['cash'] ?? 0;
        $upi = $raw['upi'] ?? 0;
        $bank = $raw['bank'] ?? 0;
        $btc = $raw['credit'] ?? 0;
        $refund_amount = $raw['refund'] ?? $extra['refund_amount'] ?? $extra['refund_amou'] ?? '0.00';
        $refund_voucher = $extra['refund_voucher'] ?? $extra['refund_vouch'] ?? '';
        $credit_company = $company_name;
        $referance = $raw['reference'] ?? $extra['referance'] ?? '';
        $comm_per = $extra['comm_per'] ?? '';
        $commission = $extra['commission'] ?? '';
        $gst_18 = $extra['gst_18'] ?? $total_tax;
        $tds = $extra['tds'] ?? '';
        $tcs = $extra['tcs'] ?? '';
        $total_commission = $extra['total_commission'] ?? '';
        $pay_to_hotel = $extra['pay_to_hotel'] ?? '';
        $guest_gst_company = $extra['guest_gst_company'] ?? '';
        $guest_gst_no = $extra['guest_gst_no'] ?? '';

        // Construct 1-to-1 exact non-repeated Excel column sequence A to AR
        $item = [
            'id' => $raw['id'] ?? null,
            'invoice_no' => $invoice_no,
            'guest_name' => $guest_name,
            'room_no' => $room_no,
            'company_name' => $company_name,
            'booking_id' => $booking_id,
            'phone_no' => $phone_no,
            'check_in_dt' => $check_in_dt,
            'c_in_tim' => $c_in_tim,
            'check_out_dt' => $check_out_dt,
            'c_out_tim' => $c_out_tim,
            'pax' => $pax,
            'room_type' => $room_type,
            'booking_type' => $booking_type,
            'food_plan' => $food_plan,
            'tariff' => $tariff,
            'nights' => $nights,
            'ex_adult' => $ex_adult,
            'ex_nights' => $ex_nights,
            'total_rent' => $total_rent,
            'total_tax' => $total_tax,
            'total_invoice' => $total_invoice,
            't_adv_amt' => $t_adv_amt,
            'advance_payment_details' => $advance_payment_details,
            'check_out_pay' => $check_out_pay,
            'checkout_payment_data' => $checkout_payment_data,
            'additional_service' => $additional_service,
            'addl_to' => $addl_to,
            'cash' => $cash,
            'upi' => $upi,
            'bank' => $bank,
            'btc' => $btc,
            'refund_amount' => $refund_amount,
            'refund_voucher' => $refund_voucher,
            'credit_company' => $credit_company,
            'referance' => $referance,
            'comm_per' => $comm_per,
            'commission' => $commission,
            'gst_18' => $gst_18,
            'tds' => $tds,
            'tcs' => $tcs,
            'total_commission' => $total_commission,
            'pay_to_hotel' => $pay_to_hotel,
            'guest_gst_company' => $guest_gst_company,
            'guest_gst_no' => $guest_gst_no,
        ];

        if (!empty($raw['user_name'])) {
            $item['user_name'] = $raw['user_name'];
        }
        if (!empty($raw['remark'])) {
            $item['remark'] = $raw['remark'];
        }

        return $item;
    }
}
