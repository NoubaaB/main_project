<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AiBusinessKnowledgeNote extends Model
{
    use HasFactory, SoftDeletes;

    public const CATEGORY_PROCEDURE = 'procedure';
    public const CATEGORY_TERMINOLOGY = 'terminology';
    public const CATEGORY_POLICY = 'policy';
    public const CATEGORY_FAQ = 'faq';

    public const CATEGORIES = [
        self::CATEGORY_PROCEDURE,
        self::CATEGORY_TERMINOLOGY,
        self::CATEGORY_POLICY,
        self::CATEGORY_FAQ,
    ];

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_REJECTED,
        self::STATUS_ARCHIVED,
    ];

    protected $table = 'ai_business_knowledge_notes';

    protected $fillable = [
        'code',
        'category',
        'status',
        'title_fr',
        'title_en',
        'title_es',
        'title_ar',
        'content_fr',
        'content_en',
        'content_es',
        'content_ar',
        'keywords',
        'linked_rule_id',
        'created_by',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'archived_by',
        'archived_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
    ];

    protected function casts(): array
    {
        return [
            'keywords' => 'array',
            'linked_rule_id' => 'integer',
            'created_by' => 'integer',
            'submitted_by' => 'integer',
            'submitted_at' => 'datetime',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
            'rejected_by' => 'integer',
            'rejected_at' => 'datetime',
            'archived_by' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->whereNotNull('approved_at');
    }

    public function linkedRule(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRule::class, 'linked_rule_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function archiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }
}
