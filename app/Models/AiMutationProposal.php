<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Staged AI mutation proposal record (Stage 4A/4B lifecycle & immutability guards).
 */
class AiMutationProposal extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_VALIDATED = 'validated';
    public const STATUS_PREVIEWED = 'previewed';
    public const STATUS_AWAITING_CONFIRMATION = 'awaiting_confirmation';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_EXECUTING = 'executing';
    public const STATUS_EXECUTED = 'executed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CONFLICT = 'conflict';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';

    public const RISK_LOW = 'low';
    public const RISK_MEDIUM = 'medium';
    public const RISK_HIGH = 'high';

    private const LOCKED_STATUSES = [
        self::STATUS_AWAITING_CONFIRMATION,
        self::STATUS_CONFIRMED,
        self::STATUS_QUEUED,
        self::STATUS_EXECUTING,
        self::STATUS_EXECUTED,
        self::STATUS_FAILED,
        self::STATUS_CONFLICT,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    private const TERMINAL_STATUSES = [
        self::STATUS_EXECUTED,
        self::STATUS_FAILED,
        self::STATUS_CONFLICT,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    private const IMMUTABLE_LOCKED_FIELDS = [
        'uuid',
        'user_id',
        'agent_run_id',
        'idempotency_key',
        'module_key',
        'action_name',
        'operation_type',
        'domain_service',
        'risk_level',
        'is_bulk',
        'atomicity_mode',
        'duplicate_policy',
        'executable',
        'target_count',
        'target_identifiers',
        'target_versions',
        'normalized_payload',
        'required_permissions',
        'proposal_hash',
        'requires_challenge',
        'challenge_phrase_hash',
        'expires_at',
    ];

    private static bool $allowChallengeRotation = false;

    protected $table = 'ai_mutation_proposals';

    protected $fillable = [
        'uuid',
        'user_id',
        'actor_role',
        'conversation_id',
        'ai_message_id',
        'agent_run_id',
        'module_key',
        'action_name',
        'operation_type',
        'domain_service',
        'risk_level',
        'is_bulk',
        'atomicity_mode',
        'duplicate_policy',
        'status',
        'executable',
        'target_count',
        'target_identifiers',
        'target_versions',
        'normalized_payload',
        'preview_summary',
        'proposal_hash',
        'required_permissions',
        'requires_challenge',
        'challenge_phrase',
        'challenge_phrase_hash',
        'acknowledgment_text',
        'acknowledged_at',
        'idempotency_key',
        'expires_at',
        'validated_at',
        'previewed_at',
        'confirmed_at',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected $hidden = [
        'challenge_phrase_hash',
    ];

    protected $attributes = [
        'risk_level' => self::RISK_MEDIUM,
        'is_bulk' => false,
        'atomicity_mode' => 'all_or_nothing',
        'duplicate_policy' => 'reject',
        'status' => self::STATUS_DRAFT,
        'executable' => false,
        'target_count' => 0,
        'requires_challenge' => false,
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'conversation_id' => 'integer',
            'ai_message_id' => 'integer',
            'is_bulk' => 'boolean',
            'executable' => 'boolean',
            'target_count' => 'integer',
            'target_identifiers' => 'array',
            'target_versions' => 'array',
            'normalized_payload' => 'array',
            'preview_summary' => 'array',
            'required_permissions' => 'array',
            'requires_challenge' => 'boolean',
            'acknowledged_at' => 'datetime',
            'expires_at' => 'datetime',
            'validated_at' => 'datetime',
            'previewed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public static function allowingChallengeRotation(callable $fn): mixed
    {
        $prev = self::$allowChallengeRotation;
        self::$allowChallengeRotation = true;
        try {
            return $fn();
        } finally {
            self::$allowChallengeRotation = $prev;
        }
    }

    protected static function booted(): void
    {
        static::updating(function (self $proposal): void {
            $originalStatus = (string) $proposal->getOriginal('status');
            if (!in_array($originalStatus, self::LOCKED_STATUSES, true)) {
                return;
            }

            foreach (self::IMMUTABLE_LOCKED_FIELDS as $field) {
                if (
                    $field === 'challenge_phrase_hash'
                    && self::$allowChallengeRotation
                    && $originalStatus === self::STATUS_AWAITING_CONFIRMATION
                    && !$proposal->isDirty('status')
                ) {
                    continue;
                }
                if ($proposal->isDirty($field)) {
                    throw new LogicException(
                        "AiMutationProposal field '{$field}' cannot be modified once status is '{$originalStatus}'."
                    );
                }
            }

            if ($proposal->isDirty('status')) {
                $newStatus = (string) $proposal->status;

                if (in_array($originalStatus, self::TERMINAL_STATUSES, true)) {
                    throw new LogicException(
                        "AiMutationProposal status cannot transition out of terminal status '{$originalStatus}'."
                    );
                }

                if ($originalStatus === self::STATUS_CONFIRMED) {
                    if (!$proposal->getOriginal('executable')) {
                        throw new LogicException(
                            "AiMutationProposal status cannot transition out of non-executable '{$originalStatus}'."
                        );
                    }

                    $allowedConfirmedTransitions = [
                        self::STATUS_QUEUED,
                        self::STATUS_EXECUTING,
                        self::STATUS_EXECUTED,
                        self::STATUS_FAILED,
                        self::STATUS_CONFLICT,
                        self::STATUS_EXPIRED,
                    ];
                    if (!in_array($newStatus, $allowedConfirmedTransitions, true)) {
                        throw new LogicException(
                            "AiMutationProposal status cannot transition from '{$originalStatus}' to '{$newStatus}'."
                        );
                    }

                    return;
                }

                $allowedBySource = [
                    self::STATUS_AWAITING_CONFIRMATION => [
                        self::STATUS_CONFIRMED,
                        self::STATUS_EXPIRED,
                        self::STATUS_CANCELLED,
                    ],
                    self::STATUS_QUEUED => [
                        self::STATUS_EXECUTING,
                        self::STATUS_EXECUTED,
                        self::STATUS_FAILED,
                        self::STATUS_CONFLICT,
                        self::STATUS_EXPIRED,
                        self::STATUS_CANCELLED,
                    ],
                    self::STATUS_EXECUTING => (string) $proposal->getOriginal('module_key') === 'data_entry'
                        ? [
                            self::STATUS_EXECUTED,
                            self::STATUS_FAILED,
                            self::STATUS_CONFLICT,
                            self::STATUS_CANCELLED,
                        ]
                        : [
                            self::STATUS_EXECUTED,
                            self::STATUS_FAILED,
                            self::STATUS_CONFLICT,
                        ],
                ];

                $allowedTransitions = $allowedBySource[$originalStatus] ?? [];
                if (!in_array($newStatus, $allowedTransitions, true)) {
                    throw new LogicException(
                        "AiMutationProposal status cannot transition from '{$originalStatus}' to '{$newStatus}'."
                    );
                }
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'ai_message_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AiMutationAuditLog::class, 'proposal_id');
    }

    public function dataEntryBatch(): HasOne
    {
        return $this->hasOne(AiDataEntryBatch::class, 'proposal_id');
    }

    public function dataEntryBatches(): HasMany
    {
        return $this->hasMany(AiDataEntryBatch::class, 'proposal_id');
    }

    public function scopeForUser(Builder $query, int|User $user): Builder
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $query->where('user_id', $userId);
    }

    /**
     * Compute the SHA-256 hash over the canonicalized proposal payload and metadata.
     */
    public function computeCanonicalHash(): string
    {
        $canonical = self::canonicalizeValue([
            'uuid' => (string) $this->uuid,
            'user_id' => (int) $this->user_id,
            'module_key' => (string) $this->module_key,
            'action_name' => (string) $this->action_name,
            'operation_type' => (string) $this->operation_type,
            'domain_service' => (string) $this->domain_service,
            'risk_level' => (string) ($this->risk_level ?? self::RISK_MEDIUM),
            'is_bulk' => (bool) $this->is_bulk,
            'atomicity_mode' => (string) ($this->atomicity_mode ?? 'all_or_nothing'),
            'duplicate_policy' => (string) ($this->duplicate_policy ?? 'reject'),
            'executable' => (bool) $this->executable,
            'requires_challenge' => (bool) $this->requires_challenge,
            'target_count' => (int) $this->target_count,
            'target_identifiers' => $this->target_identifiers,
            'target_versions' => $this->target_versions,
            'normalized_payload' => $this->normalized_payload ?? [],
            'required_permissions' => $this->required_permissions ?? [],
            'expires_at' => $this->formatExpiresAtUtcIso(),
        ]);

        return hash(
            'sha256',
            json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Compute a SHA-256 challenge hash bound to the proposal identity, payload hash, expiry,
     * and actor permission fingerprint.
     */
    public function computeBoundChallengeHash(string $challengePhrase, ?string $permissionFingerprint = null): string
    {
        $canonical = self::canonicalizeValue([
            'phrase' => trim($challengePhrase),
            'uuid' => (string) $this->uuid,
            'proposal_hash' => (string) $this->proposal_hash,
            'user_id' => (int) $this->user_id,
            'module_key' => (string) $this->module_key,
            'action_name' => (string) $this->action_name,
            'operation_type' => (string) $this->operation_type,
            'is_bulk' => (bool) $this->is_bulk,
            'target_count' => (int) $this->target_count,
            'target_identifiers' => $this->target_identifiers ?? [],
            'expires_at' => $this->formatExpiresAtUtcIso(),
            'permission_fingerprint' => $permissionFingerprint !== null ? trim($permissionFingerprint) : null,
        ]);

        return hash(
            'sha256',
            json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Verify stored proposal_hash against recomputed canonical hash.
     */
    public function verifyIntegrity(): bool
    {
        if (!is_string($this->proposal_hash) || $this->proposal_hash === '') {
            return false;
        }

        return hash_equals($this->proposal_hash, $this->computeCanonicalHash());
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Build a client-safe representation of the proposal.
     * Never exposes challenge_phrase_hash.
     *
     * @return array<string, mixed>
     */
    public function toClientPayload(bool $includeChallengeHint = false): array
    {
        $payload = [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'user_id' => $this->user_id,
            'actor_role' => $this->actor_role,
            'conversation_id' => $this->conversation_id,
            'ai_message_id' => $this->ai_message_id,
            'agent_run_id' => $this->agent_run_id,
            'module_key' => $this->module_key,
            'action_name' => $this->action_name,
            'operation_type' => $this->operation_type,
            'domain_service' => $this->domain_service,
            'risk_level' => $this->risk_level,
            'is_bulk' => (bool) $this->is_bulk,
            'atomicity_mode' => $this->atomicity_mode,
            'duplicate_policy' => $this->duplicate_policy,
            'status' => $this->status,
            'executable' => (bool) $this->executable,
            'target_count' => (int) $this->target_count,
            'target_identifiers' => $this->target_identifiers,
            'target_versions' => $this->target_versions,
            'normalized_payload' => $this->normalized_payload,
            'preview_summary' => $this->preview_summary,
            'proposal_hash' => $this->proposal_hash,
            'required_permissions' => $this->required_permissions,
            'requires_challenge' => (bool) $this->requires_challenge,
            'acknowledgment_text' => $this->acknowledgment_text,
            'acknowledged_at' => $this->acknowledged_at?->toIso8601String(),
            'idempotency_key' => $this->idempotency_key,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'is_expired' => $this->isExpired(),
            'validated_at' => $this->validated_at?->toIso8601String(),
            'previewed_at' => $this->previewed_at?->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];

        if ($includeChallengeHint && $this->status === self::STATUS_AWAITING_CONFIRMATION) {
            $payload['challenge_phrase'] = $this->challenge_phrase;
        }

        return $payload;
    }

    private function formatExpiresAtUtcIso(): ?string
    {
        $expiresAt = $this->expires_at;
        if ($expiresAt instanceof DateTimeInterface) {
            return Carbon::instance($expiresAt)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        }

        if ($expiresAt !== null && $expiresAt !== '') {
            return Carbon::parse((string) $expiresAt)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        }

        return null;
    }

    /**
     * Recursively sort associative array keys while preserving list ordering.
     */
    private static function canonicalizeValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalizeValue($item), $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $k => $v) {
            $value[$k] = self::canonicalizeValue($v);
        }

        return $value;
    }
}
