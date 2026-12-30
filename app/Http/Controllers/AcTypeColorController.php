<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Masters: AC / NON AC colours for the dashboard room box border. Everyone reads; admin changes. */
class AcTypeColorController extends Controller
{
    private function isAdmin(Request $request): bool
    {
        $role = strtolower(str_replace([' ', '_'], '', (string) ($request->user()->role ?? '')));
        return in_array($role, ['admin', 'superadmin'], true);
    }

    private function denied()
    {
        return response()->json(['message' => 'Only admin can change AC / NON AC colours.'], 403);
    }

    private function data(Request $request, ?int $id = null): array
    {
        $request->merge(['name' => strtoupper(trim(preg_replace('/\s+/', ' ', (string) $request->input('name'))))]);
        return $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique('ac_type_colors', 'name')->ignore($id)],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], ['color.regex' => 'Pick a colour.']);
    }

    public function index()
    {
        return response()->json(DB::table('ac_type_colors')->orderBy('id')->get());
    }

    public function store(Request $request)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        $d = $this->data($request);
        $id = DB::table('ac_type_colors')->insertGetId($d + ['created_at' => now(), 'updated_at' => now()]);
        return response()->json(DB::table('ac_type_colors')->find($id), 201);
    }

    public function update(Request $request, int $id)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        abort_unless(DB::table('ac_type_colors')->where('id', $id)->exists(), 404);
        $d = $this->data($request, $id);
        DB::table('ac_type_colors')->where('id', $id)->update($d + ['updated_at' => now()]);
        return response()->json(DB::table('ac_type_colors')->find($id));
    }

    public function destroy(Request $request, int $id)
    {
        if (!$this->isAdmin($request)) {
            return $this->denied();
        }
        DB::table('ac_type_colors')->where('id', $id)->delete();
        return response()->json(['message' => 'Deleted.']);
    }
}
