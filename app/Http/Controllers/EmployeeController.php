<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeShiftRoster;
use App\Models\EmployeeType;
use App\Models\ShiftTiming;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Attendance: employee details. Admin / superadmin only.
 * Sent as multipart (FormData): the 4 documents (person photo, aadhar proof, bio data, bank details)
 * may each be an image or a PDF. Update is POST /employees/{id} so files can be sent.
 */
class EmployeeController extends Controller
{
    private function isAdmin(Request $request): bool
    {
        $role = strtolower(str_replace([' ', '_'], '', (string) ($request->user()->role ?? '')));
        return in_array($role, ['admin', 'superadmin'], true);
    }

    private function denied()
    {
        return response()->json(['message' => 'Only admin can manage employees.'], 403);
    }

    private function present(Employee $e): array
    {
        $ids = $e->shift_timing_ids ?: ($e->shift_timing_id ? [$e->shift_timing_id] : []);
        $master = ShiftTiming::whereIn('id', $ids)->get(['id', 'shift_name', 'in_time', 'out_time', 'late_after'])->keyBy('id');
        $own = collect($e->shift_times ?: [])->keyBy('id');
        // the employee's own timings per shift; falls back to the shift master
        $shifts = collect($ids)->map(function ($id) use ($master, $own) {
            $m = $master->get($id);
            $o = $own->get($id);
            return [
                'id' => (int) $id,
                'shift_name' => $m->shift_name ?? '?',
                'in_time' => $o['in_time'] ?? substr((string) ($m->in_time ?? ''), 0, 5),
                'out_time' => $o['out_time'] ?? substr((string) ($m->out_time ?? ''), 0, 5),
                'late_after' => $o ? ($o['late_after'] ?? null) : ($m && $m->late_after ? substr((string) $m->late_after, 0, 5) : null),
            ];
        })->sortBy('shift_name')->values();
        // today's shift from the roster (null when no roster covers today)
        $today = EmployeeShiftRoster::activeFor($e->id, now()->toDateString());
        $todayShift = $today ? $shifts->firstWhere('id', (int) $today->shift_timing_id) : null;
        return array_merge($e->toArray(), [
            'employee_type_name' => $e->employeeType->type_name ?? null,
            'shift_timing_ids' => array_map('intval', $ids),
            'shifts' => $shifts,
            'today_shift' => $todayShift ?: ($today ? ['id' => (int) $today->shift_timing_id, 'shift_name' => $today->shiftTiming->shift_name ?? '?'] : null),
            'shift_name' => $shifts->pluck('shift_name')->implode(', ') ?: null,
            'shift_timing' => null,
            'employee_type' => null,
        ]);
    }

    private function validated(Request $request): array
    {
        foreach (['employee_name', 'designation'] as $f) {
            if ($request->has($f)) {
                $request->merge([$f => strtoupper(trim((string) $request->input($f)))]);
            }
        }
        $doc = 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:10240';
        $data = $request->validate([
            'employee_name' => 'required|string|max:150',
            'phone_no' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:150',
            'designation' => 'nullable|string|max:100',
            'employee_type_id' => 'required|integer|exists:employee_types,id',
            'shift_times' => 'required|array|min:1',
            'shift_times.*.id' => 'required|integer|distinct|exists:shift_timings,id',
            'shift_times.*.in_time' => 'required|date_format:H:i',
            'shift_times.*.out_time' => 'required|date_format:H:i',
            'shift_times.*.late_after' => 'nullable|date_format:H:i',
            'weekly_off' => 'nullable|integer|min:0|max:31',
            'join_date' => 'nullable|date_format:Y-m-d',
            'salary' => 'nullable|numeric|min:0',
            'remark' => 'nullable|string|max:1000',
            'is_active' => 'nullable|boolean',
            'person_photo' => $doc,
            'aadhar_proof' => $doc,
            'bio_data' => $doc,
            'bank_details' => $doc,
        ]);

        foreach (Employee::DOCUMENTS as $f) {
            unset($data[$f]); // files are stored separately
        }
        // one or more shifts (SHIFT A, SHIFT B ...) of the chosen employee type, each with this employee's own timings
        $times = collect($data['shift_times'])->map(fn ($t) => [
            'id' => (int) $t['id'],
            'in_time' => $t['in_time'],
            'out_time' => $t['out_time'],
            'late_after' => ($t['late_after'] ?? null) ?: null,
        ])->values();
        $ids = $times->pluck('id')->all();
        if (ShiftTiming::whereIn('id', $ids)->where(fn ($q) => $q->where('employee_type_id', '!=', $data['employee_type_id'])->orWhereNull('employee_type_id'))->exists()) {
            abort(response()->json(['message' => 'A selected shift does not belong to the selected employee type.'], 422));
        }
        $first = $times->first();
        $data['shift_times'] = $times->all();
        $data['shift_timing_ids'] = $ids;
        $data['shift_timing_id'] = $first['id'];
        $data['in_time'] = $first['in_time'];
        $data['out_time'] = $first['out_time'];
        $data['late_after'] = $first['late_after'];
        // designation = the employee type (one field on the screen)
        $data['designation'] = EmployeeType::find($data['employee_type_id'])->type_name ?? ($data['designation'] ?? null);
        return $data;
    }

    private function saveDocuments(Request $request, Employee $e): void
    {
        foreach (Employee::DOCUMENTS as $f) {
            if ($request->hasFile($f)) {
                $old = $e->{$f};
                $e->{$f} = $request->file($f)->store("employee_docs/{$e->id}", 'public');
                if ($old) {
                    Storage::disk('public')->delete($old);
                }
            } elseif ($request->boolean("remove_{$f}") && $e->{$f}) {
                Storage::disk('public')->delete($e->{$f});
                $e->{$f} = null;
            }
        }
        $e->save();
    }

    public function index(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        $rows = Employee::with(['employeeType:id,type_name', 'shiftTiming'])->orderBy('employee_name')->get();
        return response()->json($rows->map(fn ($e) => $this->present($e)));
    }

    public function store(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        $data = $this->validated($request);
        $data['is_active'] = $data['is_active'] ?? true;
        $data['weekly_off'] = $data['weekly_off'] ?? 4;
        $data['salary'] = $data['salary'] ?? 0;
        $e = Employee::create($data);
        $this->saveDocuments($request, $e);
        return response()->json($this->present($e->fresh(['employeeType', 'shiftTiming'])), 201);
    }

    public function show(Request $request, Employee $employee)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        return response()->json($this->present($employee->load(['employeeType', 'shiftTiming'])));
    }

    public function update(Request $request, Employee $employee)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        $data = $this->validated($request);
        $oldTimes = $employee->shift_times ?: [];
        $employee->update($data);
        AttendanceController::applyNewTimings($employee, $oldTimes);
        $this->saveDocuments($request, $employee);
        return response()->json($this->present($employee->fresh(['employeeType', 'shiftTiming'])));
    }

    /** Active / Inactive: an inactive employee is hidden from the attendance / report dropdowns (history stays). */
    public function setStatus(Request $request, Employee $employee)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        $data = $request->validate(['is_active' => 'required|boolean']);
        $employee->update(['is_active' => (bool) $data['is_active']]);
        return response()->json($this->present($employee->fresh(['employeeType', 'shiftTiming'])));
    }

    public function destroy(Request $request, Employee $employee)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        Storage::disk('public')->deleteDirectory("employee_docs/{$employee->id}");
        $employee->delete();
        return response()->json(['message' => 'Employee deleted.']);
    }

    /** Save only the shift timings list of an existing employee (the form's + ADD / edit / delete save straight away). */
    public function saveShiftTimes(Request $request, Employee $employee)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        $data = $request->validate([
            'shift_times' => 'required|array|min:1',
            'shift_times.*.id' => 'required|integer|distinct|exists:shift_timings,id',
            'shift_times.*.in_time' => 'required|date_format:H:i',
            'shift_times.*.out_time' => 'required|date_format:H:i',
            'shift_times.*.late_after' => 'nullable|date_format:H:i',
        ], ['shift_times.required' => 'An employee needs at least one shift.', 'shift_times.min' => 'An employee needs at least one shift.']);
        $times = collect($data['shift_times'])->map(fn ($t) => [
            'id' => (int) $t['id'],
            'in_time' => $t['in_time'],
            'out_time' => $t['out_time'],
            'late_after' => ($t['late_after'] ?? null) ?: null,
        ])->values();
        $ids = $times->pluck('id')->all();
        if (ShiftTiming::whereIn('id', $ids)->where(fn ($q) => $q->where('employee_type_id', '!=', $employee->employee_type_id)->orWhereNull('employee_type_id'))->exists()) {
            return response()->json(['message' => 'A selected shift does not belong to the employee designation.'], 422);
        }
        $first = $times->first();
        $oldTimes = $employee->shift_times ?: [];
        $employee->update([
            'shift_times' => $times->all(),
            'shift_timing_ids' => $ids,
            'shift_timing_id' => $first['id'],
            'in_time' => $first['in_time'],
            'out_time' => $first['out_time'],
            'late_after' => $first['late_after'],
        ]);
        AttendanceController::applyNewTimings($employee, $oldTimes);
        return response()->json($this->present($employee->fresh(['employeeType', 'shiftTiming'])));
    }

    // ---- Shift roster: which shift on which dates (shorter range wins, so one day inside a range overrides it) ----

    private function rosterRows(Employee $employee)
    {
        return EmployeeShiftRoster::with('shiftTiming:id,shift_name')
            ->where('employee_id', $employee->id)
            // monthly patterns first (by day), then date overrides (newest date first)
            ->orderByRaw("type = 'date' ASC")->orderBy('from_day')->orderByDesc('from_date')->orderByDesc('id')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'type' => $r->type,
                'shift_timing_id' => (int) $r->shift_timing_id,
                'shift_name' => $r->shiftTiming->shift_name ?? '?',
                'from_day' => $r->from_day,
                'to_day' => $r->to_day,
                'from_date' => $r->from_date?->toDateString(),
                'to_date' => $r->to_date?->toDateString(),
                'created_by' => $r->created_by,
            ]);
    }

    public function roster(Request $request, Employee $employee)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        return response()->json($this->rosterRows($employee));
    }

    public function addRoster(Request $request, Employee $employee)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        // monthly: days from_day..to_day of every month; date: one exact date that overrides the monthly pattern
        // (the frontend API helper upper-cases payloads, so "MONTHLY" / "DATE" arrive)
        $request->merge(['type' => strtolower(trim((string) $request->input('type')))]);
        $data = $request->validate([
            'type' => 'required|in:monthly,date',
            'shift_timing_id' => 'required|integer|exists:shift_timings,id',
            'from_day' => 'required_if:type,monthly|nullable|integer|min:1|max:31',
            'to_day' => 'required_if:type,monthly|nullable|integer|min:1|max:31|gte:from_day',
            'date' => 'required_if:type,date|nullable|date_format:Y-m-d',
        ], ['to_day.gte' => 'To day must be on or after from day.']);
        if ($data['type'] === 'monthly') {
            $data = ['type' => 'monthly', 'shift_timing_id' => $data['shift_timing_id'],
                'from_day' => (int) $data['from_day'], 'to_day' => (int) $data['to_day'], 'from_date' => null, 'to_date' => null];
        } else {
            $data = ['type' => 'date', 'shift_timing_id' => $data['shift_timing_id'],
                'from_day' => null, 'to_day' => null, 'from_date' => $data['date'], 'to_date' => $data['date']];
            // one override per date: replace an earlier one
            EmployeeShiftRoster::where('employee_id', $employee->id)->where('type', 'date')
                ->whereDate('from_date', $data['from_date'])->delete();
        }

        // only a shift that has this employee's timings saved (Shift Timings section)
        $ids = array_map('intval', $employee->shift_timing_ids ?: ($employee->shift_timing_id ? [$employee->shift_timing_id] : []));
        if (!in_array((int) $data['shift_timing_id'], $ids, true)) {
            $name = ShiftTiming::find($data['shift_timing_id'])->shift_name ?? '';
            return response()->json(['message' => "Add SHIFT {$name} timings in Shift Timings first."], 422);
        }
        EmployeeShiftRoster::create($data + [
            'employee_id' => $employee->id,
            'created_by' => $request->user()->name ?? $request->user()->username ?? null,
        ]);
        return response()->json($this->rosterRows($employee), 201);
    }

    public function deleteRoster(Request $request, Employee $employee, EmployeeShiftRoster $roster)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        if ((int) $roster->employee_id !== (int) $employee->id) {
            abort(404);
        }
        $roster->delete();
        return response()->json($this->rosterRows($employee));
    }
}
