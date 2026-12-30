<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GuestImage extends Model
{
    use HasFactory;

    protected $fillable = [
        'phone_number',
        'room_number',
        'guest_name',
        'company_name',
        'booking_id',
        'status',
        'user_name',
        'images',
        'created_at',
    ];

    protected $casts = [
        'images' => 'array',
    ];

    /**
     * One active upload per booking + room + guest phone. An upload saved for the reservation's room (e.g. 305) and another
     * for the room the guest checked into (304) both end up on 304 after the check-in sync: keep the first,
     * merge the images of the others into it and remove the extras. Returns how many were removed.
     */
    public static function mergeDuplicates($bookingId, $roomNumber, $phoneNumber): int
    {
        $bookingId = trim((string) $bookingId);
        $roomNumber = trim((string) $roomNumber);
        $phoneNumber = trim((string) $phoneNumber);
        // the phone must match too: a corporate reference (e.g. "TMC MAKEMYTRIP | 0194694384") is shared by
        // different guests of the same room
        if ($bookingId === '' || $roomNumber === '' || $phoneNumber === '') {
            return 0;
        }
        $rows = self::where('booking_id', $bookingId)
            ->where('room_number', $roomNumber)
            ->where('phone_number', $phoneNumber)
            ->whereNotIn('status', ['Checked-Out', 'Checked-out', 'CHECKED-OUT'])
            ->orderBy('id')
            ->get();
        // only uploads of this stay (within a day of the latest one); a returning guest's old visits stay as history
        $latest = $rows->last();
        if ($latest && $latest->created_at) {
            $since = $latest->created_at->copy()->subDay();
            $rows = $rows->filter(fn ($r) => $r->created_at && $r->created_at->gte($since))->values();
        }
        if ($rows->count() < 2) {
            return 0;
        }
        $keep = $rows->shift();
        $images = is_array($keep->images) ? $keep->images : [];
        foreach ($rows as $dup) {
            $images = array_merge($images, is_array($dup->images) ? $dup->images : []);
        }
        $keep->update(['images' => array_values(array_unique($images))]);
        foreach ($rows as $dup) {
            $dup->delete();
        }
        return $rows->count();
    }
}
