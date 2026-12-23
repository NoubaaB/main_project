<?php

namespace App\Services\Audit;

/**
 * Deep recursive redaction & SQL/schema stripping service for Stage 9C Audit Log Center.
 *
 * Security invariants:
 * - Never partial-masks secrets; sensitive values are replaced wholly with `'[REDACTED]'`.
 * - Enforces bounded recursion (MAX_DEPTH = 6, MAX_ITEMS_PER_LEVEL = 50).
 * - Strips SQL/schema/table/column fields whenever the viewer lacks explicit `ai.view_sql`.
 */
class AuditRedactionService
{
    public const REDACTED_VALUE = '[REDACTED]';
    public const MAX_DEPTH = 6;
    public const MAX_ITEMS_PER_LEVEL = 50;

    private const SENSITIVE_KEY_PATTERN = '/(?:^|[_-])(pass(?:word|wd)?|pwd|secret|token|api[-_]?key|apikey|auth(?:orization)?|auth[-_]?key|auth_token|bearer|cookies?|credentials?|private[-_]?key|public[-_]?key|secret[-_]?key|client[-_]?secret|encrypted[-_]?password|encryption[-_]?key|session(?:[-_]?id)?|smtp(?:_host|_port|_user(?:name)?|_pass(?:word)?)?|dsn|challenge_phrase(?:_hash)?|remember_token|two_factor(?:_secret|_recovery_codes)?|recovery_codes?|prompt|system_prompt|user_prompt|raw_headers|headers|request_body|file_?content|raw_?content|uploaded[-_]?content|extracted_?text|base64|p256dh|vapid|jwt|rib|iban|swift|cni|cin|cnss|phone|telephone|whatsapp|mobile|email|address|ip[-_]?address|remote[-_]?addr|x[-_]?forwarded[-_]?for|client_ip|user_agent(?:_hash)?|permission_fingerprint|idempotency_key|webhook|mail_(?:host|port|username|password|encryption|from_address)|support_(?:email|phone|whatsapp)|salt|pin|otp)(?:$|[_-])|password|passwd|secret|token|api[-_]?key|bearer|cookie|credential|private[-_]?key|encryption[-_]?key|auth[-_]?key|secret[-_]?key|client[-_]?secret|encrypted[-_]?password|smtp|dsn|challenge_phrase|remember_token|two_factor|recovery_code|raw_headers|request_body|file_?content|raw_?content|uploaded[-_]?content|extracted_?text|base64|p256dh|vapid|jwt|ip[-_]?address|remote[-_]?addr|x[-_]?forwarded[-_]?for/i';

    /**
     * Keys stripped recursively from `ai_tool_calls.arguments` when `!ai.view_sql`.
     *
     * @var array<int, string>
     */
    private const SQL_ARGUMENT_KEYS = [
        'table',
        'tables',
        'select',
        'aggregates',
        'joins',
        'filters',
        'group_by',
        'order_by',
        'search',
        'sql',
        'executed_sql',
        'sql_summary',
        'columns',
        'tables_referenced',
        'raw_arguments',
        'query',
    ];

    /**
     * Keys stripped recursively from `result_summary` / snapshots when `!ai.view_sql`.
     *
     * @var array<int, string>
     */
    private const SQL_METADATA_KEYS = [
        'sql',
        'executed_sql',
        'sql_summary',
        'columns',
        'tables_referenced',
        'tables',
        'table',
        'select',
        'aggregates',
        'joins',
        'filters',
        'group_by',
        'order_by',
        'raw_arguments',
        'query',
    ];

    /**
     * Recursively redact sensitive keys and string secrets across nested arrays.
     *
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    public function redactArray(array $data, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['__truncated__' => true];
        }

        $redacted = [];
        $count = 0;
        $total = count($data);

        foreach ($data as $key => $value) {
            if ($count >= self::MAX_ITEMS_PER_LEVEL) {
                $redacted['__truncated_items__'] = $total - self::MAX_ITEMS_PER_LEVEL;
                break;
            }
            $count++;

            $keyStr = is_string($key) ? $key : null;
            $redacted[$key] = $this->redactValue($value, $keyStr, $depth);
        }

        return $redacted;
    }

    /**
     * Redact a single value, checking key sensitivity first, then nested structures or string patterns.
     */
    public function redactValue(mixed $value, ?string $key = null, int $depth = 0): mixed
    {
        if ($key !== null && $this->isSensitiveKey($key)) {
            return self::REDACTED_VALUE;
        }

        if (is_array($value)) {
            return $this->redactArray($value, $depth + 1);
        }

        if (is_string($value)) {
            return $this->scrubString($value);
        }

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        return '[UNSERIALIZABLE:' . get_debug_type($value) . ']';
    }

    /**
     * Scrub credentials, tokens, JWTs, DSNs, data URIs, local paths, emails, and phones inside strings.
     */
    public function scrubString(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $patterns = [
            '/data:[a-z0-9.+-]+\/[a-z0-9.+-]+;base64,[A-Za-z0-9+\/=\s]{16,}/i' => self::REDACTED_VALUE,
            '/storage[\/\\\\]app[\/\\\\]private[\/\\\\][^\s\'",;\]\)]+/i' => self::REDACTED_VALUE,
            '/(?:[A-Za-z]:)?[\/\\\\](?:xampp|var|home|srv|Users)[\/\\\\][^\s\'",;\]\)]+/i' => self::REDACTED_VALUE,
            '/\bsk-[A-Za-z0-9_-]{8,}\b/' => self::REDACTED_VALUE,
            '/\bBearer\s+\S+/i' => 'Bearer ' . self::REDACTED_VALUE,
            '/\b(password|passwd|pwd|secret|token|api[-_]?key)\s*([=:])\s*\S+/i' => '$1$2' . self::REDACTED_VALUE,
            '/\b(mysql|pgsql|postgres|postgresql|redis|smtp|smtps|mongodb|amqp):\/\/[^@\s\/]+@/i' => '$1://' . self::REDACTED_VALUE . '@',
            '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/' => self::REDACTED_VALUE,
            '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/' => self::REDACTED_VALUE,
            '/(?<!\w)\+[1-9]\d{0,2}(?:[\s.\-]?\d{2,4}){2,5}\b/' => self::REDACTED_VALUE,
            '/\b0[5-7](?:[\s.\-]?\d{2}){4}\b/' => self::REDACTED_VALUE,
            '/\b[A-Z]{2}\d{2}[A-Z0-9]{10,30}\b/' => self::REDACTED_VALUE,
        ];

        $cleaned = $text;
        foreach ($patterns as $regex => $replacement) {
            $cleaned = preg_replace($regex, $replacement, $cleaned) ?? $cleaned;
        }

        return $cleaned;
    }

    /**
     * Strip SQL, schema, table, and column projection fields from tool arguments when `!ai.view_sql`.
     *
     * @param array<string|int, mixed> $arguments
     * @return array<string|int, mixed>
     */
    public function stripSqlAndSchemaFromArguments(array $arguments, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['__truncated__' => true];
        }

        $cleaned = [];
        $count = 0;
        $total = count($arguments);

        foreach ($arguments as $key => $value) {
            if ($count >= self::MAX_ITEMS_PER_LEVEL) {
                $cleaned['__truncated_items__'] = $total - self::MAX_ITEMS_PER_LEVEL;
                break;
            }
            $count++;

            if (is_string($key) && in_array(strtolower($key), self::SQL_ARGUMENT_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $cleaned[$key] = $this->stripSqlAndSchemaFromArguments($value, $depth + 1);
            } elseif (is_string($value)) {
                $lowerKey = is_string($key) ? strtolower($key) : '';
                if (in_array($lowerKey, ['error', 'error_message', 'exception', 'sql_error', 'err', 'detail', 'details', 'reason'], true)) {
                    $cleaned[$key] = $this->sanitizeSqlError($value);
                } else {
                    $cleaned[$key] = $this->scrubSqlFromText($value);
                }
            } else {
                $cleaned[$key] = $value;
            }
        }

        return $cleaned;
    }

    /**
     * Recursively remove SQL payload keys and schema/column metadata when `!ai.view_sql`.
     *
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    public function stripSqlMetadata(array $data, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['__truncated__' => true];
        }

        $cleaned = [];
        $count = 0;
        $total = count($data);

        foreach ($data as $key => $value) {
            if ($count >= self::MAX_ITEMS_PER_LEVEL) {
                $cleaned['__truncated_items__'] = $total - self::MAX_ITEMS_PER_LEVEL;
                break;
            }
            $count++;

            if (is_string($key) && in_array(strtolower($key), self::SQL_METADATA_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $cleaned[$key] = $this->stripSqlMetadata($value, $depth + 1);
            } elseif (is_string($value)) {
                $lowerKey = is_string($key) ? strtolower($key) : '';
                if (in_array($lowerKey, ['error', 'error_message', 'exception', 'sql_error', 'err'], true)) {
                    $cleaned[$key] = $this->sanitizeSqlError($value);
                } else {
                    $cleaned[$key] = $this->scrubSqlFromText($value);
                }
            } else {
                $cleaned[$key] = $value;
            }
        }

        return $cleaned;
    }

    /**
     * Strip embedded SQL queries, driver SQLSTATE details, and DB table/column names from arbitrary strings.
     */
    public function scrubSqlFromText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $scrubbed = $this->scrubString($text);
        $matched = false;
        $stripped = $this->stripSqlPatterns($scrubbed, $matched);

        if (!$matched) {
            return $stripped;
        }

        $trimmed = trim($stripped, " \t\n\r\0\x0B:-");
        if ($trimmed === '') {
            return self::REDACTED_VALUE;
        }

        return $trimmed . ' ' . self::REDACTED_VALUE;
    }

    /**
     * Strip SQL clauses, connection details, and secrets from error messages when `!ai.view_sql`.
     */
    public function sanitizeSqlError(string $message): string
    {
        $scrubbed = $this->scrubString($message);
        $cleaned = $this->stripSqlPatterns($scrubbed);
        $cleaned = trim($cleaned, " \t\n\r\0\x0B:-");

        if ($cleaned === '') {
            return 'Database query failed due to an execution error.';
        }

        return $cleaned;
    }

    private function stripSqlPatterns(string $text, bool &$matched = false): string
    {
        $matched = false;
        $patterns = [
            '/\s*\(?(?:Connection:\s*[^,)]+,\s*)?\bSQL:\s*[\s\S]*$/i',
            '/\bSQLSTATE\[[^\]]+\][\s\S]*$/i',
            '/\b(?:no such table|no such column):\s*[A-Za-z0-9_.\-`\'"]+[\s\S]*$/i',
            '/\b(?:Base table or view not found|Unknown column|Table|Column|Relation)\b[\s\S]*?[\'"`][A-Za-z0-9_.\-]+[\'"`][\s\S]*$/i',
            '/\bSELECT\s+(?:DISTINCT\s+)?(?:[\w*`",.\(\)\s]+?)\s+\bFROM\b[\s\S]*$/i',
            '/\bINSERT\s+INTO\b[\s\S]*$/i',
            '/\bUPDATE\s+[A-Za-z0-9_`".]+\s+SET\b[\s\S]*$/i',
            '/\bDELETE\s+FROM\b[\s\S]*$/i',
            '/\b(?:WITH\s+[A-Za-z0-9_]+\s+AS\s*\(|SHOW\s+(?:TABLES|COLUMNS|DATABASES)|DESCRIBE\s+[A-Za-z0-9_`".]+|EXPLAIN\s+SELECT)\b[\s\S]*$/i',
        ];

        $cleaned = $text;
        foreach ($patterns as $regex) {
            $count = 0;
            $next = preg_replace($regex, '', $cleaned, -1, $count);
            if ($next !== null) {
                $cleaned = $next;
            }
            if ($count > 0) {
                $matched = true;
            }
        }

        return trim((string) (preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned));
    }

    public function isSensitiveKey(string $key): bool
    {
        $trimmed = trim($key);
        if ($trimmed === '') {
            return false;
        }

        $normalized = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $trimmed);
        $normalized = (string) preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $normalized);

        return (bool) preg_match(self::SENSITIVE_KEY_PATTERN, $normalized);
    }
}
