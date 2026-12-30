<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Use after auth:sanctum: lets only superadmin accounts through. */
class SuperadminOnly
{
    public function handle(Request $request, Closure $next)
    {
        $role = strtolower(trim((string) optional($request->user())->role));
        if (!in_array($role, ['superadmin', 'super_admin'], true)) {
            return response()->json(['message' => 'Only SUPERADMIN can do this.'], 403);
        }

        return $next($request);
    }
}
