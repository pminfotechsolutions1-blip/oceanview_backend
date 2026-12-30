<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditClearanceItem extends Model
{
    protected $fillable = [
        'credit_clearance_id', 'check_in_id', 'room_number', 'company_name', 'guest_name', 'booking_id',
        'gross_amount', 'advance_amount', 'balance_before', 'paid_amount', 'day_amount_transaction_id',
    ];

    public function clearance()
    {
        return $this->belongsTo(CreditClearance::class, 'credit_clearance_id');
    }

    public function dayAmount()
    {
        return $this->belongsTo(DayAmountTransaction::class, 'day_amount_transaction_id');
    }

    /** "Rcp-0138-CASH 300/-" (its Day Amount row's receipt, same format as every payment receipt) */
    public static function receiptFor(DayAmountTransaction $dat, string $mode, float $amt): string
    {
        return 'Rcp-' . str_pad($dat->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($mode) . ' ' . (float) round($amt, 2) . '/-';
    }

    /** This booking's receipt no: its Day Amount receipt, else the transfer's own (CR-0002) */
    public function receiptNo(): ?string
    {
        $r = $this->dayAmount?->receipt_no;
        return ($r && str_starts_with($r, 'Rcp-')) ? $r : $this->clearance?->receipt_no;
    }

    /**
     * Its Day Amount row was deleted: the allotment goes too. The transfer keeps its amount (Trans. No stays,
     * the paid part becomes unallotted again) and the booking's credit balance comes back.
     */
    public static function removeForDayAmount($datId): int
    {
        if (!$datId) {
            return 0;
        }
        $items = static::where('day_amount_transaction_id', $datId)->get();
        foreach ($items as $item) {
            $c = $item->clearance;
            $item->delete();
            if ($c) {
                $c->update(['total_paid' => round((float) $c->items()->sum('paid_amount'), 2)]);
            }
        }
        return $items->count();
    }
}
