<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * ADMIN ACCESS master:
 *  - hidden: sidebar menus the "admin" role must NOT see (superadmin always sees everything)
 *  - user_perms: actions given to chosen "user" accounts, e.g. { "checkout-credit": ["VAMSI"] }
 *    (admin / superadmin always have them)
 * Kept in storage/app/admin_access.json (no DB table).
 */
class AdminAccessController extends Controller
{
    private const FILE = 'admin_access.json';

    // actions a superadmin can give to single user accounts
    public const USER_PERMS = ['checkout-credit', 'checkout-credit-cancel', 'checkout-settlement', 'checkout-tariff'];

    private function data(): array
    {
        if (!Storage::exists(self::FILE)) return [];
        return (array) json_decode(Storage::get(self::FILE), true);
    }

    private function hidden(array $data): array
    {
        return array_values(array_filter((array) ($data['hidden'] ?? []), 'is_string'));
    }

    private function userPerms(array $data): array
    {
        $out = [];
        foreach (self::USER_PERMS as $key) {
            $names = array_filter((array) (($data['user_perms'] ?? [])[$key] ?? []), 'is_string');
            $out[$key] = array_values(array_unique(array_map(fn ($n) => strtoupper(trim($n)), $names)));
        }
        return $out;
    }

    public function show(Request $request)
    {
        $data = $this->data();
        $perms = $this->userPerms($data);
        $me = strtoupper(trim((string) optional($request->user())->username));
        $role = strtolower((string) optional($request->user())->role);

        return response()->json([
            'hidden' => $this->hidden($data),
            'user_perms' => $perms,
            // the actions the logged-in account may use (admin / superadmin: all)
            'my_perms' => $role === 'user'
                ? array_values(array_filter(self::USER_PERMS, fn ($k) => in_array($me, $perms[$k], true)))
                : self::USER_PERMS,
            // accounts with role "user", for the Admin Access page
            'users' => \App\Models\User::whereRaw('LOWER(role) = ?', ['user'])->orderBy('username')->pluck('username')->values(),
        ]);
    }

    public function update(Request $request)
    {
        if (strtolower((string) optional($request->user())->role) !== 'superadmin') {
            return response()->json(['message' => 'Only SUPERADMIN can change admin access.'], 403);
        }
        $data = $this->data();

        // each part is saved only when sent, so the menu ticks and the user ticks don't wipe each other
        if ($request->has('hidden')) {
            $data['hidden'] = array_values(array_unique(array_filter((array) $request->input('hidden', []), 'is_string')));
        }
        if ($request->has('user_perms')) {
            $data['user_perms'] = $this->userPerms(['user_perms' => (array) $request->input('user_perms', [])]);
        }
        $data['hidden'] = $this->hidden($data);
        $data['user_perms'] = $this->userPerms($data);
        $data['updated_by'] = optional($request->user())->username;
        $data['updated_at'] = now()->toDateTimeString();

        Storage::put(self::FILE, json_encode($data, JSON_PRETTY_PRINT));
        return response()->json(['message' => 'Admin access saved', 'hidden' => $data['hidden'], 'user_perms' => $data['user_perms']]);
    }
}
