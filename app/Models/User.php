<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Role;
use App\Services\Ai\UnslothClient;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    public const DEFAULT_AI_MODEL = 'lmstudio-community/Qwen3.8-27B-GGUF';

    public const ALL_AI_MODELS = [
        'lmstudio-community/Qwen3.8-27B-GGUF',
        'lmstudio-community/Qwen4-35B-A3B-GGUF',
    ];

    public const ALL_AI_MODELS_DETAILS = [
        [
            'id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'key' => 'lmstudio-community/Qwen3.8-27B-GGUF',
            'slug' => 'Qwen3.8-27B-GGUF',
            'name' => 'Qwen3.8 27B',
            'display_name' => 'Qwen3.8 27B',
            'quantization' => 'Q4_K_M',
            'max_context_length' => 262144,
            'tag' => 'AI • Default',
            'type' => 'llm',
            'is_embedding' => false,
            'capabilities_detected' => false,
            'supports_reasoning' => null,
            'reasoning_effort_options' => ['low', 'medium', 'xhigh'],
            'thinking_modes' => ['off', 'low', 'medium', 'xhigh'],
            'default_thinking_mode' => 'medium',
            'supports_vision' => null,
            'supports_tools' => null,
        ],
        [
            'id' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'key' => 'lmstudio-community/Qwen4-35B-A3B-GGUF',
            'slug' => 'Qwen4-35B-A3B-GGUF',
            'name' => 'Qwen4 35B A3B',
            'display_name' => 'Qwen4 35B A3B',
            'quantization' => 'Q4_K_M',
            'max_context_length' => 1048576,
            'tag' => 'AI',
            'type' => 'llm',
            'is_embedding' => false,
            'capabilities_detected' => false,
            'supports_reasoning' => null,
            'reasoning_effort_options' => ['low', 'medium', 'high'],
            'thinking_modes' => ['off', 'low', 'medium', 'high'],
            'default_thinking_mode' => 'medium',
            'supports_vision' => null,
            'supports_tools' => null,
        ],
    ];

    /** Legacy cloud defaults cleaned up gracefully when resolving fallback defaults. */
    private const LEGACY_CLOUD_AI_MODELS = [
        'gemini-4-carbon',
        'gemini-4-argon',
        'gemini-4-neon',
        'gemini-4-hydrogen',
        'gemini-3.5-flash-lite',
        'gemini-3.8-flash',
        'gemini-3.7-flash',
        'gemini-3.1-flash-lite',
        'gemini-flash-lite-latest',
        'gemini-3.1-pro-preview',
        'gemma-4-31b-it',
        'gpt-oss:120b-cloud',
        'qwen3:14b',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'role_id',
        'password',
        'allowed_ai_crud',
        'can_select_ai_model',
        'allowed_ai_models',
        'default_ai_model',
        'is_active',
        'can_recover_password',
        'daily_recovery_limit',
    ];

    /**
     * Default attribute values aligned with schema defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'can_recover_password' => true,
        'daily_recovery_limit' => 10,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'allowed_ai_crud' => 'array',
            'can_select_ai_model' => 'boolean',
            'allowed_ai_models' => 'array',
            'is_active' => 'boolean',
            'can_recover_password' => 'boolean',
            'daily_recovery_limit' => 'integer',
        ];
    }

    protected $appends = [
        'can_select_ai_model_computed',
        'effective_allowed_ai_models',
        'effective_default_ai_model',
        'can_view_ai_thinking',
        'can_view_ai_sql',
    ];

    protected $with = ["role"];

    function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Check if this user is a super admin.
     */
    public function isSuperAdmin(): bool
    {
        return $this->role && $this->role->is_super_admin;
    }

    /**
     * Resolve the user's effective daily password recovery email limit (default 10).
     */
    public function effectiveDailyRecoveryLimit(): int
    {
        return (int) ($this->daily_recovery_limit ?? 10);
    }

    /**
     * Accessor for effective daily password recovery limit.
     */
    public function getEffectiveDailyRecoveryLimitAttribute(): int
    {
        return $this->effectiveDailyRecoveryLimit();
    }

    public static function defaultConfiguredAiModel(): string
    {
        $configured = trim((string) (config('services.unsloth.model') ?: self::DEFAULT_AI_MODEL));

        return $configured !== '' ? $configured : self::DEFAULT_AI_MODEL;
    }

    /**
     * Get all supported non-embedding model IDs (merging cached live AI Engine models without network I/O).
     */
    public static function allModelIds(): array
    {
        $cachedLive = Cache::get('unsloth.known_live_model_ids');
        $liveIds = is_array($cachedLive)
            ? array_values(array_filter($cachedLive, fn ($id) => is_string($id) && trim($id) !== '' && !self::isEmbeddingModelId($id)))
            : [];

        $merged = array_values(array_unique(array_merge(
            $liveIds,
            [self::defaultConfiguredAiModel()],
            self::ALL_AI_MODELS
        )));

        return array_values(array_filter($merged, fn (string $id) => !self::isEmbeddingModelId($id)));
    }

    /**
     * Determine whether a model ID or metadata entry is an embedding / rerank model.
     */
    public static function isEmbeddingModelId(string $id, array $raw = []): bool
    {
        if (!empty($raw['is_embedding'])) {
            return true;
        }

        $type = strtolower(trim((string) ($raw['type'] ?? $raw['model_type'] ?? $raw['modelType'] ?? '')));
        if (in_array($type, ['embedding', 'embeddings', 'rerank', 'reranker'], true)) {
            return true;
        }

        $arch = strtolower(trim((string) ($raw['arch'] ?? $raw['architecture'] ?? '')));
        if ($arch !== '' && preg_match('/(?:bert|nomic|bge|e5|minilm)/i', $arch)) {
            return true;
        }

        return (bool) preg_match('/(?:embedding|embeddings|\bembed\b|nomic|(?:^|[\/_.-])bge[-_]?|(?:^|[\/_.-])e5[-_]?|rerank|minilm)/i', $id);
    }

    /**
     * Resolve a bare model slug or legacy alias (e.g., "qwen4-35b-a3b", "qwen/qwen4-35b-a3b") to its canonical ID.
     */
    public static function resolveAiModelAlias(?string $requestedModel, array $availableIds = []): string
    {
        $clean = trim((string) ($requestedModel ?? ''));
        if ($clean === '') {
            return self::defaultConfiguredAiModel();
        }

        $instanceAliases = Cache::get('unsloth.instance_aliases');
        if (is_array($instanceAliases) && isset($instanceAliases[strtolower($clean)])) {
            return (string) $instanceAliases[strtolower($clean)];
        }

        $cleanAvailable = array_values(array_unique(array_filter(
            array_map(fn ($v) => trim((string) $v), $availableIds),
            fn ($v) => $v !== ''
        )));

        $fallbackIds = array_values(array_unique(array_filter(
            self::allModelIds(),
            fn ($v) => trim((string) $v) !== ''
        )));

        $candidateGroups = !empty($cleanAvailable)
            ? [$cleanAvailable, $fallbackIds]
            : [$fallbackIds];

        $lowerClean = strtolower($clean);
        $slugClean = str_contains($lowerClean, '/')
            ? substr($lowerClean, strrpos($lowerClean, '/') + 1)
            : $lowerClean;
        $normalizedClean = (string) preg_replace('/[\s_]+/', '-', $slugClean);
        $strippedClean = (string) preg_replace('/[-_]+gguf$/', '', $normalizedClean);

        foreach ($candidateGroups as $candidates) {
            if (in_array($clean, $candidates, true)) {
                return $clean;
            }

            foreach ($candidates as $candidate) {
                if (strtolower($candidate) === $lowerClean) {
                    return $candidate;
                }
            }

            foreach ($candidates as $candidate) {
                $lowerCandidate = strtolower($candidate);
                $candidateSlug = str_contains($lowerCandidate, '/')
                    ? substr($lowerCandidate, strrpos($lowerCandidate, '/') + 1)
                    : $lowerCandidate;

                if ($candidateSlug === $slugClean) {
                    return $candidate;
                }
            }

            foreach ($candidates as $candidate) {
                $lowerCandidate = strtolower($candidate);
                $candidateSlug = str_contains($lowerCandidate, '/')
                    ? substr($lowerCandidate, strrpos($lowerCandidate, '/') + 1)
                    : $lowerCandidate;
                $normalizedCandidate = (string) preg_replace('/[\s_]+/', '-', $candidateSlug);

                if ($normalizedClean !== '' && $normalizedCandidate === $normalizedClean) {
                    return $candidate;
                }
            }

            foreach ($candidates as $candidate) {
                $lowerCandidate = strtolower($candidate);
                $candidateSlug = str_contains($lowerCandidate, '/')
                    ? substr($lowerCandidate, strrpos($lowerCandidate, '/') + 1)
                    : $lowerCandidate;
                $normalizedCandidate = (string) preg_replace('/[\s_]+/', '-', $candidateSlug);
                $strippedCandidate = (string) preg_replace('/[-_]+gguf$/', '', $normalizedCandidate);

                if ($strippedClean !== '' && $strippedCandidate === $strippedClean) {
                    return $candidate;
                }
            }
        }

        return $clean;
    }

    /**
     * Normalize AI model assignments and reject embedding models for roles/users.
     *
     * @param array<int, string>|null $allowedModels
     * @param array<int, string> $availableIds
     * @return array{ok: bool, allowed_ai_models?: array<int, string>|null, default_ai_model?: ?string, field?: string, message?: string, error?: string}
     */
    public static function normalizeAiModelAssignments(?array $allowedModels, ?string $defaultModel, array $availableIds = []): array
    {
        $candidates = !empty($availableIds) ? $availableIds : self::allModelIds();
        $cleanDefault = null;
        if ($defaultModel !== null && trim($defaultModel) !== '') {
            $resolvedDefault = self::resolveAiModelAlias($defaultModel, $candidates);
            if (self::isEmbeddingModelId($defaultModel) || self::isEmbeddingModelId($resolvedDefault)) {
                return [
                    'ok' => false,
                    'field' => 'default_ai_model',
                    'message' => "Embedding model '{$defaultModel}' cannot be assigned as an AI chat model.",
                    'error' => "Embedding model '{$defaultModel}' cannot be assigned.",
                ];
            }
            $cleanDefault = $resolvedDefault;
        }

        $cleanAllowed = null;
        if ($allowedModels !== null) {
            $cleanAllowed = [];
            foreach ($allowedModels as $rawId) {
                $trimmed = trim((string) $rawId);
                if ($trimmed === '') {
                    continue;
                }
                $resolvedId = self::resolveAiModelAlias($trimmed, $candidates);
                if (self::isEmbeddingModelId($trimmed) || self::isEmbeddingModelId($resolvedId)) {
                    return [
                        'ok' => false,
                        'field' => 'allowed_ai_models',
                        'message' => "Embedding model '{$trimmed}' cannot be assigned as an allowed AI chat model.",
                        'error' => "Embedding model '{$trimmed}' cannot be assigned.",
                    ];
                }
                $cleanAllowed[] = $resolvedId;
            }
            $cleanAllowed = array_values(array_unique($cleanAllowed));
        }

        return [
            'ok' => true,
            'allowed_ai_models' => $cleanAllowed,
            'default_ai_model' => $cleanDefault,
        ];
    }

    /**
     * Return static non-embedding AI model catalog for User/Role management fallback.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function allAiModelsCatalog(): array
    {
        $byId = [];
        foreach (self::ALL_AI_MODELS_DETAILS as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '' || !empty($item['is_embedding']) || self::isEmbeddingModelId($id, $item)) {
                continue;
            }
            if (!isset($byId[$id])) {
                $slug = (string) ($item['slug'] ?? (str_contains($id, '/') ? substr($id, strrpos($id, '/') + 1) : $id));
                $thinkingModes = is_array($item['thinking_modes'] ?? null) && !empty($item['thinking_modes'])
                    ? array_values($item['thinking_modes'])
                    : ['off'];
                $effortOpts = is_array($item['reasoning_effort_options'] ?? null)
                    ? array_values($item['reasoning_effort_options'])
                    : [];
                $defaultThinking = is_string($item['default_thinking_mode'] ?? null) && in_array($item['default_thinking_mode'], $thinkingModes, true)
                    ? $item['default_thinking_mode']
                    : $thinkingModes[0];
                $byId[$id] = array_merge([
                    'key' => $id,
                    'slug' => $slug,
                    'display_name' => $item['name'] ?? $slug,
                    'type' => 'llm',
                    'is_loaded' => false,
                    'state' => 'not-loaded',
                    'is_embedding' => false,
                ], $item, [
                    'thinking_modes' => $thinkingModes,
                    'default_thinking_mode' => $defaultThinking,
                    'reasoning_effort_options' => $effortOpts,
                    'thinking_mode_options' => UnslothClient::buildThinkingModeOptions($thinkingModes, $defaultThinking, $effortOpts),
                ]);
            }
        }

        return array_values($byId);
    }

    /**
     * Sync live non-embedding AI Engine models for User & Role Management, falling back cleanly when offline.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function allAiModelsWithLiveUnsloth(?UnslothClient $client = null, bool $refresh = false): array
    {
        try {
            $client = $client ?? app(UnslothClient::class);
            $live = $client->listLlmModels($refresh);
        } catch (\Throwable) {
            $live = [];
        }

        $clean = [];
        $seen = [];
        foreach ($live as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = trim((string) ($item['id'] ?? $item['key'] ?? ''));
            if ($id === '' || isset($seen[$id]) || self::isEmbeddingModelId($id, $item)) {
                continue;
            }
            $seen[$id] = true;
            $slug = (string) ($item['slug'] ?? (str_contains($id, '/') ? substr($id, strrpos($id, '/') + 1) : $id));
            $displayName = (string) ($item['display_name'] ?? $item['name'] ?? $slug);
            $isLoaded = !empty($item['is_loaded']);
            $rawTag = trim((string) ($item['tag'] ?? ''));
            $safeTag = ($rawTag === '' || preg_match('/unsloth|lm[\s_-]*studio/i', $rawTag))
                ? ($isLoaded ? UnslothClient::TAG_LOADED : UnslothClient::TAG_AVAILABLE)
                : $rawTag;
            $thinkingModes = is_array($item['thinking_modes'] ?? null) && !empty($item['thinking_modes'])
                ? array_values($item['thinking_modes'])
                : ['off'];
            $effortOpts = is_array($item['reasoning_effort_options'] ?? null)
                ? array_values($item['reasoning_effort_options'])
                : [];
            $defaultThinking = is_string($item['default_thinking_mode'] ?? null) && in_array($item['default_thinking_mode'], $thinkingModes, true)
                ? $item['default_thinking_mode']
                : $thinkingModes[0];
            $thinkingModeOptions = is_array($item['thinking_mode_options'] ?? null) && !empty($item['thinking_mode_options'])
                ? array_values($item['thinking_mode_options'])
                : UnslothClient::buildThinkingModeOptions($thinkingModes, $defaultThinking, $effortOpts);

            $clean[] = array_merge($item, [
                'id' => $id,
                'key' => $id,
                'slug' => $slug,
                'name' => $displayName,
                'display_name' => $displayName,
                'is_loaded' => $isLoaded,
                'state' => $isLoaded ? 'loaded' : 'not-loaded',
                'tag' => $safeTag,
                'thinking_modes' => $thinkingModes,
                'default_thinking_mode' => $defaultThinking,
                'reasoning_effort_options' => $effortOpts,
                'thinking_mode_options' => $thinkingModeOptions,
                'is_embedding' => false,
            ]);
        }

        if (!empty($clean)) {
            Cache::put(
                'unsloth.known_live_model_ids',
                array_values(array_column($clean, 'id')),
                300
            );
            return $clean;
        }

        return self::allAiModelsCatalog();
    }

    /**
     * Check if this user has a specific permission.
     */
    public function hasPermission(string $key): bool
    {
        if (Role::isExplicitOptInPermission($key)) {
            return ($this->is_active !== false) && $this->role && $this->role->hasPermission($key);
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->role && $this->role->hasPermission($key);
    }

    /**
     * Strictly check an explicit opt-in AI mutation permission without super-admin bypass.
     */
    public function hasExplicitMutationPermission(string $key): bool
    {
        return Role::isExplicitOptInPermission($key)
            && ($this->is_active !== false)
            && $this->role
            && $this->role->hasPermission($key);
    }

    /**
     * Determine if this user is allowed to select an AI model.
     * Super Admin is ALWAYS allowed by default.
     */
    public function canSelectAIModel(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($this->can_select_ai_model !== null) {
            return (bool) $this->can_select_ai_model;
        }

        return $this->hasPermission('ai.select_model');
    }

    /**
     * Accessor for computed permission to select AI model.
     */
    public function getCanSelectAiModelComputedAttribute(): bool
    {
        return $this->canSelectAIModel();
    }

    /**
     * Determine if this user's role permits viewing the AI Thinking Accordion / reasoning tokens.
     */
    public function canViewAIThinking(): bool
    {
        return $this->isSuperAdmin() || $this->hasPermission('ai.view_thinking');
    }

    /**
     * Determine if this user's role permits viewing the AI SQL Query Box / raw SQL details.
     */
    public function canViewAISql(): bool
    {
        return $this->isSuperAdmin() || $this->hasPermission('ai.view_sql');
    }

    /**
     * Accessor for serialized AI Thinking Accordion visibility permission.
     */
    public function getCanViewAiThinkingAttribute(): bool
    {
        return $this->canViewAIThinking();
    }

    /**
     * Accessor for serialized AI SQL Box visibility permission.
     */
    public function getCanViewAiSqlAttribute(): bool
    {
        return $this->canViewAISql();
    }

    /**
     * Get the list of AI model IDs this user is authorized to use.
     * Super Admin ALWAYS has all models by default.
     */
    public function getAllowedAIModels(): array
    {
        if ($this->isSuperAdmin()) {
            return self::allModelIds();
        }

        // If user has a specific allowed list configured
        if (!empty($this->allowed_ai_models) && is_array($this->allowed_ai_models)) {
            return array_values($this->allowed_ai_models);
        }

        // If role has a specific allowed list configured
        if ($this->role && !empty($this->role->allowed_ai_models) && is_array($this->role->allowed_ai_models)) {
            return array_values($this->role->allowed_ai_models);
        }

        // If user cannot select models, restrict strictly to their default model
        if (!$this->canSelectAIModel()) {
            return [$this->getDefaultAIModel()];
        }

        // By default if allowed to select models and no restriction specified, all models
        return self::allModelIds();
    }

    /**
     * Accessor for effective allowed AI models.
     */
    public function getEffectiveAllowedAiModelsAttribute(): array
    {
        return $this->getAllowedAIModels();
    }

    /**
     * Get the default AI model assigned to this user.
     */
    public function getDefaultAIModel(): string
    {
        $userModel = trim((string) ($this->default_ai_model ?? ''));
        if ($userModel !== '' && !in_array($userModel, self::LEGACY_CLOUD_AI_MODELS, true) && !self::isEmbeddingModelId($userModel)) {
            return self::resolveAiModelAlias($userModel);
        }

        $roleModel = $this->role ? trim((string) ($this->role->default_ai_model ?? '')) : '';
        if ($roleModel !== '' && !in_array($roleModel, self::LEGACY_CLOUD_AI_MODELS, true) && !self::isEmbeddingModelId($roleModel)) {
            return self::resolveAiModelAlias($roleModel);
        }

        return self::defaultConfiguredAiModel();
    }

    /**
     * Accessor for effective default AI model.
     */
    public function getEffectiveDefaultAiModelAttribute(): string
    {
        return $this->getDefaultAIModel();
    }

    /**
     * Check if a given model is allowed for this user (embedding models are never permitted).
     */
    public function isModelAllowed(string $modelId): bool
    {
        $clean = trim($modelId);
        if ($clean === '' || self::isEmbeddingModelId($clean)) {
            return false;
        }

        $resolved = self::resolveAiModelAlias($clean);
        if (self::isEmbeddingModelId($resolved)) {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        if (!$this->canSelectAIModel()) {
            $userDefault = $this->getDefaultAIModel();
            $resolvedDefault = self::resolveAiModelAlias($userDefault);
            return $clean === $userDefault || $resolved === $resolvedDefault;
        }

        $hasExplicitUserList = !empty($this->allowed_ai_models) && is_array($this->allowed_ai_models);
        $hasExplicitRoleList = $this->role && !empty($this->role->allowed_ai_models) && is_array($this->role->allowed_ai_models);
        if (!$hasExplicitUserList && !$hasExplicitRoleList) {
            return true;
        }

        $allowed = $this->getAllowedAIModels();
        if (empty($allowed) || in_array($clean, $allowed, true) || in_array($resolved, $allowed, true)) {
            return true;
        }

        $slug = str_contains($resolved, '/') ? substr($resolved, strrpos($resolved, '/') + 1) : $resolved;
        foreach ($allowed as $entry) {
            $entryStr = trim((string) $entry);
            if ($entryStr === '') {
                continue;
            }
            $entryResolved = self::resolveAiModelAlias($entryStr);
            $entrySlug = str_contains($entryStr, '/') ? substr($entryStr, strrpos($entryStr, '/') + 1) : $entryStr;
            if (strcasecmp($entryResolved, $resolved) === 0 || strcasecmp($entrySlug, $slug) === 0) {
                return true;
            }
        }

        return false;
    }
}
