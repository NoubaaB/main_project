<?php

namespace App\Http\Middleware;

use App\Models\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermission
{
    /**
     * Handle an incoming request.
     * Checks if the authenticated user has the specified permission.
     *
     * Usage: middleware('check.permission:charges.create')
     */
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthorized.',
            ], 403);
        }

        // Support pipe-separated OR-permissions (e.g. "supplier_invoices.create|supplier_invoices.settlement")
        $permissions = array_values(array_filter(array_map('trim', explode('|', $permission))));

        $hasExplicitOptIn = false;
        foreach ($permissions as $perm) {
            if (Role::isExplicitOptInPermission($perm)) {
                $hasExplicitOptIn = true;
                break;
            }
        }

        // Super admins bypass standard checks, but NEVER explicit opt-in permissions
        if (!$hasExplicitOptIn && $user->isSuperAdmin()) {
            return $next($request);
        }

        $authorized = false;
        foreach ($permissions as $perm) {
            if ($user->hasPermission($perm)) {
                $authorized = true;
                break;
            }
        }

        if (!$authorized) {
            return response()->json([
                'message' => 'You do not have permission to perform this action.',
                'required_permission' => $permission,
            ], 403);
        }

        return $next($request);
    }
}
