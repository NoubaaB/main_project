<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiBusinessRuleTest extends Model
{
    use HasFactory;

    public const EXPECTED_STATUS_OK = 'ok';
    public const EXPECTED_STATUS_CANNOT_CALCULATE = 'cannot_calculate';
    public const EXPECTED_STATUS_NULL = 'null';

    public const EXPECTED_STATUSES = [
        self::EXPECTED_STATUS_OK,
        self::EXPECTED_STATUS_CANNOT_CALCULATE,
        self::EXPECTED_STATUS_NULL,
    ];

    protected $table = 'ai_business_rule_tests';

    protected $fillable = [
        'rule_version_id',
        'name',
        'description',
        'mock_inputs',
        'expected_status',
        'expected_value',
        'tolerance',
        'last_run_passed',
        'last_run_actual',
        'last_run_status',
        'last_run_at',
        'created_by',
    ];

    protected $attributes = [
        'expected_status' => self::EXPECTED_STATUS_OK,
        'tolerance' => 0.000100,
    ];

    protected function casts(): array
    {
        return [
            'rule_version_id' => 'integer',
            'mock_inputs' => 'array',
            'expected_value' => 'float',
            'tolerance' => 'float',
            'last_run_passed' => 'boolean',
            'last_run_actual' => 'float',
            'last_run_at' => 'datetime',
            'created_by' => 'integer',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(AiBusinessRuleVersion::class, 'rule_version_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
