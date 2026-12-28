<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Ai\Agent\AiSegmentPermissionGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Strict zero-bypass RBAC middleware for per-segment AI Assistant endpoints.
 *
 * Validates the authenticated user via AiSegmentPermissionGuard (fresh DB reload,
 * zero Super Admin / Admin or *.manage wildcard bypass) and returns HTTP 403 JSON on denial.
 *
 * Usage: middleware('check.ai.segment:chat')
 *        middleware('check.ai.segment:triggers.view')
 *        middleware('check.ai.segment:proactive.view')
 */
class CheckAiSegmentPermission
{
    public function __construct(
        private AiSegmentPermissionGuard $segmentGuard
    ) {}

    public function handle(Request $request, Closure $next, string $segmentKey): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $requiredPermission = $this->segmentGuard->requiredPermissionForSegment($segmentKey);

        if (!$user || !$this->segmentGuard->checkSegmentPermission($user, $segmentKey)) {
            return response()->json([
                'ok' => false,
                'permission_denied' => true,
                'code' => 'permission_denied',
                'message' => "You do not have explicit permission ({$requiredPermission}) to access this AI segment.",
                'required_permission' => $requiredPermission,
            ], 403);
        }

        return $next($request);
    }
}
