<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Leave (L) / weekly off (W) requests for employees.
 *  - Anyone logged in (reception) can raise one; it stays PENDING until admin approves / rejects.
 *  - A request raised by admin is also PENDING until approved.
 *  - Only APPROVED days show W / L on the monthly attendance grid.
 */
class LeaveRequestController extends Controller
{
    private const TABLE = 'attendance_leave_requests';

    private function isAdmin(Request $request): bool
    {
        $role = strtolower(str_replace([' ', '_'], '', (string) ($request->user()->role ?? '')));
        return in_array($role, ['admin', 'superadmin'], true);
    }

    private function userName(Request $request): ?string
    {
        $u = $request->user();
        return $u->name ?? $u->username ?? null;
    }

    /** Requests with the employee name and day count; newest first. Filters: status, employee_id, month (YYYY-MM). */
    public function index(Request $request)
    {
        $q = DB::table(self::TABLE . ' as r')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->select('r.*', 'e.employee_name', 'e.designation', 'e.weekly_off');
        if ($s = strtoupper((string) $request->input('status'))) {
            $q->where('r.status', $s);
        }
        if ($id = $request->input('employee_id')) {
            $q->where('r.employee_id', $id);
        }
        if (preg_match('/^\d{4}-\d{2}$/', (string) $request->input('month'))) {
            $first = Carbon::parse($request->input('month') . '-01');
            $q->where('r.from_date', '<=', $first->copy()->endOfMonth()->toDateString())
              ->where('r.to_date', '>=', $first->toDateString());
        }
        $rows = $q->orderByRaw("r.status = 'PENDING' DESC")->orderByDesc('r.id')->limit(300)->get()
            ->map(function ($r) {
                $r->days = Carbon::parse($r->from_date)->diffInDays(Carbon::parse($r->to_date)) + 1;
                return $r;
            });
        return response()->json($rows);
    }

    /**
     * Week offs of one employee in the month of $date: allowed = employee's weekly_off (per month),
     * used = PENDING + APPROVED W requests in that month ($exceptId = the request being edited).
     */
    private static function weekOffUsage(int $employeeId, string $date, ?int $exceptId = null): array
    {
        $first = Carbon::parse($date)->startOfMonth();
        $allowed = (int) (Employee::whereKey($employeeId)->value('weekly_off') ?? 0);
        $used = DB::table(self::TABLE)->where('employee_id', $employeeId)->where('type', 'W')
            ->whereIn('status', ['PENDING', 'APPROVED'])
            ->whereBetween('from_date', [$first->toDateString(), $first->copy()->endOfMonth()->toDateString()])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->count();
        return ['allowed' => $allowed, 'used' => $used, 'left' => max(0, $allowed - $used), 'month' => $first->format('F Y')];
    }

    /** 422 response when the employee has no week off left in that month, else null. */
    private static function weekOffBlocked(int $employeeId, string $date, ?int $exceptId = null)
    {
        $u = self::weekOffUsage($employeeId, $date, $exceptId);
        if ($u['left'] > 0) {
            return null;
        }
        return response()->json(['message' => "Weekly off already used ({$u['used']} of {$u['allowed']}) in {$u['month']}."], 422);
    }

    /** GET attendance/leave-requests/week-off?employee_id=&date=[&except_id=]: week offs allowed / used / left that month. */
    public function weekOff(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'date' => 'required|date_format:Y-m-d',
            'except_id' => 'nullable|integer',
        ]);
        return response()->json(self::weekOffUsage((int) $data['employee_id'], $data['date'], $data['except_id'] ?? null));
    }

    public function store(Request $request)
    {
        $request->merge(['type' => strtoupper(trim((string) $request->input('type')))]);
        $data = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'type' => 'required|in:W,L,H', // H = half day leave (shown as 1/2)
            'from_date' => 'required|date_format:Y-m-d',
            'reason' => 'nullable|string|max:500',
        ], ['from_date.required' => 'Please select the date.']);
        $data['to_date'] = $data['from_date']; // one request = one day
        if ($data['from_date'] < now()->subDays(AttendanceController::KEEP_DAYS)->toDateString()) {
            return response()->json(['message' => 'Only the last ' . AttendanceController::KEEP_DAYS . ' days can be requested.'], 422);
        }
        $clash = DB::table(self::TABLE)->where('employee_id', $data['employee_id'])->whereIn('status', ['PENDING', 'APPROVED'])
            ->where('from_date', '<=', $data['to_date'])->where('to_date', '>=', $data['from_date'])->first();
        if ($clash) {
            return response()->json(['message' => 'A ' . ($clash->status === 'PENDING' ? 'pending' : 'approved') . ' request already exists for '
                . Carbon::parse($data['from_date'])->format('d-m-Y') . '.'], 422);
        }
        if ($data['type'] === 'W' && ($blocked = self::weekOffBlocked((int) $data['employee_id'], $data['from_date']))) {
            return $blocked;
        }
        $admin = false; // every request (admin's too) starts PENDING and is approved separately
        $by = $this->userName($request);
        $id = DB::table(self::TABLE)->insertGetId([
            'employee_id' => $data['employee_id'],
            'type' => $data['type'],
            'from_date' => $data['from_date'],
            'to_date' => $data['to_date'],
            'reason' => $data['reason'] ?? null,
            'status' => $admin ? 'APPROVED' : 'PENDING',
            'requested_by' => $by,
            'decided_by' => $admin ? $by : null,
            'decided_at' => $admin ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return response()->json(['id' => $id, 'message' => $admin ? 'Saved and approved.' : 'Request sent to admin for approval.'], 201);
    }

    /** Admin: APPROVED / REJECTED (or back to PENDING). */
    public function decide(Request $request, int $id)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can approve requests.'], 403);
        }
        $request->merge(['status' => strtoupper(trim((string) $request->input('status')))]);
        $data = $request->validate([
            'status' => 'required|in:APPROVED,REJECTED,PENDING',
            'admin_note' => 'nullable|string|max:500',
        ]);
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if (!$row) {
            abort(404);
        }
        // a rejected week off brought back must still fit in that month's weekly off count
        if ($row->type === 'W' && $row->status === 'REJECTED' && $data['status'] !== 'REJECTED'
            && ($blocked = self::weekOffBlocked((int) $row->employee_id, (string) $row->from_date, $id))) {
            return $blocked;
        }
        DB::table(self::TABLE)->where('id', $id)->update([
            'status' => $data['status'],
            'admin_note' => $data['admin_note'] ?? $row->admin_note,
            'decided_by' => $data['status'] === 'PENDING' ? null : $this->userName($request),
            'decided_at' => $data['status'] === 'PENDING' ? null : now(),
            'updated_at' => now(),
        ]);
        return response()->json(['message' => ucfirst(strtolower($data['status']))]);
    }

    /** Superadmin only: change type / date / reason of a request (status stays as it is). */
    public function update(Request $request, int $id)
    {
        $role = strtolower(str_replace([' ', '_'], '', (string) ($request->user()->role ?? '')));
        if ($role !== 'superadmin') {
            return response()->json(['message' => 'Only super admin can edit a request.'], 403);
        }
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if (!$row) {
            abort(404);
        }
        $request->merge(['type' => strtoupper(trim((string) $request->input('type')))]);
        $data = $request->validate([
            'type' => 'required|in:W,L,H',
            'from_date' => 'required|date_format:Y-m-d',
            'reason' => 'nullable|string|max:500',
        ], ['from_date.required' => 'Please select the date.']);
        if ($data['from_date'] < now()->subDays(AttendanceController::KEEP_DAYS)->toDateString()) {
            return response()->json(['message' => 'Only the last ' . AttendanceController::KEEP_DAYS . ' days can be requested.'], 422);
        }
        $clash = DB::table(self::TABLE)->where('employee_id', $row->employee_id)->where('id', '!=', $id)
            ->whereIn('status', ['PENDING', 'APPROVED'])
            ->where('from_date', '<=', $data['from_date'])->where('to_date', '>=', $data['from_date'])->first();
        if ($clash) {
            return response()->json(['message' => 'A ' . ($clash->status === 'PENDING' ? 'pending' : 'approved') . ' request already exists for '
                . Carbon::parse($data['from_date'])->format('d-m-Y') . '.'], 422);
        }
        if ($data['type'] === 'W' && in_array($row->status, ['PENDING', 'APPROVED'], true)
            && ($blocked = self::weekOffBlocked((int) $row->employee_id, $data['from_date'], $id))) {
            return $blocked;
        }
        DB::table(self::TABLE)->where('id', $id)->update([
            'type' => $data['type'],
            'from_date' => $data['from_date'],
            'to_date' => $data['from_date'],
            'reason' => $data['reason'] ?? null,
            'admin_note' => trim(($row->admin_note ? $row->admin_note . ' | ' : '') . 'Edited by ' . ($this->userName($request) ?? 'super admin') . ' ' . now()->format('d-m-Y h:i A')),
            'updated_at' => now(),
        ]);
        return response()->json(['message' => 'Request updated']);
    }

    /** Reception can cancel its pending request; admin can delete any. */
    public function destroy(Request $request, int $id)
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if (!$row) {
            abort(404);
        }
        if (!$this->isAdmin($request) && $row->status !== 'PENDING') {
            return response()->json(['message' => 'Only a pending request can be cancelled.'], 403);
        }
        DB::table(self::TABLE)->where('id', $id)->delete();
        return response()->json(['message' => 'Deleted']);
    }

    /** Approved W / L / H (half day leave) per employee per date in a range: [employee_id => [date => 'W'|'L'|'H']]. */
    public static function approvedDays(string $from, string $to): array
    {
        $out = [];
        $rows = DB::table(self::TABLE)->where('status', 'APPROVED')
            ->where('from_date', '<=', $to)->where('to_date', '>=', $from)->orderBy('id')->get();
        foreach ($rows as $r) {
            $d = Carbon::parse(max($r->from_date, $from));
            $end = Carbon::parse(min($r->to_date, $to));
            for (; $d->lte($end); $d->addDay()) {
                $out[$r->employee_id][$d->toDateString()] = $r->type;
            }
        }
        return $out;
    }
}
