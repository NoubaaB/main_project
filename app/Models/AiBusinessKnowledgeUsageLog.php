<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiBusinessKnowledgeUsageLog extends Model
{
    use HasFactory;

    public const CHANNEL_AI_TOOL = 'ai_tool';
    public const CHANNEL_UI_PREVIEW = 'ui_preview';
    public const CHANNEL_UI_TEST = 'ui_test';

    public const CHANNELS = [
        self::CHANNEL_AI_TOOL,
        self::CHANNEL_UI_PREVIEW,
        self::CHANNEL_UI_TEST,
    ];

    public const ACTION_SEARCH = 'search';
    public const ACTION_CALCULATE = 'calculate';
    public const ACTION_TEST = 'test';

    public const ACTIONS = [
        self::ACTION_SEARCH,
        self::ACTION_CALCULATE,
        self::ACTION_TEST,
    ];

    public const OUTCOME_SUCCESS = 'success';
    public const OUTCOME_DENIED = 'denied';
    public const OUTCOME_VALIDATION_ERROR = 'validation_error';
    public const OUTCOME_CONFLICT = 'conflict';
    public const OUTCOME_NOT_FOUND = 'not_found';
    public const OUTCOME_ZERO_DENOMINATOR = 'zero_denominator';
    public const OUTCOME_ERROR = 'error';

    public const OUTCOMES = [
        self::OUTCOME_SUCCESS,
        self::OUTCOME_DENIED,
        self::OUTCOME_VALIDATION_ERROR,
        self::OUTCOME_CONFLICT,
        self::OUTCOME_NOT_FOUND,
        self::OUTCOME_ZERO_DENOMINATOR,
        self::OUTCOME_ERROR,
    ];

    public $timestamps = false;

    protected $table = 'ai_business_knowledge_usage_logs';

    protected $fillable = [
        'rule_id',
        'rule_version_id',
        'version_number',
        'immutable_hash',
        'user_id',
        'actor_role',
        'channel',
        'action',
        'query_text',
        'period_start',
        'period_end',
        'filters',
        'outcome',
        'denied_reason',
        'result_value',
        'result_unit',
        'agent_run_id',
        'duration_ms',
        'created_at',
    ];

    protected $attributes = [
        'channel' => self::CHANNEL_AI_TOOL,
        'action' => self::ACTION_CALCULATE,
    ];

    protected function casts(): array
    {
        return [
            'rule_id' => 'integer',
            'rule_version_id' => 'integer',
            'version_number' => 'integer',
            'user_id' => 'integer',
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'filters' => 'array',
            'result_value' => 'float',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRule::class, 'rule_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRuleVersion::class, 'rule_version_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
