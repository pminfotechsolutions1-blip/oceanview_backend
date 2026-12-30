<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * AC OFF ALERT master.
 * After a room's check-out time has passed and the guest is still not checked out, every screen shows an
 * "AC OFF CHEYANDI" popup: `count` times spread over `minutes` (10 min + 10 count = every 1 min;
 * 60 min + 5 count = every 12 min). Settings in storage/app/ac_alert.json (no DB table).
 */
class AcAlertController extends Controller
{
    private const FILE = 'ac_alert.json';

    private function read(): array
    {
        $d = Storage::exists(self::FILE) ? (json_decode(Storage::get(self::FILE), true) ?: []) : [];
        return [
            'enabled' => (bool) ($d['enabled'] ?? false),
            'minutes' => max(1, (int) ($d['minutes'] ?? 10)),
            'count' => max(1, (int) ($d['count'] ?? 1)),
        ];
    }

    public function show()
    {
        return response()->json($this->read());
    }

    public function update(Request $request)
    {
        if (strtolower((string) optional($request->user())->role) !== 'superadmin') {
            return response()->json(['message' => 'Only SUPERADMIN can change the AC alert.'], 403);
        }
        $data = [
            'enabled' => (bool) $request->input('enabled', false),
            'minutes' => min(1440, max(1, (int) $request->input('minutes', 10))),
            'count' => min(100, max(1, (int) $request->input('count', 1))),
        ];
        Storage::put(self::FILE, json_encode($data + ['updated_by' => optional($request->user())->username, 'updated_at' => now()->toDateTimeString()], JSON_PRETTY_PRINT));
        return response()->json(['message' => 'AC alert saved'] + $data);
    }

    /** Rooms still checked in whose check-out time has passed, inside the alert window. Read only. */
    public function due()
    {
        $cfg = $this->read();
        if (!$cfg['enabled']) return response()->json($cfg + ['rooms' => []]);

        $now = Carbon::now();
        $soon = $now->copy()->addMinutes(5); // rooms due in the next 5 min too: the screen starts the popups on the dot
        $list = \App\Models\CheckIn::whereDate('check_out_date', '<=', $soon->toDateString())
            ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(status)'), ['CHECKED-IN', 'IN PROGRESS', 'PARTIALLY CHECKED-OUT'])
            ->get();
        // Check-Out page "Ch-Out Time Update" keeps the changed check-out time in check_in_times
        $changed = \App\Models\CheckInTime::whereIn('checkin_id', $list->pluck('id')->map(fn ($v) => (string) $v))
            ->orderBy('id')->get()->keyBy('checkin_id');
        $rooms = $list
            ->map(function ($ci) use ($changed) {
                // the booking's own check-out time (original = time agreed at check-in; check_out_time can be
                // overwritten by later edits), or the Ch-Out Time Update time when one was saved
                $time = optional($changed->get((string) $ci->id))->time ?: ($ci->original_check_out_time ?: $ci->check_out_time ?: '11:00:00');
                try {
                    $at = Carbon::parse(Carbon::parse($ci->check_out_date)->toDateString() . ' ' . $time);
                } catch (\Throwable $e) {
                    return null;
                }
                return [
                    'id' => $ci->id,
                    'room_number' => (string) $ci->room_number,
                    'guest_name' => $ci->check_in_guest_name ?: $ci->booking_guest_name ?: '',
                    'checkout_at' => $at->format('Y-m-d H:i:s'),
                    'at' => $at,
                ];
            })
            ->filter(fn ($r) => $r && $r['at']->lte($soon) && $r['at']->copy()->addMinutes($cfg['minutes'])->gt($now))
            ->map(function ($r) { unset($r['at']); return $r; })
            ->sortBy('room_number')
            ->values();

        return response()->json($cfg + ['now' => $now->format('Y-m-d H:i:s'), 'rooms' => $rooms]);
    }
}
