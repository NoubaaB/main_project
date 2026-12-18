<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

/**
 * Per-user notification preferences for AI proactive & change-intelligence alerts.
 */
class AiUserAlertPreference extends Model
{
    use HasFactory;

    public const SEVERITY_INFO = 'info';
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_CRITICAL = 'critical';

    /**
     * Severity rank map supporting both Stage 6 severities and legacy proactive severities.
     *
     * @var array<string, int>
     */
    private const SEVERITY_RANKS = [
        'info' => 1,
        'low' => 1,
        'warning' => 2,
        'medium' => 2,
        'high' => 3,
        'critical' => 4,
    ];

    protected $table = 'ai_user_alert_preferences';

    protected $fillable = [
        'user_id',
        'in_app_enabled',
        'push_enabled',
        'min_push_severity',
        'quiet_hours_enabled',
        'quiet_hours_start',
        'quiet_hours_end',
        'quiet_hours_timezone',
        'muted_modules',
        'muted_tables',
    ];

    protected $attributes = [
        'in_app_enabled' => true,
        'push_enabled' => true,
        'min_push_severity' => self::SEVERITY_WARNING,
        'quiet_hours_enabled' => false,
        'quiet_hours_timezone' => 'Africa/Casablanca',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'in_app_enabled' => 'boolean',
            'push_enabled' => 'boolean',
            'quiet_hours_enabled' => 'boolean',
            'muted_modules' => 'array',
            'muted_tables' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Build an unsaved preference model with safe default settings for a user.
     */
    public static function defaultsForUser(int $userId): self
    {
        $configuredSeverity = strtolower(trim((string) config('ai_proactive.web_push.min_severity', self::SEVERITY_WARNING)));
        if (!isset(self::SEVERITY_RANKS[$configuredSeverity])) {
            $configuredSeverity = self::SEVERITY_WARNING;
        }

        return new self([
            'user_id' => $userId,
            'in_app_enabled' => true,
            'push_enabled' => true,
            'min_push_severity' => $configuredSeverity,
            'quiet_hours_enabled' => false,
            'quiet_hours_start' => null,
            'quiet_hours_end' => null,
            'quiet_hours_timezone' => 'Africa/Casablanca',
            'muted_modules' => [],
            'muted_tables' => [],
        ]);
    }

    /**
     * Determine whether an alert severity meets the user's minimum Web Push severity threshold.
     */
    public function isSeverityAllowedForPush(string $severity): bool
    {
        $incomingRank = self::severityRank($severity);
        if ($incomingRank === null) {
            return false;
        }

        $minRank = self::severityRank((string) ($this->min_push_severity ?: self::SEVERITY_WARNING))
            ?? self::SEVERITY_RANKS[self::SEVERITY_WARNING];

        return $incomingRank >= $minRank;
    }

    /**
     * Determine whether the given ERP module is muted by the user.
     */
    public function isModuleMuted(string $module): bool
    {
        return $this->isValueInList($module, $this->muted_modules);
    }

    /**
     * Determine whether the given table is muted by the user.
     */
    public function isTableMuted(string $table): bool
    {
        return $this->isValueInList($table, $this->muted_tables);
    }

    /**
     * Determine whether the given timestamp (default: now) falls inside the user's quiet hours.
     */
    public function isInQuietHours(?CarbonInterface $now = null): bool
    {
        if (!$this->quiet_hours_enabled) {
            return false;
        }

        $startMinutes = self::parseTimeToMinutes($this->quiet_hours_start);
        $endMinutes = self::parseTimeToMinutes($this->quiet_hours_end);

        if ($startMinutes === null || $endMinutes === null || $startMinutes === $endMinutes) {
            return false;
        }

        $tz = trim((string) ($this->quiet_hours_timezone ?: 'Africa/Casablanca'));
        $instant = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now();

        try {
            $localNow = $instant->setTimezone($tz);
        } catch (Throwable) {
            $localNow = $instant->setTimezone('Africa/Casablanca');
        }

        $currentMinutes = ($localNow->hour * 60) + $localNow->minute;

        if ($startMinutes < $endMinutes) {
            return $currentMinutes >= $startMinutes && $currentMinutes < $endMinutes;
        }

        // Overnight window (e.g. 22:00 -> 07:00)
        return $currentMinutes >= $startMinutes || $currentMinutes < $endMinutes;
    }

    private static function severityRank(string $severity): ?int
    {
        $normalized = strtolower(trim($severity));

        return self::SEVERITY_RANKS[$normalized] ?? null;
    }

    private static function parseTimeToMinutes(?string $hhmm): ?int
    {
        if (!is_string($hhmm)) {
            return null;
        }

        $trimmed = trim($hhmm);
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $trimmed, $matches)) {
            return null;
        }

        return ((int) $matches[1] * 60) + (int) $matches[2];
    }

    /**
     * @param mixed $list
     */
    private function isValueInList(string $needle, mixed $list): bool
    {
        $normalizedNeedle = strtolower(trim($needle));
        if ($normalizedNeedle === '' || !is_array($list) || $list === []) {
            return false;
        }

        foreach ($list as $entry) {
            if (strtolower(trim((string) $entry)) === $normalizedNeedle) {
                return true;
            }
        }

        return false;
    }
}
