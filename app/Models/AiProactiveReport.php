<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stored read-only proactive AI summary report (e.g. daily ERP digest).
 */
class AiProactiveReport extends Model
{
    use HasFactory;

    public const TYPE_DAILY_SUMMARY = 'daily_summary';

    public const EMAIL_DISABLED = 'disabled';
    public const EMAIL_PREPARED = 'prepared';
    public const EMAIL_SENT = 'sent';
    public const EMAIL_FAILED = 'failed';

    public const GENERATED_DETERMINISTIC = 'deterministic';
    public const GENERATED_AI = 'ai';
    public const GENERATED_UNSLOTH = self::GENERATED_AI;

    protected $table = 'ai_proactive_reports';

    protected $fillable = [
        'report_uuid',
        'run_id',
        'report_type',
        'report_date',
        'period_start',
        'period_end',
        'generated_by_user_id',
        'required_permissions',
        'title',
        'summary_markdown',
        'sections',
        'metrics',
        'email_status',
        'email_payload_preview',
        'generated_via',
    ];

    protected $attributes = [
        'email_status' => self::EMAIL_DISABLED,
        'generated_via' => self::GENERATED_DETERMINISTIC,
    ];

    protected function casts(): array
    {
        return [
            'run_id' => 'integer',
            'report_date' => 'date',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'generated_by_user_id' => 'integer',
            'required_permissions' => 'array',
            'sections' => 'array',
            'metrics' => 'array',
            'email_payload_preview' => 'array',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AiProactiveRun::class, 'run_id');
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by_user_id');
    }
}
