<?php

namespace App\Http\Controllers;

use App\Models\ShiftTiming;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Attendance master: shifts (A / B / C) per employee type. Timings are set per employee.
 * Everyone can read the list; only admin / superadmin can add, edit or delete.
 */
class ShiftTimingController extends Controller
{
    private function isAdmin(Request $request): bool
    {
        $role = strtolower(str_replace([' ', '_'], '', (string) ($request->user()->role ?? '')));
        return in_array($role, ['admin', 'superadmin'], true);
    }

    private function rules(Request $request, ?int $id = null): array
    {
        return [
            'employee_type_id' => 'required|integer|exists:employee_types,id',
            // same shift name (A / B / C) allowed once per employee type
            'shift_name' => ['required', 'string', 'max:100',
                Rule::unique('shift_timings', 'shift_name')
                    ->where('employee_type_id', $request->input('employee_type_id'))
                    ->ignore($id)],
            // timings are set per employee (Employee Details); the master holds only the shift name
            'is_active' => 'nullable|boolean',
        ];
    }

    public function index()
    {
        $rows = ShiftTiming::with('employeeType:id,type_name')
            ->orderBy('employee_type_id')->orderBy('shift_name')->get()
            ->map(function ($s) {
                $s->employee_type_name = $s->employeeType->type_name ?? null;
                unset($s->employeeType);
                return $s;
            });
        return response()->json($rows);
    }

    public function store(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can change shift timings.'], 403);
        }
        $request->merge(['shift_name' => strtoupper(trim((string) $request->input('shift_name')))]);
        $data = $request->validate($this->rules($request), ['shift_name.unique' => 'This shift name already exists for this employee type.']);
        $data['is_active'] = $data['is_active'] ?? true;
        return response()->json(ShiftTiming::create($data), 201);
    }

    public function show(ShiftTiming $shiftTiming)
    {
        return response()->json($shiftTiming);
    }

    public function update(Request $request, ShiftTiming $shiftTiming)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can change shift timings.'], 403);
        }
        $request->merge(['shift_name' => strtoupper(trim((string) $request->input('shift_name')))]);
        $data = $request->validate($this->rules($request, $shiftTiming->id), ['shift_name.unique' => 'This shift name already exists for this employee type.']);
        $data['is_active'] = $data['is_active'] ?? $shiftTiming->is_active;
        $shiftTiming->update($data);
        return response()->json($shiftTiming->fresh());
    }

    public function destroy(Request $request, ShiftTiming $shiftTiming)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can change shift timings.'], 403);
        }
        $shiftTiming->delete();
        return response()->json(['message' => 'Shift timing deleted.']);
    }
}
