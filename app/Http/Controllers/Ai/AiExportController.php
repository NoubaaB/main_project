<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\AiExport;
use App\Models\User;
use App\Services\Ai\Agent\AiPermissionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves private server-generated AI tabular exports (.xlsx / .csv) with strict
 * owner isolation (no Super Admin bypass), TTL expiry enforcement, and live RBAC re-verification.
 */
class AiExportController extends Controller
{
    public function __construct(
        private AiPermissionGuard $permissionGuard
    ) {}

    public function download(Request $request, string $uuid): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        if (!$user) {
            return response()->json(['ok' => false, 'message' => 'Unauthenticated.'], 401);
        }

        // 1. Validate format query param (default: xlsx)
        $rawFormat = $request->query('format');
        $format = ($rawFormat === null || trim((string) $rawFormat) === '')
            ? 'xlsx'
            : strtolower(trim((string) $rawFormat));

        if (!in_array($format, ['csv', 'xlsx'], true)) {
            return response()->json([
                'ok' => false,
                'message' => 'Invalid export format. Allowed formats: csv, xlsx.',
            ], 422);
        }

        // 2. Lookup AiExport by uuid
        $cleanUuid = trim($uuid);
        $export = AiExport::where('uuid', $cleanUuid)->first();
        if (!$export) {
            return response()->json([
                'ok' => false,
                'message' => 'Export not found.',
            ], 404);
        }

        // 3. STRICT owner check (NO Super Admin bypass)
        if ((int) $export->user_id !== (int) $user->id) {
            return response()->json([
                'ok' => false,
                'message' => 'You are not authorized to download this export.',
            ], 403);
        }

        // 4. Expiry check
        if ($export->isExpired()) {
            return response()->json([
                'ok' => false,
                'message' => 'This export has expired. Please run the export again.',
            ], 410);
        }

        // 5. Live download-time RBAC re-check across all referenced tables
        $tablesReferenced = is_array($export->tables_referenced) ? $export->tables_referenced : [];
        if (empty($tablesReferenced)) {
            return response()->json([
                'ok' => false,
                'message' => 'Permission denied: export table scope is missing.',
            ], 403);
        }

        $rbac = $this->permissionGuard->canJoinTables($user, $tablesReferenced);
        if (empty($rbac['allowed'])) {
            return response()->json([
                'ok' => false,
                'message' => (string) ($rbac['reason'] ?? 'Permission denied for one or more tables in this export.'),
                'denied_tables' => $rbac['denied_tables'] ?? [],
            ], 403);
        }

        // 6. Verify requested format file exists on local disk & stays strictly within ai_exports/{user_id}/
        $rawPath = $format === 'csv' ? $export->csv_path : $export->xlsx_path;
        if (!is_string($rawPath) || trim($rawPath) === '') {
            return response()->json([
                'ok' => false,
                'message' => 'The requested export file format is not available.',
            ], 410);
        }

        $normalizedPath = ltrim(str_replace('\\', '/', trim($rawPath)), '/');
        $expectedPrefix = "ai_exports/{$user->id}/";
        if (str_contains($normalizedPath, '..') || !str_starts_with($normalizedPath, $expectedPrefix)) {
            return response()->json([
                'ok' => false,
                'message' => 'The requested export file is no longer available.',
            ], 410);
        }

        $disk = Storage::disk('local');
        if (!$disk->exists($normalizedPath)) {
            return response()->json([
                'ok' => false,
                'message' => 'The requested export file has been purged or is missing.',
            ], 410);
        }

        // 7. Stream file with RFC 5987 Content-Disposition and strict security headers
        $safeBase = preg_replace('/[^a-zA-Z0-9._-]+/', '_', (string) $export->filename_base) ?: 'export';
        $asciiFilename = $safeBase . '.' . $format;
        $encodedFilename = rawurlencode($asciiFilename);

        $contentType = $format === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=UTF-8';

        $headers = [
            'Content-Type' => $contentType,
            'Content-Disposition' => sprintf('attachment; filename="%s"; filename*=UTF-8\'\'%s', $asciiFilename, $encodedFilename),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ];

        $size = $disk->size($normalizedPath);
        if (is_int($size) && $size >= 0) {
            $headers['Content-Length'] = (string) $size;
        }

        return response()->stream(function () use ($disk, $normalizedPath): void {
            $stream = $disk->readStream($normalizedPath);
            if (is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, $headers);
    }
}
