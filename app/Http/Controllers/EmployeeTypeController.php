<?php

namespace App\Http\Controllers;

use App\Models\EmployeeType;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Attendance master: employee types (FRONT OFFICE, HOUSE KEEPING, SERVICE BOY ...).
 * Everyone can read the list; only admin / superadmin can add, edit or delete.
 */
class EmployeeTypeController extends Controller
{
    private function isAdmin(Request $request): bool
    {
        $role = strtolower(str_replace([' ', '_'], '', (string) ($request->user()->role ?? '')));
        return in_array($role, ['admin', 'superadmin'], true);
    }

    private function validated(Request $request, ?int $id = null): array
    {
        $request->merge(['type_name' => strtoupper(trim((string) $request->input('type_name')))]);
        return $request->validate([
            'type_name' => ['required', 'string', 'max:100', Rule::unique('employee_types', 'type_name')->ignore($id)],
        ]);
    }

    public function index()
    {
        return response()->json(EmployeeType::orderBy('type_name')->get());
    }

    public function store(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can change employee types.'], 403);
        }
        return response()->json(EmployeeType::create($this->validated($request)), 201);
    }

    public function show(EmployeeType $employeeType)
    {
        return response()->json($employeeType);
    }

    public function update(Request $request, EmployeeType $employeeType)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can change employee types.'], 403);
        }
        $employeeType->update($this->validated($request, $employeeType->id));
        return response()->json($employeeType->fresh());
    }

    public function destroy(Request $request, EmployeeType $employeeType)
    {
        if (!$this->isAdmin($request)) {
            return response()->json(['message' => 'Only admin can change employee types.'], 403);
        }
        if ($employeeType->shiftTimings()->exists()) {
            return response()->json(['message' => 'This employee type has shift timings. Delete or move those shifts first.'], 422);
        }
        $employeeType->delete();
        return response()->json(['message' => 'Employee type deleted.']);
    }
}
