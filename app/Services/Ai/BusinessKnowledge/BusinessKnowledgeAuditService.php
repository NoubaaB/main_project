<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessKnowledgeUsageLog;
use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleVersion;
use App\Models\User;
use App\Services\Ai\ErpSchemaInspector;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reproducibility & privacy-safe usage audit logger for Business Knowledge
 * searches, server-side calculations, and test/preview runs.
 *
 * Never stores restricted ERP row data, raw SQL, DB engine names, or secrets,
 * and unconditionally zeroes/nulls `result_value` on any denied outcome.
 */
class BusinessKnowledgeAuditService
{
    private const MAX_FILTER_ITEMS = 30;
    private const MAX_FILTER_DEPTH = 4;

    private const SECRET_PATTERNS = [
        '/\bsk-[A-Za-z0-9_-]{8,}\b/' => '[REDACTED]',
        '/\bBearer\s+\S+/i' => 'Bearer [REDACTED]',
        '/\b(password|passwd|pwd|secret|token|api[_-]?key)\s*([=:])\s*\S+/i' => '$1$2[REDACTED]',
        '/\b(?:mysql|mariadb|pgsql|postgres|postgresql|sqlite|mongodb|redis):\/\/[^\s\'",;\]\)]+/i' => '[REDACTED]',
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/' => '[REDACTED]',
    ];

    /**
     * Record a usage log entry with strict sanitization and null-on-denial invariants.
     *
     * @param array<string, mixed> $attributes
     */
    public function logUsage(array $attributes): AiBusinessKnowledgeUsageLog
    {
        $action = trim((string) ($attributes['action'] ?? AiBusinessKnowledgeUsageLog::ACTION_CALCULATE));
        if (!in_array($action, AiBusinessKnowledgeUsageLog::ACTIONS, true)) {
            $action = AiBusinessKnowledgeUsageLog::ACTION_CALCULATE;
        }

        $channel = trim((string) ($attributes['channel'] ?? AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL));
        if (!in_array($channel, AiBusinessKnowledgeUsageLog::CHANNELS, true)) {
            $channel = AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL;
        }

        $outcome = trim((string) ($attributes['outcome'] ?? AiBusinessKnowledgeUsageLog::OUTCOME_ERROR));
        if (!in_array($outcome, AiBusinessKnowledgeUsageLog::OUTCOMES, true)) {
            $outcome = AiBusinessKnowledgeUsageLog::OUTCOME_ERROR;
        }

        $resultValue = null;
        if ($outcome !== AiBusinessKnowledgeUsageLog::OUTCOME_DENIED
            && isset($attributes['result_value'])
            && is_numeric($attributes['result_value'])
        ) {
            $resultValue = (float) $attributes['result_value'];
        }

        $deniedReason = null;
        if (isset($attributes['denied_reason']) && is_string($attributes['denied_reason']) && trim($attributes['denied_reason']) !== '') {
            $deniedReason = $this->sanitizeReason($attributes['denied_reason']);
        }

        $queryText = null;
        if (isset($attributes['query_text']) && is_string($attributes['query_text']) && trim($attributes['query_text']) !== '') {
            $queryText = $this->sanitizeQueryText($attributes['query_text']);
        }

        $filters = is_array($attributes['filters'] ?? null)
            ? $this->sanitizeFilters($attributes['filters'])
            : null;

        $actorRole = isset($attributes['actor_role']) && is_string($attributes['actor_role'])
            ? Str::limit(trim($attributes['actor_role']), 100, '')
            : null;

        $agentRunId = isset($attributes['agent_run_id']) && is_string($attributes['agent_run_id']) && trim($attributes['agent_run_id']) !== ''
            ? Str::limit(trim($attributes['agent_run_id']), 36, '')
            : null;

        return AiBusinessKnowledgeUsageLog::create([
            'rule_id' => isset($attributes['rule_id']) ? (int) $attributes['rule_id'] : null,
            'rule_version_id' => isset($attributes['rule_version_id']) ? (int) $attributes['rule_version_id'] : null,
            'version_number' => isset($attributes['version_number']) ? (int) $attributes['version_number'] : null,
            'immutable_hash' => isset($attributes['immutable_hash']) && is_string($attributes['immutable_hash'])
                ? Str::limit(trim($attributes['immutable_hash']), 64, '')
                : null,
            'user_id' => isset($attributes['user_id']) ? (int) $attributes['user_id'] : null,
            'actor_role' => $actorRole,
            'channel' => $channel,
            'action' => $action,
            'query_text' => $queryText,
            'period_start' => $this->normalizeDate($attributes['period_start'] ?? null),
            'period_end' => $this->normalizeDate($attributes['period_end'] ?? null),
            'filters' => $filters,
            'outcome' => $outcome,
            'denied_reason' => $deniedReason,
            'result_value' => $resultValue,
            'result_unit' => isset($attributes['result_unit']) && is_string($attributes['result_unit'])
                ? Str::limit(trim($attributes['result_unit']), 32, '')
                : null,
            'agent_run_id' => $agentRunId,
            'duration_ms' => isset($attributes['duration_ms']) ? max(0, (int) $attributes['duration_ms']) : null,
            'created_at' => now(),
        ]);
    }

    /**
     * @param array<string, mixed> $filters
     */
    public function logSearch(
        ?User $user,
        string $queryText,
        array $filters = [],
        string $outcome = AiBusinessKnowledgeUsageLog::OUTCOME_SUCCESS,
        int $durationMs = 0,
        string $channel = AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL,
        ?string $agentRunId = null,
        ?string $deniedReason = null
    ): AiBusinessKnowledgeUsageLog {
        $user?->loadMissing('role');

        return $this->logUsage([
            'user_id' => $user?->id,
            'actor_role' => $user?->role?->name,
            'channel' => $channel,
            'action' => AiBusinessKnowledgeUsageLog::ACTION_SEARCH,
            'query_text' => $queryText,
            'filters' => $filters,
            'outcome' => $outcome,
            'denied_reason' => $deniedReason,
            'result_value' => null,
            'agent_run_id' => $agentRunId,
            'duration_ms' => $durationMs,
        ]);
    }

    /**
     * @param array<string, mixed> $filters
     */
    public function logCalculation(
        ?User $user,
        ?AiBusinessRule $rule,
        ?AiBusinessRuleVersion $version,
        ?string $periodStart,
        ?string $periodEnd,
        array $filters,
        string $outcome,
        ?float $resultValue = null,
        ?string $resultUnit = null,
        ?string $deniedReason = null,
        string $channel = AiBusinessKnowledgeUsageLog::CHANNEL_AI_TOOL,
        ?string $agentRunId = null,
        int $durationMs = 0
    ): AiBusinessKnowledgeUsageLog {
        $user?->loadMissing('role');

        return $this->logUsage([
            'rule_id' => $rule?->id ?? $version?->rule_id,
            'rule_version_id' => $version?->id,
            'version_number' => $version?->version_number,
            'immutable_hash' => $version?->immutable_hash,
            'user_id' => $user?->id,
            'actor_role' => $user?->role?->name,
            'channel' => $channel,
            'action' => AiBusinessKnowledgeUsageLog::ACTION_CALCULATE,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'filters' => $filters,
            'outcome' => $outcome,
            'denied_reason' => $deniedReason,
            'result_value' => $outcome === AiBusinessKnowledgeUsageLog::OUTCOME_DENIED ? null : $resultValue,
            'result_unit' => $resultUnit ?? $version?->unit,
            'agent_run_id' => $agentRunId,
            'duration_ms' => $durationMs,
        ]);
    }

    /**
     * @param array<string, mixed> $filters
     */
    public function logTest(
        ?User $user,
        AiBusinessRuleVersion $version,
        string $outcome,
        ?float $resultValue = null,
        ?string $deniedReason = null,
        int $durationMs = 0,
        string $channel = AiBusinessKnowledgeUsageLog::CHANNEL_UI_TEST,
        array $filters = []
    ): AiBusinessKnowledgeUsageLog {
        $user?->loadMissing('role');

        return $this->logUsage([
            'rule_id' => $version->rule_id,
            'rule_version_id' => $version->id,
            'version_number' => $version->version_number,
            'immutable_hash' => $version->immutable_hash,
            'user_id' => $user?->id,
            'actor_role' => $user?->role?->name,
            'channel' => $channel,
            'action' => AiBusinessKnowledgeUsageLog::ACTION_TEST,
            'filters' => $filters,
            'outcome' => $outcome,
            'denied_reason' => $deniedReason,
            'result_value' => $outcome === AiBusinessKnowledgeUsageLog::OUTCOME_DENIED ? null : $resultValue,
            'result_unit' => $version->unit,
            'duration_ms' => $durationMs,
        ]);
    }

    public function sanitizeReason(string $reason): string
    {
        $clean = $this->scrubSecrets(trim($reason));
        $clean = ErpSchemaInspector::scrubDatabaseError($clean, true);

        return Str::limit(trim($clean), 500, '...');
    }

    public function sanitizeQueryText(string $query): string
    {
        $clean = $this->scrubSecrets(trim($query));

        return Str::limit($clean, 300, '...');
    }

    /**
     * @param array<string|int, mixed> $filters
     * @return array<string|int, mixed>
     */
    private function sanitizeFilters(array $filters, int $depth = 0): array
    {
        if ($depth >= self::MAX_FILTER_DEPTH) {
            return ['__truncated__' => true];
        }

        $out = [];
        $count = 0;
        foreach ($filters as $k => $v) {
            if ($count >= self::MAX_FILTER_ITEMS) {
                break;
            }
            $count++;

            if (is_array($v)) {
                $out[$k] = $this->sanitizeFilters($v, $depth + 1);
            } elseif (is_string($v)) {
                $out[$k] = Str::limit($this->scrubSecrets($v), 120, '...');
            } elseif (is_scalar($v) || $v === null) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    private function scrubSecrets(string $text): string
    {
        $clean = $text;
        foreach (self::SECRET_PATTERNS as $pattern => $replacement) {
            $clean = preg_replace($pattern, $replacement, $clean) ?? $clean;
        }

        return $clean;
    }

    private function normalizeDate(mixed $raw): ?string
    {
        if ($raw === null || !is_scalar($raw) || trim((string) $raw) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $raw)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
