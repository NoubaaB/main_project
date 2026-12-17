<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationAuditLog;
use App\Models\User;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Append-only, hash-chained, deep-redacted audit service for Stage 4A AI mutations.
 *
 * Security note: Database-resident SHA-256 hash chains are tamper-evident (detecting
 * post-hoc row edits, truncations, or timestamp reordering), NOT tamper-proof against
 * a privileged DBA with direct write access who recomputes the entire chain. Production
 * deployments requiring non-repudiation should ship periodic head hashes to externally
 * signed or immutable WORM/object-lock audit checkpoints.
 */
class AiMutationAuditService
{
    private AiMutationPermissionGuard $guard;

    public function __construct(
        private AiToolExecutionLogger $logger,
        ?AiMutationPermissionGuard $guard = null
    ) {
        $this->guard = $guard ?? app(AiMutationPermissionGuard::class);
    }

    /**
     * Record an append-only, hash-chained audit entry with deep redaction.
     *
     * @param array<string, mixed> $data
     */
    public function record(string $eventType, User $actor, array $data = []): AiMutationAuditLog
    {
        $actor->loadMissing('role');

        /** @var Request|null $request */
        $request = ($data['request'] ?? null) instanceof Request ? $data['request'] : null;

        $retentionYears = max(7, (int) config('ai_mutations.audit_retention_years', 7));
        $createdAt = now()->utc()->setMicrosecond(0);
        $retentionUntil = $createdAt->copy()->addYears($retentionYears);

        $beforeSnapshot = is_array($data['before_snapshot'] ?? null)
            ? $this->logger->sanitizeArguments($data['before_snapshot'])
            : null;

        $afterSnapshot = is_array($data['after_snapshot'] ?? null)
            ? $this->logger->sanitizeArguments($data['after_snapshot'])
            : null;

        $resultSummary = $this->sanitizeAuditSummary($data['result_summary'] ?? null);

        $rawError = isset($data['error_message']) ? trim((string) $data['error_message']) : '';
        $errorMessage = $rawError !== '' ? $this->logger->sanitizeError($rawError) : null;

        $permissionsChecked = array_values(array_unique(array_filter(
            array_map('strval', (array) ($data['permissions_checked'] ?? [])),
            static fn (string $perm): bool => trim($perm) !== ''
        )));

        $clientIp = isset($data['client_ip'])
            ? Str::limit(trim((string) $data['client_ip']), 45, '')
            : ($request ? Str::limit((string) ($request->ip() ?? ''), 45, '') : null);
        if ($clientIp === '') {
            $clientIp = null;
        }

        $userAgentHash = $data['user_agent_hash'] ?? null;
        if ($userAgentHash === null && $request !== null) {
            $ua = (string) ($request->userAgent() ?? '');
            $userAgentHash = $ua !== '' ? hash('sha256', $ua) : null;
        }

        $actorRole = isset($data['actor_role'])
            ? (string) $data['actor_role']
            : ($actor->role?->name ? (string) $actor->role->name : null);

        $permissionFingerprint = isset($data['permission_fingerprint']) && trim((string) $data['permission_fingerprint']) !== ''
            ? trim((string) $data['permission_fingerprint'])
            : $this->guard->computePermissionFingerprint($actor);

        $attributes = [
            'audit_ref' => $this->generateUniqueAuditRef(),
            'proposal_id' => isset($data['proposal_id']) ? (int) $data['proposal_id'] : null,
            'proposal_uuid' => isset($data['proposal_uuid']) && trim((string) $data['proposal_uuid']) !== ''
                ? Str::limit(trim((string) $data['proposal_uuid']), 36, '')
                : null,
            'proposal_hash' => isset($data['proposal_hash']) && trim((string) $data['proposal_hash']) !== ''
                ? Str::limit(trim((string) $data['proposal_hash']), 64, '')
                : null,
            'agent_run_id' => isset($data['agent_run_id']) && trim((string) $data['agent_run_id']) !== ''
                ? Str::limit(trim((string) $data['agent_run_id']), 36, '')
                : null,
            'idempotency_key' => isset($data['idempotency_key']) && trim((string) $data['idempotency_key']) !== ''
                ? Str::limit(trim((string) $data['idempotency_key']), 100, '')
                : null,
            'event_type' => Str::limit(trim($eventType), 60, ''),
            'actor_user_id' => (int) $actor->id,
            'actor_name' => Str::limit((string) $actor->name, 120, ''),
            'actor_role' => $actorRole !== null ? Str::limit($actorRole, 100, '') : null,
            'permission_fingerprint' => Str::limit($permissionFingerprint, 64, ''),
            'permissions_checked' => $permissionsChecked,
            'permission_granted' => (bool) ($data['permission_granted'] ?? false),
            'module_key' => isset($data['module_key']) && trim((string) $data['module_key']) !== ''
                ? Str::limit(trim((string) $data['module_key']), 80, '')
                : null,
            'action_name' => isset($data['action_name']) && trim((string) $data['action_name']) !== ''
                ? Str::limit(trim((string) $data['action_name']), 80, '')
                : null,
            'domain_service' => isset($data['domain_service']) && trim((string) $data['domain_service']) !== ''
                ? Str::limit(trim((string) $data['domain_service']), 160, '')
                : null,
            'target_type' => isset($data['target_type']) && trim((string) $data['target_type']) !== ''
                ? Str::limit(trim((string) $data['target_type']), 120, '')
                : null,
            'target_id' => isset($data['target_id']) && trim((string) $data['target_id']) !== ''
                ? Str::limit(trim((string) $data['target_id']), 80, '')
                : null,
            'target_count' => max(0, (int) ($data['target_count'] ?? 0)),
            'before_snapshot' => $beforeSnapshot,
            'after_snapshot' => $afterSnapshot,
            'result_status' => Str::limit(trim((string) ($data['result_status'] ?? 'ok')), 40, ''),
            'result_summary' => $resultSummary,
            'error_message' => $errorMessage,
            'client_ip' => $clientIp,
            'user_agent_hash' => $userAgentHash ? Str::limit((string) $userAgentHash, 64, '') : null,
            'retention_until' => $retentionUntil,
            'created_at' => $createdAt,
        ];

        return DB::transaction(function () use ($attributes): AiMutationAuditLog {
            $prevHash = AiMutationAuditLog::query()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->value('entry_hash');

            $attributes['prev_hash'] = $prevHash ? (string) $prevHash : null;
            $attributes['entry_hash'] = $this->computeCanonicalEntryHash($attributes);

            return AiMutationAuditLog::create($attributes);
        });
    }

    /**
     * Verify chronological hash-chain linkage and canonical entry_hash integrity.
     *
     * Note: DB-stored hash chains provide tamper-evidence only; a privileged DBA could
     * rewrite and re-hash rows unless head hashes are mirrored to externally signed or
     * immutable audit checkpoints in production.
     *
     * @return array{
     *   ok: bool,
     *   checked: int,
     *   errors: array<int, array<string, mixed>>,
     *   head_hash: ?string
     * }
     */
    public function verifyHashChain(int $limit = 500): array
    {
        $limit = max(1, min(5000, $limit));

        $rows = AiMutationAuditLog::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        if ($rows->isEmpty()) {
            return [
                'ok' => true,
                'checked' => 0,
                'errors' => [],
                'head_hash' => null,
            ];
        }

        /** @var AiMutationAuditLog $first */
        $first = $rows->first();
        $prevRow = AiMutationAuditLog::query()
            ->where('id', '<', $first->id)
            ->orderByDesc('id')
            ->first(['entry_hash', 'created_at']);
        $expectedPrevHash = $prevRow?->entry_hash !== null ? (string) $prevRow->entry_hash : null;
        $prevCreatedAt = $this->parseAuditTimestamp($prevRow?->created_at);

        $errors = [];

        foreach ($rows as $row) {
            $entryHash = (string) ($row->entry_hash ?? '');
            if ($entryHash === '' || !preg_match('/^[a-f0-9]{64}$/i', $entryHash)) {
                $errors[] = [
                    'id' => $row->id,
                    'audit_ref' => $row->audit_ref,
                    'issue' => 'invalid_entry_hash',
                ];
            }

            $rowCreatedAt = $this->parseAuditTimestamp($row->created_at);
            if ($prevCreatedAt !== null && $rowCreatedAt !== null && $rowCreatedAt->lt($prevCreatedAt)) {
                $errors[] = [
                    'id' => $row->id,
                    'audit_ref' => $row->audit_ref,
                    'issue' => 'timestamp_order_anomaly',
                ];
            }

            $actualPrev = $row->prev_hash !== null ? (string) $row->prev_hash : null;
            if ($expectedPrevHash === null) {
                if ($actualPrev !== null) {
                    $errors[] = [
                        'id' => $row->id,
                        'audit_ref' => $row->audit_ref,
                        'issue' => 'prev_hash_expected_null',
                    ];
                }
            } elseif ($actualPrev === null || !hash_equals($expectedPrevHash, $actualPrev)) {
                $errors[] = [
                    'id' => $row->id,
                    'audit_ref' => $row->audit_ref,
                    'issue' => 'prev_hash_mismatch',
                ];
            }

            $recomputed = $this->computeCanonicalEntryHash([
                'audit_ref' => $row->audit_ref,
                'proposal_id' => $row->proposal_id,
                'proposal_uuid' => $row->proposal_uuid,
                'proposal_hash' => $row->proposal_hash,
                'agent_run_id' => $row->agent_run_id,
                'idempotency_key' => $row->idempotency_key,
                'event_type' => $row->event_type,
                'actor_user_id' => $row->actor_user_id,
                'actor_name' => $row->actor_name,
                'actor_role' => $row->actor_role,
                'permission_fingerprint' => $row->permission_fingerprint,
                'permissions_checked' => $row->permissions_checked,
                'permission_granted' => $row->permission_granted,
                'module_key' => $row->module_key,
                'action_name' => $row->action_name,
                'domain_service' => $row->domain_service,
                'target_type' => $row->target_type,
                'target_id' => $row->target_id,
                'target_count' => $row->target_count,
                'before_snapshot' => $row->before_snapshot,
                'after_snapshot' => $row->after_snapshot,
                'result_status' => $row->result_status,
                'result_summary' => $row->result_summary,
                'error_message' => $row->error_message,
                'client_ip' => $row->client_ip,
                'user_agent_hash' => $row->user_agent_hash,
                'retention_until' => $row->retention_until,
                'prev_hash' => $row->prev_hash,
                'created_at' => $row->created_at,
            ]);

            if (!hash_equals($entryHash, $recomputed)) {
                $errors[] = [
                    'id' => $row->id,
                    'audit_ref' => $row->audit_ref,
                    'issue' => 'entry_hash_mismatch',
                ];
            }

            $expectedPrevHash = $entryHash;
            if ($rowCreatedAt !== null) {
                $prevCreatedAt = $rowCreatedAt;
            }
        }

        return [
            'ok' => empty($errors),
            'checked' => $rows->count(),
            'errors' => $errors,
            'head_hash' => $expectedPrevHash,
        ];
    }

    /**
     * Compute canonical SHA-256 entry_hash for an audit entry payload.
     *
     * @param array<string, mixed> $attributes
     */
    public function computeCanonicalEntryHash(array $attributes): string
    {
        $canonical = [
            'audit_ref' => (string) ($attributes['audit_ref'] ?? ''),
            'proposal_id' => isset($attributes['proposal_id']) ? (int) $attributes['proposal_id'] : null,
            'proposal_uuid' => isset($attributes['proposal_uuid']) ? (string) $attributes['proposal_uuid'] : null,
            'proposal_hash' => isset($attributes['proposal_hash']) ? (string) $attributes['proposal_hash'] : null,
            'agent_run_id' => isset($attributes['agent_run_id']) ? (string) $attributes['agent_run_id'] : null,
            'idempotency_key' => isset($attributes['idempotency_key']) ? (string) $attributes['idempotency_key'] : null,
            'event_type' => (string) ($attributes['event_type'] ?? ''),
            'actor_user_id' => isset($attributes['actor_user_id']) ? (int) $attributes['actor_user_id'] : null,
            'actor_name' => isset($attributes['actor_name']) ? (string) $attributes['actor_name'] : null,
            'actor_role' => isset($attributes['actor_role']) ? (string) $attributes['actor_role'] : null,
            'permission_fingerprint' => isset($attributes['permission_fingerprint']) ? (string) $attributes['permission_fingerprint'] : null,
            'permissions_checked' => $this->canonicalizeValue($attributes['permissions_checked'] ?? null),
            'permission_granted' => (bool) ($attributes['permission_granted'] ?? false),
            'module_key' => isset($attributes['module_key']) ? (string) $attributes['module_key'] : null,
            'action_name' => isset($attributes['action_name']) ? (string) $attributes['action_name'] : null,
            'domain_service' => isset($attributes['domain_service']) ? (string) $attributes['domain_service'] : null,
            'target_type' => isset($attributes['target_type']) ? (string) $attributes['target_type'] : null,
            'target_id' => isset($attributes['target_id']) ? (string) $attributes['target_id'] : null,
            'target_count' => (int) ($attributes['target_count'] ?? 0),
            'before_snapshot' => $this->canonicalizeValue($attributes['before_snapshot'] ?? null),
            'after_snapshot' => $this->canonicalizeValue($attributes['after_snapshot'] ?? null),
            'result_status' => (string) ($attributes['result_status'] ?? 'ok'),
            'result_summary' => $this->canonicalizeValue($attributes['result_summary'] ?? null),
            'error_message' => isset($attributes['error_message']) ? (string) $attributes['error_message'] : null,
            'client_ip' => isset($attributes['client_ip']) ? (string) $attributes['client_ip'] : null,
            'user_agent_hash' => isset($attributes['user_agent_hash']) ? (string) $attributes['user_agent_hash'] : null,
            'retention_until' => $this->formatTimestampForHash($attributes['retention_until'] ?? null),
            'prev_hash' => isset($attributes['prev_hash']) ? (string) $attributes['prev_hash'] : null,
            'created_at' => $this->formatTimestampForHash($attributes['created_at'] ?? null),
        ];

        $json = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return hash('sha256', $json);
    }

    /**
     * Sanitize result_summary using AiToolExecutionLogger while retaining safe non-secret metadata.
     *
     * @return array<string, mixed>|null
     */
    private function sanitizeAuditSummary(mixed $rawSummary): ?array
    {
        if (!is_array($rawSummary)) {
            return null;
        }

        $toolSummary = $this->logger->sanitizeResultSummary($rawSummary);
        $metaWithoutRawRows = Arr::except($rawSummary, ['rows', 'ui_components']);
        $sanitizedMeta = $this->logger->sanitizeArguments($metaWithoutRawRows);

        return array_merge($sanitizedMeta, $toolSummary);
    }

    private function generateUniqueAuditRef(): string
    {
        $prefix = 'MAUD-' . now()->utc()->format('Ymd') . '-';

        for ($i = 0; $i < 5; $i++) {
            $candidate = $prefix . strtoupper(bin2hex(random_bytes(4)));
            if (!AiMutationAuditLog::query()->where('audit_ref', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix . strtoupper(Str::random(8));
    }

    private function parseAuditTimestamp(mixed $value): ?\Illuminate\Support\Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return \Illuminate\Support\Carbon::instance($value)->utc();
        }

        return \Illuminate\Support\Carbon::parse((string) $value)->utc();
    }

    private function formatTimestampForHash(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return $value->copy()->utc()->setMicrosecond(0)->format('Y-m-d H:i:s');
        }

        return \Illuminate\Support\Carbon::parse((string) $value)
            ->utc()
            ->setMicrosecond(0)
            ->format('Y-m-d H:i:s');
    }

    private function canonicalizeValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->canonicalizeValue($item), $value);
        }

        $sorted = [];
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        foreach ($keys as $k) {
            $sorted[$k] = $this->canonicalizeValue($value[$k]);
        }

        return $sorted;
    }
}
