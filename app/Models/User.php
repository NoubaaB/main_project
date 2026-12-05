<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Role;
use App\Models\Daily;
use App\Services\LMStudioService;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    public const ALL_AI_MODELS = [
        'qwen/qwen4-35b-a3b',
        'qwen/qwen3.8-27b',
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

    public const ALL_AI_MODELS_DETAILS = [
        ['id' => 'qwen/qwen4-35b-a3b', 'slug' => 'qwen4-35b-a3b', 'name' => 'Qwen4 35B A3B', 'tag' => 'LLM', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'qwen/qwen3.8-27b', 'slug' => 'qwen3.8-27b', 'name' => 'Qwen 3.8 27B', 'tag' => 'LLM', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-4-carbon', 'name' => 'Gemini 4 Carbon', 'tag' => 'Carbon Core', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-4-argon', 'name' => 'Gemini 4 Argon', 'tag' => 'Ultra Fast', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-4-neon', 'name' => 'Gemini 4 Neon', 'tag' => 'Visual Analytics', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-4-hydrogen', 'name' => 'Gemini 4 Hydrogen', 'tag' => 'Deep Reasoning', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-3.5-flash-lite', 'name' => 'Gemini 3.5 Flash-Lite', 'tag' => 'Recommended', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-3.8-flash', 'name' => 'Gemini 3.8 Flash', 'tag' => 'High Performance', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-3.7-flash', 'name' => 'Gemini 3.7 Flash', 'tag' => 'Hybrid Thinking', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-3.1-flash-lite', 'name' => 'Gemini 3.1 Flash-Lite', 'tag' => 'Low Latency', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-flash-lite-latest', 'name' => 'Gemini Flash-Lite Latest', 'tag' => 'Stable', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemini-3.1-pro-preview', 'name' => 'Gemini 3.1 Pro', 'tag' => 'Complex Logic', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gemma-4-31b-it', 'name' => 'Gemma 4 31B IT', 'tag' => 'Open Weights', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'gpt-oss:120b-cloud', 'name' => 'GPT-OSS 120B Cloud', 'tag' => 'Deep Reasoning', 'type' => 'llm', 'is_embedding' => false],
        ['id' => 'qwen3:14b', 'name' => 'Qwen 3 14B', 'tag' => 'Local', 'type' => 'llm', 'is_embedding' => false],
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
     * Get all supported model IDs.
     */
    public static function allModelIds(): array
    {
        return self::ALL_AI_MODELS;
    }

    /**
     * Merge static AI model catalog with live non-embedding LM Studio LLMs/VLMs cleanly.
     * Safely degrades to static catalog entries when LM Studio is offline.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function allAiModelsWithLiveLmStudio(?LMStudioService $lm = null): array
    {
        $byId = [];
        $lmHelper = null;
        try {
            $lmHelper = $lm ?? app(LMStudioService::class);
        } catch (\Throwable) {
            $lmHelper = null;
        }

        $liveItems = [];
        if ($lmHelper !== null) {
            try {
                $discovery = $lmHelper->listModels(false);
                $liveItems = is_array($discovery['models'] ?? null) ? $discovery['models'] : [];
            } catch (\Throwable) {
                $liveItems = [];
            }
        }

        foreach ($liveItems as $m) {
            if (!is_array($m)) {
                continue;
            }
            $id = trim((string) ($m['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            if (!empty($m['is_embedding']) || ($lmHelper !== null && $lmHelper->isEmbeddingModel($id, $m))) {
                continue;
            }
            $slug = (string) ($m['slug'] ?? (str_contains($id, '/') ? substr($id, strrpos($id, '/') + 1) : $id));
            $isLoaded = (bool) ($m['is_loaded'] ?? false);
            $byId[$id] = [
                'id' => $id,
                'slug' => $slug,
                'name' => (string) ($m['name'] ?? $slug),
                'tag' => $isLoaded ? 'LLM • Loaded' : 'LLM',
                'type' => (string) ($m['type'] ?? 'llm'),
                'state' => (string) ($m['state'] ?? ($isLoaded ? 'loaded' : 'not-loaded')),
                'is_loaded' => $isLoaded,
                'is_default' => (bool) ($m['is_default'] ?? false),
                'is_embedding' => false,
                'context_length' => $m['context_length'] ?? null,
                'quantization' => $m['quantization'] ?? null,
            ];
        }

        foreach (self::ALL_AI_MODELS_DETAILS as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '') {
                continue;
            }
            if (!empty($item['is_embedding']) || ($lmHelper !== null && $lmHelper->isEmbeddingModel($id, $item))) {
                continue;
            }
            if (!isset($byId[$id])) {
                $slug = (string) ($item['slug'] ?? (str_contains($id, '/') ? substr($id, strrpos($id, '/') + 1) : $id));
                $byId[$id] = array_merge([
                    'slug' => $slug,
                    'type' => 'llm',
                    'is_embedding' => false,
                ], $item);
            }
        }

        return array_values($byId);
    }

    /**
     * Check if this user has a specific permission.
     */
    public function hasPermission(string $key): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->role && $this->role->hasPermission($key);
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
        if (!empty($this->default_ai_model)) {
            return $this->default_ai_model;
        }

        if ($this->role && !empty($this->role->default_ai_model)) {
            return $this->role->default_ai_model;
        }

        $configured = (string) (config('services.lmstudio.model') ?? 'qwen/qwen4-35b-a3b');
        return trim($configured) !== '' ? trim($configured) : 'qwen/qwen4-35b-a3b';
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
        if ($clean === '') {
            return false;
        }

        $lm = null;
        $resolved = $clean;
        try {
            $lm = app(LMStudioService::class);
            if ($lm->isEmbeddingModel($clean)) {
                return false;
            }
            $resolved = $lm->resolveModelIdAlias($clean);
            if ($lm->isEmbeddingModel($resolved)) {
                return false;
            }
        } catch (\Throwable) {
            // Fall through using raw string check
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        if (!$this->canSelectAIModel()) {
            $userDefault = $this->getDefaultAIModel();
            $resolvedDefault = $lm ? $lm->resolveModelIdAlias($userDefault) : $userDefault;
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
            $entrySlug = str_contains($entryStr, '/') ? substr($entryStr, strrpos($entryStr, '/') + 1) : $entryStr;
            if ($entryStr !== '' && strcasecmp($entrySlug, $slug) === 0) {
                return true;
            }
        }

        return false;
    }
}
