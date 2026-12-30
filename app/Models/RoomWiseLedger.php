<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RoomWiseLedger extends Model
{
    protected $fillable = [
        'check_in_id', 'reservation_id', 'company_name', 'booking_id', 'guest_name',
        'room_number', 'bill_amt', 'addl_serv', 'addl_paid', 'addl_bal', 'total', 'cash', 'upi', 'bank',
        'balance', 'btc', 'refund', 'status', 'payment_status', 'is_credit', 'date'
    ];

    protected $casts = [
        'is_credit' => 'boolean',
    ];

    protected $appends = ['pay', 'total_balance'];

    public function getPayAttribute()
    {
        return (string)number_format((float)$this->cash + (float)$this->upi + (float)$this->bank, 2, '.', '');
    }

    public function getTotalBalanceAttribute()
    {
        return (string)number_format((float)$this->addl_bal + (float)$this->balance, 2, '.', '');
    }

    /**
     * Sync a check-in record to the room_wise_ledgers table.
     */
    public static function syncFromCheckIn($checkInId)
    {
        $ci = \App\Models\CheckIn::find($checkInId);
        if (!$ci) return;

        $res = $ci->reservation_id ? \App\Models\Reservation::find($ci->reservation_id) : null;

        // 1. Bill Amount (Base Room Charges)
        $billAmt = (float)$ci->total_gross;

        // 2. Additional Services — match by check_in_id OR reservation_id
        $allServices = \App\Models\GuestAdditionalService::where(function($q) use ($ci) {
            $q->where('check_in_id', $ci->id);
            if ($ci->reservation_id) {
                $q->orWhere('reservation_id', $ci->reservation_id);
            }
        })->get();
        
        $addlServ = 0;
        $addlPaid = 0;
        $addlBal = 0;
        
        if ($ci->reservation_id) {
            $actualRoomCount = \App\Models\RoomMaster::reservationRoomCount($ci->reservation_id);
            $effectiveRooms = max(1, $res ? $res->no_of_rooms : 1, $actualRoomCount);
            
            foreach ($allServices as $svc) {
                $isShared = empty($svc->room_number) || strpos($svc->room_number, ',') !== false;
                
                $svcTotal = (float)$svc->total_charges;
                $svcPaid = (float)$svc->present_paid;
                $svcBal = (float)$svc->remaining_balance;
                
                if ($isShared) {
                    $addlServ += ($svcTotal / $effectiveRooms);
                    $addlPaid += ($svcPaid / $effectiveRooms);
                    $addlBal += ($svcBal / $effectiveRooms);
                } else {
                    if (trim($svc->room_number) === trim($ci->room_number) || ($svc->check_in_id && $svc->check_in_id == $ci->id)) {
                        $addlServ += $svcTotal;
                        $addlPaid += $svcPaid;
                        $addlBal += $svcBal;
                    }
                }
            }
        } else {
            $addlServ = (float)$allServices->sum('total_charges');
            $addlPaid = (float)$allServices->sum('present_paid');
            $addlBal = (float)$allServices->sum('remaining_balance');
        }

        // 3. Total (STRICTLY Room Charges only)
        $total = $billAmt;

        // 4. Payments Breakdown (Cash, UPI, Bank) - Room Only
        $transactions = \App\Models\DayAmountTransaction::where(function($q) use ($ci) {
            if ($ci->reservation_id) {
                $q->where('reservation_id', $ci->reservation_id);
            } else {
                $q->where('room_number', $ci->room_number)
                  ->where('guest_name', $ci->check_in_guest_name)
                  ->where('date', '>=', $ci->check_in_date);
            }
        })->get();

        // Separate Room Payments from Service Payments
        $roomTransactions = $transactions->filter(function($tx) {
            return $tx->adv_type !== 'EXTRA' && stripos($tx->payment_type ?? '', 'Additional Service') === false;
        });

        $cash = 0;
        $upi = 0;
        $bank = 0;

        if ($ci->reservation_id) {
            $actualRoomCount = \App\Models\RoomMaster::reservationRoomCount($ci->reservation_id);
            $effectiveRooms = max(1, $res ? $res->no_of_rooms : 1, $actualRoomCount);

            foreach ($roomTransactions as $tx) {
                $isShared = empty($tx->room_number) || strpos($tx->room_number, ',') !== false || stripos($tx->payment_type ?? '', 'Reservation') !== false || stripos($tx->adv_type ?? '', 'Reservation') !== false;
                
                $txCash = (float)$tx->cash;
                $txUpi = (float)$tx->upi;

                $payModeUpper = strtoupper(trim((string)($tx->old_pay_mode ?: $tx->adv_type ?: $tx->payment_type ?: '')));
                $isBankMode = in_array($payModeUpper, ['BANK', 'ONLINE']) || str_contains($payModeUpper, 'BANK') || str_contains(strtoupper((string)$tx->receipt_no), 'BANK');
                $txBankAmount = 0;
                // Only a BANK / ONLINE payment is a bank amount. On cash / UPI rows the `bank` column holds the
                // receiving account's id (e.g. "5"), which must not be counted as money paid.
                if ($isBankMode) {
                    $txBankAmount = (float)($tx->old_amount > 0 ? $tx->old_amount : ((is_numeric($tx->bank) && (float)$tx->bank > 0) ? $tx->bank : 0));
                }

                $txBank = $txBankAmount + (float)$tx->card + (float)$tx->cheque;
                
                if ($isShared) {
                    $cash += ($txCash / $effectiveRooms);
                    $upi += ($txUpi / $effectiveRooms);
                    $bank += ($txBank / $effectiveRooms);
                } else {
                    if (trim($tx->room_number) === trim($ci->room_number)) {
                        $cash += $txCash;
                        $upi += $txUpi;
                        $bank += $txBank;
                    }
                }
            }
        } else {
            $cash = (float)$roomTransactions->sum('cash');
            $upi = (float)$roomTransactions->sum('upi');
            $bankSum = 0;
            foreach ($roomTransactions as $t) {
                $payModeUpper = strtoupper(trim((string)($t->old_pay_mode ?: $t->adv_type ?: $t->payment_type ?: '')));
                $isBankMode = in_array($payModeUpper, ['BANK', 'ONLINE']) || str_contains($payModeUpper, 'BANK') || str_contains(strtoupper((string)$t->receipt_no), 'BANK');
                // Only a BANK / ONLINE payment is a bank amount (elsewhere `bank` is the account id)
                if ($isBankMode) {
                    $bankSum += (float)($t->old_amount > 0 ? $t->old_amount : ((is_numeric($t->bank) && (float)$t->bank > 0) ? $t->bank : 0));
                }
            }
            $bank = $bankSum + (float)$roomTransactions->sum('card') + (float)$roomTransactions->sum('cheque');
        }

        $cash = round($cash, 2);
        $upi = round($upi, 2);
        $bank = round($bank, 2);

        $totalPaid = $cash + $upi + $bank;

        // 5. Balance & BTC (Room Only)
        $totalOwed = $total - $totalPaid;
        
        if ($ci->is_credit) {
            $btc = ($totalOwed > 0) ? $totalOwed : 0;
            $finalBalance = 0;
        } else {
            $btc = 0;
            $finalBalance = ($totalOwed > 0) ? $totalOwed : 0;
        }
        
        $refund = ($totalOwed < 0) ? abs($totalOwed) : 0;

        $ledger = self::updateOrCreate(
            ['check_in_id' => $ci->id],
            [
                'reservation_id' => $ci->reservation_id,
                'company_name'   => $ci->credit_company ?? $ci->company_name,
                'booking_id'     => $ci->booking_id,
                'guest_name'     => ($res && !empty($res->guest_name)) ? $res->guest_name : $ci->check_in_guest_name,
                'room_number'    => $ci->room_number,
                'bill_amt'       => round($billAmt, 2),
                'addl_serv'      => round($addlServ, 2),
                'addl_paid'      => round($addlPaid, 2),
                'addl_bal'       => round($addlBal, 2),
                'total'          => round($total, 2), // Should be same as bill_amt
                'cash'           => round($cash, 2),
                'upi'            => round($upi, 2),
                'bank'           => round($bank, 2),
                'balance'        => round($finalBalance, 2),
                'btc'            => round($btc, 2),
                'refund'         => round($refund, 2),
                'status'         => $ci->status,
                'payment_status' => $ci->payment_status,
                'is_credit'      => $ci->is_credit,
                'date'           => $ci->check_in_date
            ]
        );

        // ALSO Sync to CreditAccount if it's a credit booking
        \App\Models\CreditAccount::syncFromCheckIn($ci->id);

        return $ledger;
    }
}
