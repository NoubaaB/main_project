<?php

namespace App\Services\Ai\Agent;

use App\Models\AiToolCall;
use App\Models\User;
use App\Services\Ai\ErpSchemaInspector;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Audit persistence & deep sanitization logger for AI tool executions.
 */
class AiToolExecutionLogger
{
    public const MAX_ARG_STRING_LENGTH = 500;
    public const MAX_ERROR_STRING_LENGTH = 1000;
    public const MAX_DEPTH = 6;
    public const MAX_ITEMS_PER_LEVEL = 50;

    private const SENSITIVE_KEY_PATTERN = '/(pass(word|wd)?|secret|token|api[-_]?key|auth(orization)?|bearer|cookie|credential|private[-_]?key|encryption[-_]?key|session[-_]?id|smtp|dsn|cin|rib|iban|phone|telephone|whatsapp|mobile|email|address|challenge_phrase(_hash)?|file_?content|raw_?content|extracted_?text|base64)/i';

    private const SUMMARY_METADATA_KEYS = [
        'ok',
        'row_count',
        'columns',
        'truncated',
        'tables_referenced',
        'ui_component_types',
        'mode',
        'scope',
        'tool_kind',
    ];

    /**
     * Compute a deterministic SHA-256 call signature from tool name and canonical sorted JSON arguments.
     *
     * @param array<string, mixed> $arguments
     */
    public function computeCallSignature(string $toolName, array $arguments): string
    {
        $canonical = [
            'tool' => trim($toolName),
            'arguments' => $this->canonicalizeValue($arguments),
        ];

        $json = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return hash('sha256', $json);
    }

    /**
     * Recursively scrub sensitive keys/values, cap depth/item counts, and truncate long strings.
     *
     * @param array<string|int, mixed> $arguments
     * @return array<string|int, mixed>
     */
    public function sanitizeArguments(array $arguments, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['__truncated__' => true];
        }

        $sanitized = [];
        $count = 0;
        $total = count($arguments);

        foreach ($arguments as $key => $value) {
            if ($count >= self::MAX_ITEMS_PER_LEVEL) {
                $sanitized['__truncated_items__'] = $total - self::MAX_ITEMS_PER_LEVEL;
                break;
            }
            $count++;

            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                $sanitized[$key] = '[REDACTED]';
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeArguments($value, $depth + 1);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->truncateString(
                    $this->scrubSecretsFromString($value),
                    self::MAX_ARG_STRING_LENGTH
                );
            } elseif (is_scalar($value) || $value === null) {
                $sanitized[$key] = $value;
            } else {
                $sanitized[$key] = '[UNSERIALIZABLE:' . get_debug_type($value) . ']';
            }
        }

        return $sanitized;
    }

    /**
     * Scrub credentials/tokens and database engine/driver fingerprints from error messages and cap length.
     */
    public function sanitizeError(string $error): string
    {
        $clean = $this->scrubSecretsFromString(trim($error));
        $clean = ErpSchemaInspector::scrubDatabaseError($clean, false);

        return $this->truncateString($clean, self::MAX_ERROR_STRING_LENGTH);
    }

    /**
     * Keep only compact execution metadata — never full DB rows or sensitive dumps.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public function sanitizeResultSummary(array $result): array
    {
        $summary = [];

        foreach (self::SUMMARY_METADATA_KEYS as $key) {
            if (!array_key_exists($key, $result)) {
                continue;
            }

            $val = $result[$key];
            if ($key === 'ok' || $key === 'truncated') {
                $summary[$key] = (bool) $val;
            } elseif ($key === 'row_count') {
                $summary[$key] = $val !== null ? max(0, (int) $val) : null;
            } elseif (in_array($key, ['columns', 'tables_referenced', 'ui_component_types'], true)) {
                $summary[$key] = $this->sanitizeStringList(is_array($val) ? $val : []);
            } else {
                $summary[$key] = is_string($val)
                    ? $this->truncateString($this->scrubSecretsFromString($val), 120)
                    : (is_scalar($val) ? $val : null);
            }
        }

        if (!array_key_exists('row_count', $summary) && is_array($result['rows'] ?? null)) {
            $summary['row_count'] = count($result['rows']);
        }

        if (!array_key_exists('columns', $summary) && is_array($result['rows'] ?? null) && !empty($result['rows'])) {
            $firstRow = reset($result['rows']);
            if (is_array($firstRow)) {
                $summary['columns'] = $this->sanitizeStringList(array_keys($firstRow));
            }
        }

        if (!array_key_exists('ui_component_types', $summary) && is_array($result['ui_components'] ?? null)) {
            $types = [];
            foreach ($result['ui_components'] as $comp) {
                if (is_array($comp) && !empty($comp['type']) && is_string($comp['type'])) {
                    $types[] = $comp['type'];
                }
            }
            if (!empty($types)) {
                $summary['ui_component_types'] = $this->sanitizeStringList(array_values(array_unique($types)));
            }
        }

        return $summary;
    }

    /**
     * Record a pending tool call before permission validation and execution.
     *
     * @param array<string, mixed> $arguments
     * @param array<int, string> $requiredPermissions
     */
    public function recordPending(
        User $user,
        string $agentRunId,
        string $toolCallId,
        string $toolName,
        int $roundNumber,
        array $arguments,
        array $requiredPermissions = [],
        ?int $conversationId = null,
        ?int $aiMessageId = null,
        ?string $modelId = null,
        bool $incognito = false,
        ?string $callSignature = null,
        ?string $idempotencyKey = null
    ): AiToolCall {
        $user->loadMissing('role');

        $cleanCallId = trim($toolCallId);
        $cleanIdempotency = $idempotencyKey !== null ? trim($idempotencyKey) : '';

        if ($cleanCallId === '') {
            $storedToolCallId = null;
            $storedIdempotencyKey = $cleanIdempotency !== ''
                ? Str::limit($cleanIdempotency, 100, '')
                : 'internal_' . (string) Str::uuid();
        } else {
            $storedToolCallId = Str::limit($cleanCallId, 100, '');
            $storedIdempotencyKey = $cleanIdempotency !== ''
                ? Str::limit($cleanIdempotency, 100, '')
                : null;
        }

        $signature = $callSignature ?: $this->computeCallSignature($toolName, $arguments);
        $actorRole = $user->role?->name ? Str::limit((string) $user->role->name, 100, '') : null;

        return AiToolCall::create([
            'agent_run_id' => $agentRunId,
            'tool_call_id' => $storedToolCallId,
            'idempotency_key' => $storedIdempotencyKey,
            'call_signature' => $signature,
            'user_id' => $user->id,
            'actor_role' => $actorRole,
            'conversation_id' => $incognito ? null : $conversationId,
            'ai_message_id' => $incognito ? null : $aiMessageId,
            'tool_name' => Str::limit(trim($toolName), 100, ''),
            'round_number' => max(1, min(255, $roundNumber)),
            'status' => AiToolCall::STATUS_PENDING,
            'permission_granted' => false,
            'required_permissions' => array_values(array_unique(array_map('strval', $requiredPermissions))),
            'arguments' => $this->sanitizeArguments($arguments),
            'model_id' => $modelId ? Str::limit($modelId, 150, '') : null,
            'incognito' => $incognito,
        ]);
    }

    /**
     * Transition a pending tool call to running state after authorization and argument validation.
     *
     * @param array<string, mixed> $validatedArgs
     */
    public function markRunning(AiToolCall $record, array $validatedArgs = [], ?string $callSignature = null): void
    {
        $updates = [
            'status' => AiToolCall::STATUS_RUNNING,
            'permission_granted' => true,
            'started_at' => now(),
        ];

        if (!empty($validatedArgs)) {
            $updates['arguments'] = $this->sanitizeArguments($validatedArgs);
        }

        if ($callSignature !== null && trim($callSignature) !== '') {
            $updates['call_signature'] = trim($callSignature);
        }

        $record->update($updates);
    }

    /**
     * Transition a running tool call to success with sanitized compact metadata.
     *
     * @param array<string, mixed> $result
     */
    public function markSuccess(AiToolCall $record, array $result, int $durationMs): void
    {
        $summary = $this->sanitizeResultSummary($result);
        $rowCount = isset($result['row_count'])
            ? (int) $result['row_count']
            : (isset($summary['row_count']) ? (int) $summary['row_count'] : null);

        $record->update([
            'status' => AiToolCall::STATUS_SUCCESS,
            'finished_at' => now(),
            'duration_ms' => max(0, $durationMs),
            'row_count' => $rowCount !== null ? max(0, $rowCount) : null,
            'result_summary' => $summary,
            'error_message' => null,
        ]);
    }

    /**
     * @param array<int, string> $requiredPerms
     */
    public function markDenied(AiToolCall $record, string $reason, array $requiredPerms = [], int $durationMs = 0): void
    {
        $updates = [
            'status' => AiToolCall::STATUS_DENIED,
            'permission_granted' => false,
            'error_message' => $this->sanitizeError($reason),
            'finished_at' => now(),
            'duration_ms' => max(0, $durationMs),
        ];

        if (!empty($requiredPerms)) {
            $updates['required_permissions'] = array_values(array_unique(array_map('strval', $requiredPerms)));
        }

        $record->update($updates);
    }

    public function markValidationError(AiToolCall $record, string $error, int $durationMs = 0): void
    {
        $record->update([
            'status' => AiToolCall::STATUS_VALIDATION_ERROR,
            'error_message' => $this->sanitizeError($error),
            'finished_at' => now(),
            'duration_ms' => max(0, $durationMs),
        ]);
    }

    public function markDuplicateBlocked(
        AiToolCall $record,
        string $reason = 'Duplicate tool call blocked in current agent run.',
        int $durationMs = 0,
        ?string $callSignature = null
    ): void {
        $updates = [
            'status' => AiToolCall::STATUS_DUPLICATE_BLOCKED,
            'error_message' => $this->sanitizeError($reason),
            'finished_at' => now(),
            'duration_ms' => max(0, $durationMs),
        ];

        if ($callSignature !== null && trim($callSignature) !== '') {
            $updates['call_signature'] = trim($callSignature);
        }

        $record->update($updates);
    }

    public function markTimeout(AiToolCall $record, string $error, int $durationMs): void
    {
        $record->update([
            'status' => AiToolCall::STATUS_TIMEOUT,
            'error_message' => $this->sanitizeError($error),
            'finished_at' => now(),
            'duration_ms' => max(0, $durationMs),
        ]);
    }

    public function markError(AiToolCall $record, string $error, int $durationMs): void
    {
        $record->update([
            'status' => AiToolCall::STATUS_ERROR,
            'error_message' => $this->sanitizeError($error),
            'finished_at' => now(),
            'duration_ms' => max(0, $durationMs),
        ]);
    }

    /**
     * Check whether an identical call signature has already run or succeeded in this agent run.
     */
    public function hasExecutedSignature(string $agentRunId, string $callSignature): bool
    {
        return AiToolCall::query()
            ->where('agent_run_id', $agentRunId)
            ->where('call_signature', $callSignature)
            ->whereIn('status', [AiToolCall::STATUS_RUNNING, AiToolCall::STATUS_SUCCESS])
            ->exists();
    }

    /**
     * Link all unattached tool calls for an agent run to the persisted assistant AiMessage.
     */
    public function attachAssistantMessage(string $agentRunId, int $aiMessageId): int
    {
        return AiToolCall::query()
            ->where('agent_run_id', $agentRunId)
            ->whereNull('ai_message_id')
            ->update(['ai_message_id' => $aiMessageId]);
    }

    /**
     * Find incomplete (pending/running) tool call records, optionally scoped to an agent run or staleness age.
     *
     * @return Collection<int, AiToolCall>
     */
    public function findIncompleteExecutions(?string $agentRunId = null, int $staleSeconds = 0): Collection
    {
        $query = AiToolCall::query()
            ->incomplete()
            ->orderBy('id');

        if ($agentRunId !== null && trim($agentRunId) !== '') {
            $query->forRun(trim($agentRunId));
        }

        if ($staleSeconds > 0) {
            $cutoff = now()->subSeconds($staleSeconds);
            $query->where(function ($q) use ($cutoff): void {
                $q->where('started_at', '<=', $cutoff)
                    ->orWhere(function ($q2) use ($cutoff): void {
                        $q2->whereNull('started_at')->where('created_at', '<=', $cutoff);
                    });
            });
        }

        return $query->get();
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

    private function scrubSecretsFromString(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $patterns = [
            '/data:image\/[a-z0-9.+-]+;base64,[A-Za-z0-9+\/=\s]{16,}/i' => '[IMAGE_DATA_REDACTED]',
            '/storage[\/\\\\]app[\/\\\\]private[\/\\\\][^\s\'",;\]\)]+/i' => '[PRIVATE_PATH_REDACTED]',
            '/(?:[A-Za-z]:)?[\/\\\\](?:xampp|var|home|srv|Users)[\/\\\\][^\s\'",;\]\)]+/i' => '[PATH_REDACTED]',
            '/\bsk-[A-Za-z0-9_-]{8,}\b/' => '[REDACTED]',
            '/\bBearer\s+\S+/i' => 'Bearer [REDACTED]',
            '/\b(password|passwd|pwd)\s*([=:])\s*\S+/i' => '$1$2[REDACTED]',
            '/\b(?:mysql|mariadb|pgsql|postgres|postgresql|sqlite|mongodb|redis):\/\/[^\s\'",;\]\)]+/i' => '[REDACTED]',
            '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/' => '[REDACTED]',
            '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/' => '[REDACTED]',
            '/(?<!\w)\+[1-9]\d{0,2}(?:[\s.\-]?\d{2,4}){2,5}\b/' => '[REDACTED]',
            '/\b0[5-7](?:[\s.\-]?\d{2}){4}\b/' => '[REDACTED]',
        ];

        $cleaned = $text;
        foreach ($patterns as $regex => $replacement) {
            $cleaned = preg_replace($regex, $replacement, $cleaned) ?? $cleaned;
        }

        return $cleaned;
    }

    private function truncateString(string $text, int $maxChars): string
    {
        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }

        return mb_substr($text, 0, max(1, $maxChars - 3), 'UTF-8') . '...';
    }

    /**
     * @param array<int|string, mixed> $items
     * @return array<int, string>
     */
    private function sanitizeStringList(array $items): array
    {
        $out = [];
        foreach (array_slice(array_values($items), 0, self::MAX_ITEMS_PER_LEVEL) as $item) {
            if (is_scalar($item)) {
                $out[] = $this->truncateString($this->scrubSecretsFromString((string) $item), 120);
            }
        }

        return $out;
    }
}
