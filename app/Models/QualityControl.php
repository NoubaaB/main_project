<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class QualityControl extends Model
{
    use HasFactory, SoftDeletes;

    public const GRADE_EXTRA = 'extra';
    public const GRADE_A = 'a';
    public const GRADE_B = 'b';
    public const GRADE_NON_ADMIS = 'non_admis';

    public const GRADE_SCORES = [
        'extra' => 3,
        'a' => 2,
        'b' => 1,
        'non_admis' => 0,
    ];

    public const CRITERIA = [
        'skin_grade', 'eye_grade', 'gills_grade', 'abdomen_grade',
        'backbone_grade', 'organs_grade', 'texture_grade', 'odor_grade',
    ];

    protected $fillable = [
        'reference_code',
        'source_type',
        'production_id',
        'charge_id',
        'shipping_id',
        'quality_template_id',
        'lot_id',
        'species',
        'quantity_kg',
        'catch_date',
        'storage_type',
        'inspection_type',
        'inspector_name',
        'inspection_date',
        'temperature',
        'skin_grade',
        'eye_grade',
        'gills_grade',
        'abdomen_grade',
        'backbone_grade',
        'organs_grade',
        'texture_grade',
        'odor_grade',
        'overall_grade',
        'decision',
        'conformity_status',
        'conformity_score',
        'evaluated_params_count',
        'failed_params_count',
        'warning_params_count',
        'critical_failed',
        'evaluation_summary',
        'notes',
        'corrective_action',
        'reinspection_required',
        'approved_by',
        'approval_status',
        'approved_at',
        'created_by',
    ];

    protected $casts = [
        'inspection_date' => 'date',
        'catch_date' => 'date',
        'temperature' => 'decimal:2',
        'quantity_kg' => 'decimal:2',
        'conformity_score' => 'float',
        'evaluated_params_count' => 'integer',
        'failed_params_count' => 'integer',
        'warning_params_count' => 'integer',
        'critical_failed' => 'boolean',
        'evaluation_summary' => 'array',
        'reinspection_required' => 'boolean',
        'approved_at' => 'datetime',
    ];

    public function production()
    {
        return $this->belongsTo(Production::class);
    }

    public function charge()
    {
        return $this->belongsTo(Charge::class);
    }

    public function shipping()
    {
        return $this->belongsTo(Shipping::class);
    }

    public function template()
    {
        return $this->belongsTo(QualityTemplate::class, 'quality_template_id')->withTrashed();
    }

    public function items()
    {
        return $this->hasMany(QualityControlItem::class, 'quality_control_id')
            ->orderBy('display_order')
            ->orderBy('id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Generate a unique sequential reference code like QC-2026-0001.
     */
    public static function generateReferenceCode(?string $date = null, ?string $prefixOverride = null): string
    {
        $prefix = trim((string) ($prefixOverride ?: (QualitySetting::current()->reference_prefix ?? 'QC')));
        $prefix = preg_replace('/[^A-Za-z0-9\-_]/', '', $prefix) ?: 'QC';
        $year = $date ? substr($date, 0, 4) : now()->format('Y');
        if (!preg_match('/^\d{4}$/', $year)) {
            $year = now()->format('Y');
        }

        $base = "{$prefix}-{$year}-";
        $existing = static::withTrashed()
            ->where('reference_code', 'like', $base . '%')
            ->pluck('reference_code');

        $maxSeq = 0;
        foreach ($existing as $code) {
            if (is_string($code) && str_starts_with($code, $base)) {
                $tail = substr($code, strlen($base));
                if (ctype_digit($tail)) {
                    $maxSeq = max($maxSeq, (int) $tail);
                }
            }
        }

        $candidateSeq = $maxSeq + 1;
        do {
            $candidate = $base . str_pad((string) $candidateSeq, 4, '0', STR_PAD_LEFT);
            $exists = static::withTrashed()->where('reference_code', $candidate)->exists();
            $candidateSeq++;
        } while ($exists);

        return $candidate;
    }

    /**
     * Compute overall grade and decision from the 8 EU 103/76 criteria.
     * Rule: overall = MIN score of all filled criteria.
     * If any criterion = NON_ADMIS -> rejected.
     */
    public function computeGrade(): array
    {
        $grades = [];
        foreach (self::CRITERIA as $criterion) {
            $val = $this->{$criterion};
            if ($val !== null) {
                $grades[] = self::GRADE_SCORES[$val] ?? null;
            }
        }

        $grades = array_values(array_filter($grades, fn ($g) => $g !== null));

        if (empty($grades)) {
            return ['overall_grade' => null, 'decision' => null];
        }

        $minScore = min($grades);

        $overallGrade = match ($minScore) {
            3 => self::GRADE_EXTRA,
            2 => self::GRADE_A,
            1 => self::GRADE_B,
            0 => self::GRADE_NON_ADMIS,
            default => null,
        };

        $decision = match ($overallGrade) {
            self::GRADE_EXTRA => 'accepted_premium',
            self::GRADE_A => 'accepted',
            self::GRADE_B => 'accepted_restricted',
            self::GRADE_NON_ADMIS => 'rejected',
            default => null,
        };

        return ['overall_grade' => $overallGrade, 'decision' => $decision];
    }
}
