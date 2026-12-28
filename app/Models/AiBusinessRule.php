<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AiBusinessRule extends Model
{
    use HasFactory, SoftDeletes;

    public const CATEGORY_PRODUCTION_YIELD = 'production_yield';
    public const CATEGORY_COSTING = 'costing';
    public const CATEGORY_STOCK = 'stock';
    public const CATEGORY_INVOICING = 'invoicing';
    public const CATEGORY_QUALITY = 'quality';
    public const CATEGORY_GENERAL = 'general';

    public const CATEGORIES = [
        self::CATEGORY_PRODUCTION_YIELD,
        self::CATEGORY_COSTING,
        self::CATEGORY_STOCK,
        self::CATEGORY_INVOICING,
        self::CATEGORY_QUALITY,
        self::CATEGORY_GENERAL,
    ];

    public const SCOPE_COMPANY = 'company';
    public const SCOPE_PRODUCTION = 'production';
    public const SCOPE_CHARGES = 'charges';
    public const SCOPE_WAREHOUSE = 'warehouse';
    public const SCOPE_SHIPPING = 'shipping';

    public const SCOPES = [
        self::SCOPE_COMPANY,
        self::SCOPE_PRODUCTION,
        self::SCOPE_CHARGES,
        self::SCOPE_WAREHOUSE,
        self::SCOPE_SHIPPING,
    ];

    public const TYPE_FORMULA = 'formula';
    public const TYPE_THRESHOLD = 'threshold';
    public const TYPE_CLASSIFICATION = 'classification';

    public const RULE_TYPES = [
        self::TYPE_FORMULA,
        self::TYPE_THRESHOLD,
        self::TYPE_CLASSIFICATION,
    ];

    protected $table = 'ai_business_rules';

    protected $fillable = [
        'code',
        'category',
        'scope',
        'rule_type',
        'active_version_id',
        'latest_version_number',
        'is_archived',
        'archived_by',
        'archived_at',
        'created_by',
        'updated_by',
    ];

    protected $attributes = [
        'scope' => self::SCOPE_COMPANY,
        'rule_type' => self::TYPE_FORMULA,
        'latest_version_number' => 1,
        'is_archived' => false,
    ];

    protected function casts(): array
    {
        return [
            'active_version_id' => 'integer',
            'latest_version_number' => 'integer',
            'is_archived' => 'boolean',
            'archived_by' => 'integer',
            'archived_at' => 'datetime',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    public function scopeNotArchived(Builder $query): Builder
    {
        return $query->where('is_archived', false);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AiBusinessRuleVersion::class, 'rule_id');
    }

    public function activeVersion(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRuleVersion::class, 'active_version_id');
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(AiBusinessRuleAlias::class, 'rule_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(AiBusinessRuleApproval::class, 'rule_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(AiBusinessKnowledgeNote::class, 'linked_rule_id');
    }

    public function usageLogs(): HasMany
    {
        return $this->hasMany(AiBusinessKnowledgeUsageLog::class, 'rule_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function archiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }
}
