<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeShiftRoster;
use App\Models\ShiftTiming;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Attendance with a photo at reception (hotel-app) and the present / absent report (admin).
 *
 *  - IN is allowed only when the employee has a shift that day in the roster (Employee Details -> Roster).
 *  - OUT closes the open IN. A night shift (out time on or before in time, e.g. 10 PM - 8 AM) can be
 *    closed next morning; it stays on the shift's date.
 *  - The time saved is the server's time when the photo is uploaded.
 */
class AttendanceController extends Controller
{
    private function isAdmin(Request $request): bool
    {
        $role = strtolower(str_replace([' ', '_'], '', (string) ($request->user()->role ?? '')));
        return in_array($role, ['admin', 'superadmin'], true);
    }

    /** Attendance is kept for this many days (today included in the count back); older records and photos are deleted. */
    public const KEEP_DAYS = 60;

    private static function keepFrom(): string
    {
        return now()->subDays(self::KEEP_DAYS)->toDateString();
    }

    /**
     * Delete attendance older than KEEP_DAYS: records, their IN / OUT photos, late / early-out permits and old
     * photo folders. Runs at most once a day (there is no cron on this server, so the reception page triggers it).
     */
    public static function cleanupOld(bool $force = false): array
    {
        $cacheKey = 'attendance_cleanup_' . now()->toDateString();
        if (!$force && \Cache::has($cacheKey)) {
            return ['skipped' => true];
        }
        \Cache::put($cacheKey, 1, now()->endOfDay());

        $from = self::keepFrom();
        $disk = \Storage::disk('public');
        $records = 0;
        $photos = 0;
        EmployeeAttendance::where('attendance_date', '<', $from)->orderBy('id')->chunkById(200, function ($rows) use ($disk, &$records, &$photos) {
            foreach ($rows as $a) {
                foreach (['in_photo', 'out_photo'] as $f) {
                    if ($a->{$f} && $disk->exists($a->{$f})) {
                        $disk->delete($a->{$f});
                        $photos++;
                    }
                }
                $a->delete();
                $records++;
            }
        });
        $permits = DB::table('attendance_late_permits')->where('permit_date', '<', $from)->delete();
        DB::table('attendance_day_marks')->where('mark_date', '<', $from)->delete();
        DB::table('attendance_leave_requests')->where('to_date', '<', $from)->delete();
        // photo folders are attendance_photos/{Y-m-d}
        $folders = 0;
        foreach ($disk->directories('attendance_photos') as $dir) {
            $d = basename($dir);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d < $from) {
                $disk->deleteDirectory($dir);
                $folders++;
            }
        }
        return compact('from', 'records', 'photos', 'permits', 'folders');
    }

    private function userName(Request $request): ?string
    {
        $u = $request->user();
        return $u->name ?? $u->username ?? null;
    }

    /** The employee's timings for a shift id: their own (Employee Details) else the shift master. */
    private function timingsFor(Employee $e, int $shiftId, ?Collection $master = null): ?array
    {
        $own = collect($e->shift_times ?: [])->firstWhere('id', $shiftId);
        $m = $master ? $master->get($shiftId) : ShiftTiming::find($shiftId);
        if (!$own && !$m) {
            return null;
        }
        return [
            'id' => $shiftId,
            'shift_name' => $m->shift_name ?? '?',
            'in_time' => $own['in_time'] ?? ($m && $m->in_time ? substr((string) $m->in_time, 0, 5) : null),
            'out_time' => $own['out_time'] ?? ($m && $m->out_time ? substr((string) $m->out_time, 0, 5) : null),
            'late_after' => $own ? ($own['late_after'] ?? null) : ($m && $m->late_after ? substr((string) $m->late_after, 0, 5) : null),
        ];
    }

    /** Roster rule in memory (same as EmployeeShiftRoster::activeFor): date override first, else the shortest monthly day range. */
    private function rosterShiftId(Collection $rows, string $date): ?int
    {
        $o = $rows->where('type', 'date')
            ->filter(fn ($r) => $r->from_date && $r->from_date->toDateString() <= $date && $r->to_date->toDateString() >= $date)
            ->sortByDesc('id')->first();
        if ($o) {
            return (int) $o->shift_timing_id;
        }
        $d = (int) substr($date, 8, 2);
        $m = $rows->where('type', 'monthly')
            ->filter(fn ($r) => $r->from_day <= $d && $r->to_day >= $d)
            ->sortBy([fn ($a, $b) => ($a->to_day - $a->from_day) <=> ($b->to_day - $b->from_day), fn ($a, $b) => $b->id <=> $a->id])
            ->first();
        return $m ? (int) $m->shift_timing_id : null;
    }

    private function shiftForDate(Employee $e, string $date): ?array
    {
        $rows = EmployeeShiftRoster::where('employee_id', $e->id)->get();
        $id = $this->rosterShiftId($rows, $date);
        return $id ? $this->timingsFor($e, $id) : null;
    }

    /** When the IN photo closes for a shift on a date: its "late after" time (next day if it is past midnight). Null = no limit. */
    private static function inClosesAt(?array $shift, string $date): ?Carbon
    {
        if (!$shift || empty($shift['late_after'])) {
            return null;
        }
        $closes = Carbon::parse("$date {$shift['late_after']}:59");
        if (!empty($shift['in_time']) && $shift['late_after'] < $shift['in_time']) {
            $closes->addDay();
        }
        return $closes;
    }

    /** When the shift of a record ends (OUT before this needs admin access). Null = no out time set. */
    private static function shiftEndsAt(EmployeeAttendance $a): ?Carbon
    {
        if (!$a->shift_out) {
            return null;
        }
        $end = Carbon::parse($a->attendance_date->toDateString() . " {$a->shift_out}");
        if (self::crossesMidnight($a->shift_in, $a->shift_out)) {
            $end->addDay();
        }
        return $end;
    }

    /** Hours after the shift out time when an IN without OUT is reported as OUT missing. */
    private const OUT_MISSING_AFTER_HOURS = 3;

    private static function outMissing(EmployeeAttendance $a): bool
    {
        if (!$a->in_at || $a->out_at) {
            return false;
        }
        $end = self::shiftEndsAt($a) ?? Carbon::parse($a->attendance_date->toDateString())->endOfDay();
        return now()->gt($end->copy()->addHours(self::OUT_MISSING_AFTER_HOURS));
    }

    /**
     * Admin changed an employee's shift timings: an IN already taken (today / last night) with no OUT yet gets the
     * new timings too, as the record keeps its own copy. Only shifts whose timings really changed; closed records stay.
     */
    public static function applyNewTimings(Employee $e, array $oldTimes): void
    {
        $old = collect($oldTimes)->keyBy('id');
        foreach ($e->shift_times ?: [] as $t) {
            $o = $old->get($t['id']);
            $new = ['shift_in' => $t['in_time'], 'shift_out' => $t['out_time'], 'late_after' => $t['late_after'] ?? null];
            if ($o && $new === ['shift_in' => $o['in_time'], 'shift_out' => $o['out_time'], 'late_after' => $o['late_after'] ?? null]) {
                continue;
            }
            $open = EmployeeAttendance::where('employee_id', $e->id)->where('shift_timing_id', $t['id'])
                ->whereNotNull('in_at')->whereNull('out_at')
                ->whereIn('attendance_date', [now()->toDateString(), now()->subDay()->toDateString()])->get();
            foreach ($open as $a) {
                $a->update($new);
            }
        }
    }

    /** First day the employee counts for attendance (days before it are blank, never absent). */
    private static function countsFrom(Employee $e): string
    {
        return max(self::keepFrom(), $e->created_at ? $e->created_at->toDateString() : '', (string) ($e->join_date ?? ''));
    }

    private static function permit(int $employeeId, string $date, string $kind)
    {
        return DB::table('attendance_late_permits')->where('employee_id', $employeeId)
            ->where('permit_date', $date)->where('kind', $kind)->first();
    }

    private static function crossesMidnight(?string $in, ?string $out): bool
    {
        return $in && $out && $out <= $in;
    }

    /** Late minutes (from the shift in time) when IN is after "late after" (or after in time when no late time is set). */
    private static function lateMinutes(EmployeeAttendance $a): int
    {
        if (!$a->in_at || !$a->shift_in) {
            return 0;
        }
        $date = $a->attendance_date->toDateString();
        $start = Carbon::parse("$date {$a->shift_in}");
        $limit = Carbon::parse("$date " . ($a->late_after ?: $a->shift_in));
        if ($limit->lt($start)) {
            $limit->addDay(); // late time past midnight
        }
        return $a->in_at->gt($limit) ? (int) floor($start->diffInMinutes($a->in_at)) : 0;
    }

    /** Minutes the OUT was before the shift out time. */
    private static function earlyMinutes(EmployeeAttendance $a): int
    {
        if (!$a->out_at || !$a->shift_out || !$a->shift_in) {
            return 0;
        }
        $end = Carbon::parse($a->attendance_date->toDateString() . " {$a->shift_out}");
        if (self::crossesMidnight($a->shift_in, $a->shift_out)) {
            $end->addDay();
        }
        return $a->out_at->lt($end) ? (int) floor($a->out_at->diffInMinutes($end)) : 0;
    }

    private function presentRecord(?EmployeeAttendance $a): ?array
    {
        if (!$a) {
            return null;
        }
        return [
            'id' => $a->id,
            'attendance_date' => $a->attendance_date->toDateString(),
            'shift_name' => $a->shift_name,
            'shift_in' => $a->shift_in,
            'shift_out' => $a->shift_out,
            'late_after' => $a->late_after,
            'in_at' => $a->in_at?->format('Y-m-d H:i:s'),
            'in_photo' => $a->in_photo,
            'in_by' => $a->in_by,
            'late_allowed_by' => $a->late_allowed_by,
            'out_at' => $a->out_at?->format('Y-m-d H:i:s'),
            'out_photo' => $a->out_photo,
            'out_by' => $a->out_by,
            'early_out_allowed_by' => $a->early_out_allowed_by,
            'out_opens_at' => self::shiftEndsAt($a)?->format('Y-m-d H:i:s'), // OUT before this needs admin access
            'edited_by' => $a->edited_by,
            'edited_at' => $a->edited_at?->format('Y-m-d H:i:s'),
            'edit_note' => $a->edit_note,
            'out_missing' => self::outMissing($a),
            'late_minutes' => self::lateMinutes($a),
            'early_minutes' => self::earlyMinutes($a),
        ];
    }

    /** An IN without OUT that can still be closed: today's, or yesterday's night shift. */
    private function openRecord(Employee $e): ?EmployeeAttendance
    {
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $open = EmployeeAttendance::where('employee_id', $e->id)->whereNotNull('in_at')->whereNull('out_at')
            ->whereIn('attendance_date', [$today, $yesterday])->orderByDesc('attendance_date')->get();
        foreach ($open as $a) {
            if ($a->attendance_date->toDateString() === $today || self::crossesMidnight($a->shift_in, $a->shift_out)) {
                return $a;
            }
        }
        return null;
    }

    /** Reception list: every active employee with today's shift, today's IN / OUT and any open night shift. */
    public function today(Request $request)
    {
        try {
            self::cleanupOld();
        } catch (\Throwable $e) {
            \Log::warning('Attendance cleanup failed: ' . $e->getMessage());
        }
        $today = now()->toDateString();
        $employees = Employee::with('employeeType:id,type_name')->where('is_active', true)->orderBy('employee_name')->get();
        $records = EmployeeAttendance::whereIn('employee_id', $employees->pluck('id'))->where('attendance_date', $today)->get()->keyBy('employee_id');
        $permits = DB::table('attendance_late_permits')->where('permit_date', '>=', now()->subDay()->toDateString())->get();

        $list = $employees->map(function (Employee $e) use ($today, $records, $permits) {
            $open = $this->openRecord($e);
            $shift = $this->shiftForDate($e, $today);
            $p = $permits->first(fn ($x) => $x->employee_id == $e->id && $x->kind === 'in' && $x->permit_date === $today);
            $po = $open ? $permits->first(fn ($x) => $x->employee_id == $e->id && $x->kind === 'out'
                && $x->permit_date === $open->attendance_date->toDateString()) : null;
            return [
                // admin gave access: late IN today / early OUT of the open shift
                'late_permit' => $p ? ['allowed_by' => $p->allowed_by, 'allowed_at' => (string) $p->created_at] : null,
                'early_out_permit' => $po ? ['allowed_by' => $po->allowed_by, 'allowed_at' => (string) $po->created_at] : null,
                'in_closes_at' => self::inClosesAt($shift, $today)?->format('Y-m-d H:i:s'),
                'id' => $e->id,
                'employee_name' => $e->employee_name,
                'designation' => $e->employeeType->type_name ?? $e->designation,
                'person_photo' => $e->person_photo,
                'today_shift' => $shift,
                'today' => $this->presentRecord($records->get($e->id)),
                'open' => $this->presentRecord($open), // IN taken, OUT pending (today or last night's shift)
            ];
        });
        return response()->json(['date' => $today, 'server_time' => now()->format('Y-m-d H:i:s'), 'employees' => $list]);
    }

    /** IN / OUT with a photo (multipart: employee_id, type = in | out, photo). */
    public function punch(Request $request)
    {
        $request->merge(['type' => strtolower(trim((string) $request->input('type')))]);
        $data = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'type' => 'required|in:in,out',
            'photo' => 'required|image|max:10240',
        ], ['photo.required' => 'Please take the photo.']);

        $e = Employee::findOrFail($data['employee_id']);
        if (!$e->is_active) {
            return response()->json(['message' => 'This employee is not active.'], 422);
        }
        $now = now();
        $today = $now->toDateString();

        if ($data['type'] === 'in') {
            if ($this->openRecord($e)) {
                return response()->json(['message' => "{$e->employee_name} is already IN. Take the OUT photo first."], 422);
            }
            $shift = $this->shiftForDate($e, $today);
            if (!$shift) {
                return response()->json(['message' => "No shift for {$e->employee_name} today (" . $now->format('d-m-Y') . '). Admin must set the roster in Employee Details.'], 422);
            }
            if (EmployeeAttendance::where('employee_id', $e->id)->where('attendance_date', $today)->exists()) {
                return response()->json(['message' => "{$e->employee_name} attendance for today is already done."], 422);
            }
            // IN opens only 2 hours before the shift's in time (night shift 08:00 PM -> IN from 06:00 PM), so a
            // second tap right after the morning OUT of last night's shift does not start tonight's shift
            if (!empty($shift['in_time'])) {
                $opens = \Carbon\Carbon::parse($today . ' ' . $shift['in_time'])->subHours(2);
                if ($now->lt($opens)) {
                    return response()->json(['message' => "IN not open yet for {$e->employee_name}. SHIFT {$shift['shift_name']} starts "
                        . $opens->copy()->addHours(2)->format('h:i A') . '; IN opens at ' . $opens->format('h:i A') . '.'], 422);
                }
            }
            // after the shift's "late after" time the IN photo is closed until admin gives access for today
            $permit = null;
            if (($closes = self::inClosesAt($shift, $today)) && $now->gt($closes)) {
                $permit = self::permit($e->id, $today, 'in');
                if (!$permit) {
                    return response()->json(['message' => "IN closed for {$e->employee_name}. SHIFT {$shift['shift_name']} late time was "
                        . $closes->format('h:i A') . '. Ask admin to give access.'], 422);
                }
            }
            $path = $request->file('photo')->storeAs(
                'attendance_photos/' . $today,
                "{$e->id}_in_" . $now->format('His') . '.' . ($request->file('photo')->extension() ?: 'jpg'),
                'public'
            );
            $a = EmployeeAttendance::create([
                'employee_id' => $e->id,
                'attendance_date' => $today,
                'shift_timing_id' => $shift['id'],
                'shift_name' => $shift['shift_name'],
                'shift_in' => $shift['in_time'],
                'shift_out' => $shift['out_time'],
                'late_after' => $shift['late_after'],
                'in_at' => $now,
                'in_photo' => $path,
                'in_by' => $this->userName($request),
                'late_allowed_by' => $permit->allowed_by ?? null,
            ]);
        } else {
            $a = $this->openRecord($e);
            if (!$a) {
                return response()->json(['message' => "No IN found for {$e->employee_name}. Take the IN photo first."], 422);
            }
            // OUT before the shift's out time needs admin access
            $earlyPermit = null;
            if (($end = self::shiftEndsAt($a)) && $now->lt($end)) {
                $earlyPermit = self::permit($e->id, $a->attendance_date->toDateString(), 'out');
                if (!$earlyPermit) {
                    return response()->json(['message' => "OUT not allowed before SHIFT {$a->shift_name} out time ("
                        . $end->format('h:i A') . ") for {$e->employee_name}. Ask admin to give access."], 422);
                }
            }
            $path = $request->file('photo')->storeAs(
                'attendance_photos/' . $a->attendance_date->toDateString(),
                "{$e->id}_out_" . $now->format('His') . '.' . ($request->file('photo')->extension() ?: 'jpg'),
                'public'
            );
            $a->update(['out_at' => $now, 'out_photo' => $path, 'out_by' => $this->userName($request),
                'early_out_allowed_by' => $earlyPermit->allowed_by ?? null]);
        }

        $rec = $this->presentRecord($a->fresh());
        $msg = strtoupper($data['type']) . " saved for {$e->employee_name} at " . $now->format('h:i:s A');
        if ($data['type'] === 'in' && $rec['late_minutes'] > 0) {
            $msg .= " (late {$rec['late_minutes']} min)";
        }
        return response()->json(['message' => $msg, 'record' => $rec]);
    }

    /**
     * Admin: change IN / OUT time and photo of a record, or add one for a day with no IN (multipart).
     *  id (edit) | employee_id + attendance_date (new), in_at, out_at (empty = no OUT), in_photo / out_photo (optional files),
     *  remove_out (1 = clear OUT time and photo), edit_note
     */
    public function adminSave(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can edit attendance.'], 403);
        }
        $data = $request->validate([
            'id' => 'nullable|integer|exists:employee_attendances,id',
            'employee_id' => 'required_without:id|nullable|integer|exists:employees,id',
            'attendance_date' => 'required_without:id|nullable|date_format:Y-m-d',
            'in_at' => 'required|date',
            'out_at' => 'nullable|date',
            'in_photo' => 'nullable|image|max:10240',
            'out_photo' => 'nullable|image|max:10240',
            'remove_out' => 'nullable|boolean',
            'edit_note' => 'nullable|string|max:500',
        ], ['in_at.required' => 'IN time is required.']);

        $a = !empty($data['id']) ? EmployeeAttendance::findOrFail($data['id']) : null;
        $e = Employee::findOrFail($a ? $a->employee_id : $data['employee_id']);
        $date = $a ? $a->attendance_date->toDateString() : $data['attendance_date'];
        if ($date < self::keepFrom()) {
            return response()->json(['message' => 'Only the last ' . self::KEEP_DAYS . ' days of attendance can be edited.'], 422);
        }

        $in = Carbon::parse($data['in_at']);
        $out = !empty($data['out_at']) && !$request->boolean('remove_out') ? Carbon::parse($data['out_at']) : null;
        if ($in->toDateString() !== $date) {
            return response()->json(['message' => 'IN time must be on ' . Carbon::parse($date)->format('d-m-Y') . '.'], 422);
        }
        if ($out && $out->lte($in)) {
            return response()->json(['message' => 'OUT time must be after IN time.'], 422);
        }
        if ($out && $in->diffInHours($out) > 24) {
            return response()->json(['message' => 'OUT time must be within 24 hours of IN.'], 422);
        }

        if (!$a) {
            if (EmployeeAttendance::where('employee_id', $e->id)->where('attendance_date', $date)->exists()) {
                return response()->json(['message' => "{$e->employee_name} already has attendance on " . Carbon::parse($date)->format('d-m-Y') . '. Edit that one.'], 422);
            }
            $shift = $this->shiftForDate($e, $date);
            $a = new EmployeeAttendance([
                'employee_id' => $e->id,
                'attendance_date' => $date,
                'shift_timing_id' => $shift['id'] ?? null,
                'shift_name' => $shift['shift_name'] ?? null,
                'shift_in' => $shift['in_time'] ?? null,
                'shift_out' => $shift['out_time'] ?? null,
                'late_after' => $shift['late_after'] ?? null,
                'in_by' => $this->userName($request),
            ]);
        }

        $store = function (string $field, string $kind) use ($request, $a, $e, $date) {
            if (!$request->hasFile($field)) {
                return;
            }
            $old = $a->{$field};
            $a->{$field} = $request->file($field)->storeAs(
                'attendance_photos/' . $date,
                "{$e->id}_{$kind}_" . now()->format('His') . '_edit.' . ($request->file($field)->extension() ?: 'jpg'),
                'public'
            );
            if ($old) {
                \Storage::disk('public')->delete($old);
            }
        };

        $a->in_at = $in;
        $store('in_photo', 'in');
        if ($request->boolean('remove_out')) {
            if ($a->out_photo) {
                \Storage::disk('public')->delete($a->out_photo);
            }
            $a->out_at = null;
            $a->out_photo = null;
            $a->out_by = null;
        } else {
            if ($out && !$a->out_at) {
                $a->out_by = $this->userName($request);
            }
            $a->out_at = $out;
            $store('out_photo', 'out');
        }
        $a->edited_by = $this->userName($request);
        $a->edited_at = now();
        $a->edit_note = $data['edit_note'] ?? $a->edit_note;
        $a->save();

        return response()->json(['message' => 'Attendance saved.', 'record' => $this->presentRecord($a->fresh())]);
    }

    /** Admin: give / take back access for a late IN photo today (allow = 1 / 0). */
    public function allowLate(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can give access.'], 403);
        }
        $request->merge(['kind' => strtolower(trim((string) ($request->input('kind') ?: 'in')))]);
        $data = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'allow' => 'required|boolean',
            'kind' => 'required|in:in,out', // in = late IN, out = OUT before the shift's out time
        ]);
        $e = Employee::find($data['employee_id']);
        $date = now()->toDateString();
        if ($data['kind'] === 'out') {
            $open = $this->openRecord($e);
            if (!$open) {
                return response()->json(['message' => "{$e->employee_name} has no IN without OUT."], 422);
            }
            $date = $open->attendance_date->toDateString();
        }
        $what = $data['kind'] === 'out' ? 'early OUT' : 'late IN';
        if ($data['allow']) {
            DB::table('attendance_late_permits')->updateOrInsert(
                ['employee_id' => $e->id, 'permit_date' => $date, 'kind' => $data['kind']],
                ['allowed_by' => $this->userName($request), 'created_at' => now(), 'updated_at' => now()]
            );
            return response()->json(['message' => "Access given. {$e->employee_name} {$what} photo can be taken."]);
        }
        DB::table('attendance_late_permits')->where('employee_id', $e->id)->where('permit_date', $date)->where('kind', $data['kind'])->delete();
        return response()->json(['message' => "{$what} access removed for {$e->employee_name}."]);
    }

    /** Admin: delete a record and its photos. */
    public function adminDelete(Request $request, EmployeeAttendance $attendance)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can delete attendance.'], 403);
        }
        foreach (['in_photo', 'out_photo'] as $f) {
            if ($attendance->{$f}) {
                \Storage::disk('public')->delete($attendance->{$f});
            }
        }
        $attendance->delete();
        return response()->json(['message' => 'Attendance deleted.']);
    }

    /**
     * Present / absent report (admin). One row per employee per date from..to (max 62 days).
     * status: P = present (IN taken), A = absent (had a shift, no IN), OFF = no shift that day, PENDING = today, shift not started yet,
     * LEAVE / WO / HALF = approved leave / weekly off / half day leave. A day without IN that the admin marked on the
     * monthly grid shows that mark, so both pages agree.
     */
    public function report(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can view the attendance report.'], 403);
        }
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'employee_id' => 'nullable|integer',
        ]);
        $from = Carbon::parse($data['from']);
        $to = Carbon::parse($data['to']);
        if ($from->diffInDays($to) > 61) {
            return response()->json(['message' => 'Please choose up to 62 days.'], 422);
        }

        $employees = Employee::with('employeeType:id,type_name')
            ->when($data['employee_id'] ?? null, fn ($q, $id) => $q->where('id', $id))
            ->orderBy('employee_name')->get();
        $ids = $employees->pluck('id');
        $records = EmployeeAttendance::whereIn('employee_id', $ids)
            ->whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])->get()
            ->groupBy('employee_id');
        $rosters = EmployeeShiftRoster::whereIn('employee_id', $ids)->get()->groupBy('employee_id');
        $master = ShiftTiming::all()->keyBy('id');
        $approved = LeaveRequestController::approvedDays($from->toDateString(), $to->toDateString());
        $marks = DB::table('attendance_day_marks')->whereIn('employee_id', $ids)
            ->whereBetween('mark_date', [$from->toDateString(), $to->toDateString()])->get()
            ->keyBy(fn ($m) => $m->employee_id . '|' . substr((string) $m->mark_date, 0, 10));
        $codeStatus = ['P' => 'P', 'A' => 'A', 'L' => 'LEAVE', 'W' => 'WO', 'H' => 'HALF'];
        $now = now();
        $today = $now->toDateString();

        $rows = [];
        $summary = [];
        foreach ($employees as $e) {
            $recs = ($records->get($e->id) ?? collect())->keyBy(fn ($r) => $r->attendance_date->toDateString());
            $roster = $rosters->get($e->id) ?? collect();
            $sum = ['employee_id' => $e->id, 'employee_name' => $e->employee_name, 'P' => 0, 'A' => 0, 'L' => 0, 'OFF' => 0,
                'LEAVE' => 0, 'WO' => 0, 'HALF' => 0, 'OUT_MISSING' => 0];
            $countsFrom = self::countsFrom($e);
            for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
                $date = $d->toDateString();
                $rec = $recs->get($date);
                if (!$rec && !$e->is_active) {
                    continue;
                }
                $shift = null;
                if (!$rec) {
                    $sid = $this->rosterShiftId($roster, $date);
                    $shift = $sid ? $this->timingsFor($e, $sid, $master) : null;
                }
                $r = $this->presentRecord($rec);
                $mark = $rec || $date > $today ? null : $marks->get($e->id . '|' . $date);
                $code = $mark->code ?? ($approved[$e->id][$date] ?? null);
                if ($rec) {
                    $status = 'P';
                    $sum['P']++;
                    if ($r['late_minutes'] > 0) {
                        $sum['L']++;
                    }
                    if ($r['out_missing']) {
                        $sum['OUT_MISSING']++;
                    }
                } elseif ($code && $date <= $today) {
                    $status = $codeStatus[$code] ?? 'A';
                    $sum[$status]++;
                } elseif ($date < $countsFrom) {
                    $status = '-'; // not added / not joined yet
                } elseif (!$shift) {
                    $status = $date > $today ? '-' : 'OFF';
                    if ($status === 'OFF') {
                        $sum['OFF']++;
                    }
                } elseif ($date > $today) {
                    $status = '-';
                } elseif ($date === $today && $shift['in_time'] && $now->format('H:i') < ($shift['late_after'] ?: $shift['in_time'])) {
                    $status = 'PENDING';
                } else {
                    $status = 'A';
                    $sum['A']++;
                }
                $rows[] = array_merge([
                    'date' => $date,
                    'employee_id' => $e->id,
                    'employee_name' => $e->employee_name,
                    'designation' => $e->employeeType->type_name ?? $e->designation,
                    'status' => $status,
                    'marked_by' => $mark->marked_by ?? null,
                    'shift_name' => $rec->shift_name ?? ($shift['shift_name'] ?? null),
                    'shift_in' => $rec->shift_in ?? ($shift['in_time'] ?? null),
                    'shift_out' => $rec->shift_out ?? ($shift['out_time'] ?? null),
                    'late_after' => $rec->late_after ?? ($shift['late_after'] ?? null),
                ], $r ? array_intersect_key($r, array_flip(['id', 'in_at', 'in_photo', 'in_by', 'late_allowed_by', 'out_at', 'out_photo', 'out_by', 'early_out_allowed_by', 'edited_by', 'edited_at', 'edit_note', 'late_minutes', 'early_minutes', 'out_missing'])) : [
                    'id' => null, 'in_at' => null, 'in_photo' => null, 'in_by' => null, 'out_at' => null, 'out_photo' => null, 'out_by' => null,
                    'edited_by' => null, 'edited_at' => null, 'edit_note' => null, 'late_minutes' => 0, 'early_minutes' => 0, 'out_missing' => false,
                ]);
            }
            $summary[] = $sum;
        }
        return response()->json(['rows' => $rows, 'summary' => $summary]);
    }

    public const DAY_CODES = ['P', 'H', 'L', 'W', 'A']; // H = half day (shown as 1/2), A = absent

    /** Half day when IN..OUT is less than half of the shift time. */
    private static function isHalfDay(EmployeeAttendance $a): bool
    {
        if (!$a->in_at || !$a->out_at || !$a->shift_in || !$a->shift_out) {
            return false;
        }
        $date = $a->attendance_date->toDateString();
        $start = Carbon::parse("$date {$a->shift_in}");
        $end = Carbon::parse("$date {$a->shift_out}");
        if (self::crossesMidnight($a->shift_in, $a->shift_out)) {
            $end->addDay();
        }
        $shiftMin = $start->diffInMinutes($end);
        return $shiftMin > 0 && $a->in_at->diffInMinutes($a->out_at) < $shiftMin / 2;
    }

    /**
     * Monthly attendance grid (admin): one row per employee, days 1..31 with
     *   P = present (late = red P), H = half day (worked < half the shift), W = weekly off, L = leave, A = absent.
     * W / L come only from an admin-approved leave request; a past day without IN and without one is A.
     * The admin can change any day (attendance_day_marks).
     * Payment = salary - (salary / 30) x (L + A + half of 1/2 days). Absent days up to the employee's weekly off count
     * (less the approved W days) are not cut. With a joining date in the month only the days from it are paid.
     */
    public function monthly(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can view the attendance report.'], 403);
        }
        $data = $request->validate(['month' => 'required|date_format:Y-m']);
        $first = Carbon::parse($data['month'] . '-01')->startOfDay();
        $last = $first->copy()->endOfMonth();
        $today = now()->toDateString();
        $keepFrom = self::keepFrom();
        $days = $first->daysInMonth;

        $records = EmployeeAttendance::whereBetween('attendance_date', [$first->toDateString(), $last->toDateString()])
            ->whereNotNull('in_at')->get()->groupBy('employee_id');
        $marks = DB::table('attendance_day_marks')
            ->whereBetween('mark_date', [$first->toDateString(), $last->toDateString()])->get()->groupBy('employee_id');
        $employees = Employee::with('employeeType:id,type_name')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $records->keys()))
            ->orderBy('employee_name')->get();

        $approved = LeaveRequestController::approvedDays($first->toDateString(), $last->toDateString());

        $rows = $employees->map(function (Employee $e) use ($records, $marks, $approved, $first, $days, $today, $keepFrom) {
            $recs = ($records->get($e->id) ?? collect())->keyBy(fn ($r) => $r->attendance_date->toDateString());
            $mk = ($marks->get($e->id) ?? collect())->keyBy(fn ($m) => substr((string) $m->mark_date, 0, 10));
            $leave = $approved[$e->id] ?? [];
            $startFrom = self::countsFrom($e);
            $weeklyOff = (int) ($e->weekly_off ?? 0);

            $cells = [];
            for ($d = 1; $d <= $days; $d++) {
                $date = $first->copy()->day($d)->toDateString();
                $rec = $recs->get($date);
                $mark = $mk->get($date);
                $cell = ['day' => $d, 'date' => $date, 'code' => '', 'late' => false, 'manual' => false, 'auto' => '',
                    'in_at' => $rec?->in_at?->format('H:i'), 'out_at' => $rec?->out_at?->format('H:i'), 'marked_by' => $mark->marked_by ?? null,
                    'out_missing' => $rec ? self::outMissing($rec) : false, 'off_used' => false];
                if ($rec) {
                    // approved half day leave: 1/2 even if the worked time is more than half the shift
                    $cell['auto'] = (self::isHalfDay($rec) || ($leave[$date] ?? null) === 'H') ? 'H' : 'P';
                    $cell['late'] = self::lateMinutes($rec) > 0;
                } elseif (isset($leave[$date])) {
                    $cell['auto'] = $leave[$date]; // approved W / L / H request (future days too)
                } elseif ($date < $today && $date >= $startFrom) {
                    $cell['auto'] = 'A'; // no IN and no approved request
                }
                $cell['code'] = $cell['auto'];
                if ($mark && $date <= $today) {
                    $cell['code'] = $mark->code;
                    $cell['manual'] = true;
                }
                // 1/2 from an approved half day leave request (not just short working time)
                $cell['half_leave'] = $cell['code'] === 'H' && ($leave[$date] ?? null) === 'H';
                $cells[] = $cell;
            }

            $count = fn ($code) => collect($cells)->where('code', $code)->count();
            $p = $count('P');
            $h = $count('H');
            $l = $count('L');
            $a = $count('A');
            // joined this month: paid from the joining day (a month is always 30 days of salary)
            $join = $e->join_date ? Carbon::parse($e->join_date)->startOfDay() : null;
            $lastDay = $first->copy()->day($days);
            $paidDays = 30;
            if ($join && $join->gt($first)) {
                $paidDays = $join->gt($lastDay) ? 0 : min(30, $lastDay->day - $join->day + 1);
            }
            $beforeJoin = 30 - $paidDays;
            // weekly offs not taken as approved W cover that many absent days (fewer offs in a part month)
            $offLeft = max(0, (int) round($weeklyOff * $paidDays / 30) - $count('W'));
            $offUsed = 0;
            foreach ($cells as &$c) {
                if ($c['code'] === 'A' && $offUsed < $offLeft) {
                    $c['off_used'] = true;
                    $offUsed++;
                }
            }
            unset($c);
            // salary cut: one day = salary / 30; L and A = full day, 1/2 = half a day; W and late P = no cut
            $salary = (float) $e->salary;
            $cutDays = min(30, $l + $a - $offUsed + $h / 2 + $beforeJoin);
            $deduction = round($salary / 30 * $cutDays, 2);
            return [
                'employee_id' => $e->id,
                'employee_name' => $e->employee_name,
                'designation' => $e->employeeType->type_name ?? $e->designation,
                'is_active' => (bool) $e->is_active,
                'weekly_off' => $weeklyOff,
                'salary' => (float) $e->salary,
                'days' => $cells,
                'present' => $p + $h / 2,
                'late' => collect($cells)->where('code', 'P')->where('late', true)->count(),
                'half' => $h,
                'half_leave' => collect($cells)->where('half_leave', true)->count(),
                'leave' => $l + $h / 2,
                'week_off' => $count('W'),
                'absent' => $a,
                'off_used' => $offUsed,
                'join_date' => $e->join_date,
                'before_join' => $beforeJoin,
                'cut_days' => $cutDays,
                'deduction' => min($deduction, $salary),
                'payment' => max(0, round($salary - $deduction, 2)),
            ];
        })->values();

        return response()->json(['month' => $data['month'], 'days' => $days, 'keep_from' => $keepFrom, 'rows' => $rows]);
    }

    /** Admin changes one day's code on the monthly grid; empty code = back to automatic. */
    public function setDayMark(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can change attendance.'], 403);
        }
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'date' => 'required|date_format:Y-m-d',
            'code' => 'nullable|in:' . implode(',', self::DAY_CODES),
        ]);
        if ($data['date'] > now()->toDateString()) {
            return response()->json(['message' => 'Future dates cannot be marked.'], 422);
        }
        if ($data['date'] < self::keepFrom()) {
            return response()->json(['message' => 'Only the last ' . self::KEEP_DAYS . ' days of attendance can be edited.'], 422);
        }
        $where = ['employee_id' => $data['employee_id'], 'mark_date' => $data['date']];
        if (empty($data['code'])) {
            DB::table('attendance_day_marks')->where($where)->delete();
        } else {
            DB::table('attendance_day_marks')->updateOrInsert($where, [
                'code' => $data['code'], 'marked_by' => $this->userName($request), 'updated_at' => now(), 'created_at' => now(),
            ]);
        }
        return response()->json(['message' => 'Saved']);
    }
}
