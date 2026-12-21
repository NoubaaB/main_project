<?php

namespace App\Services\Ai\DataEntry\Adapters;

use App\Models\AiDataEntryBatch;
use App\Models\Corporal;
use App\Models\FortnightActivity;
use App\Models\Section;
use App\Models\Workforce;
use App\Models\WorkforceFortnightPayment;
use App\Services\Ai\DataEntry\DataEntryAdapterInterface;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Domain-aware Data Entry adapter for `fortnight_activities`.
 *
 * Enforces every invariant from FortnightActivityController:
 * - Valid active workforce (resolved by ID, matricule, CNI, or unambiguous full_name)
 * - Valid date (Y-m-d) and Q1/Q2 period consistency (days 1-15 = Q1, 16-end = Q2)
 * - Strict XOR assignment: EITHER section_id OR corporal_id, never both and never neither
 * - Non-negative numeric price (defaults from section/corporal/workforce daily_price when omitted)
 * - Paid fortnight lock check against workforce_fortnight_payments (is_paid = true)
 * - Duplicate key (workforce_id, date, fortnight_period)
 * - SoftDelete & before-snapshot compensation (zero hard deletes)
 */
class FortnightActivityDataEntryAdapter implements DataEntryAdapterInterface
{
    public function tableName(): string
    {
        return 'fortnight_activities';
    }

    public function modelName(): string
    {
        return 'FortnightActivity';
    }

    public function moduleKey(): string
    {
        return 'workforce';
    }

    public function requiredPermissions(string $operation = 'insert'): array
    {
        return match ($operation) {
            AiDataEntryBatch::OP_UPDATE => ['workforce.fortnight', 'workforce.edit'],
            AiDataEntryBatch::OP_UPSERT => ['workforce.fortnight', 'workforce.create', 'workforce.edit'],
            default => ['workforce.fortnight', 'workforce.create'],
        };
    }

    public function requiredMutationPermissions(string $operation = 'insert', int $rowCount = 1): array
    {
        $perms = ['ai.mutations.propose', 'ai.mutations.execute'];

        if ($rowCount > 1) {
            $perms[] = 'ai.mutations.bulk';
        }

        $highImpactThreshold = max(1, (int) config('ai_mutations.high_impact_row_threshold', 10));
        if ($rowCount >= $highImpactThreshold) {
            $perms[] = 'ai.mutations.high_impact';
        }

        return $perms;
    }

    public function allowedOperations(): array
    {
        return [
            AiDataEntryBatch::OP_INSERT,
            AiDataEntryBatch::OP_UPSERT,
            AiDataEntryBatch::OP_UPDATE,
        ];
    }

    public function writableFieldsMetadata(): array
    {
        return [
            'workforce_id' => [
                'type' => 'integer',
                'required' => true,
                'fk' => 'workforces.id',
                'aliases' => ['workforce_name', 'full_name', 'matricule', 'workforce_matricule', 'cni', 'workforce_cni'],
                'description' => 'Active workforce ID (or unambiguous full_name / matricule / CNI)',
            ],
            'date' => [
                'type' => 'date',
                'required' => true,
                'format' => 'Y-m-d',
                'description' => 'Work activity date (YYYY-MM-DD)',
            ],
            'fortnight_period' => [
                'type' => 'enum',
                'required' => false,
                'values' => ['Q1', 'Q2'],
                'description' => 'Q1 (days 1-15) or Q2 (days 16-end); auto-derived from date if omitted',
            ],
            'section_id' => [
                'type' => 'integer',
                'required' => false,
                'fk' => 'sections.id',
                'aliases' => ['section_name'],
                'description' => 'Assigned section ID (XOR with corporal_id)',
            ],
            'corporal_id' => [
                'type' => 'integer',
                'required' => false,
                'fk' => 'corporals.id',
                'aliases' => ['corporal_name'],
                'description' => 'Assigned corporal ID (XOR with section_id)',
            ],
            'price' => [
                'type' => 'decimal',
                'required' => false,
                'min' => 0,
                'description' => 'Daily payment in MAD (>= 0); defaults to section/corporal/workforce daily_price if omitted',
            ],
            'is_fixed_price' => [
                'type' => 'boolean',
                'required' => false,
                'default' => false,
                'description' => 'Whether price is fixed regardless of daily output',
            ],
        ];
    }

    public function uniqueKeyFields(): array
    {
        return ['workforce_id', 'date', 'fortnight_period'];
    }

    public function supportsSynthetic(): bool
    {
        return true;
    }

    public function validateAndNormalizeRow(array $row, int $rowNumber, array $context = []): array
    {
        $errors = [];
        $warnings = [];

        // 1. Resolve Workforce
        $workforce = $this->resolveWorkforce($row, $errors);

        // 2. Parse & validate date
        $parsedDate = $this->parseDate($row['date'] ?? null);
        if ($parsedDate === null) {
            $errors['date'][] = "Row {$rowNumber}: Valid 'date' (YYYY-MM-DD) is required.";
        }

        // 3. Resolve & validate fortnight_period (Q1 = 1..15, Q2 = 16..end)
        $fortnightPeriod = null;
        if ($parsedDate !== null) {
            $expectedPeriod = ((int) $parsedDate->day <= 15) ? 'Q1' : 'Q2';
            $rawPeriod = isset($row['fortnight_period']) ? strtoupper(trim((string) $row['fortnight_period'])) : '';

            if ($rawPeriod === '') {
                $fortnightPeriod = $expectedPeriod;
            } elseif (!in_array($rawPeriod, ['Q1', 'Q2'], true)) {
                $errors['fortnight_period'][] = "Row {$rowNumber}: Invalid fortnight_period '{$rawPeriod}'. Allowed: Q1, Q2.";
            } elseif ($rawPeriod !== $expectedPeriod) {
                $errors['fortnight_period'][] = "Row {$rowNumber}: Date {$parsedDate->toDateString()} belongs to {$expectedPeriod}, not {$rawPeriod}.";
            } else {
                $fortnightPeriod = $rawPeriod;
            }
        }

        // 4. Resolve Section / Corporal & enforce strict XOR rule
        $section = $this->resolveSection($row, $errors);
        $corporal = $this->resolveCorporal($row, $errors);

        $hasSectionInput = $this->hasNonEmpty($row, ['section_id', 'section_name']);
        $hasCorporalInput = $this->hasNonEmpty($row, ['corporal_id', 'corporal_name']);

        if (!$hasSectionInput && !$hasCorporalInput) {
            $errors['section_id'][] = "Row {$rowNumber}: Either section_id or corporal_id must be provided.";
        } elseif ($hasSectionInput && $hasCorporalInput) {
            $errors['section_id'][] = "Row {$rowNumber}: Only one of section_id or corporal_id can be selected (XOR rule).";
            $errors['corporal_id'][] = "Row {$rowNumber}: Cannot assign both section_id and corporal_id on the same activity.";
        }

        // 5. Validate price & is_fixed_price
        $isFixedPrice = $this->parseBoolean($row['is_fixed_price'] ?? false, 'is_fixed_price', $rowNumber, $errors);
        $price = $this->resolveAndValidatePrice($row, $section, $corporal, $workforce, $rowNumber, $errors, $warnings);

        // 6. Paid fortnight lock invariant
        if ($workforce !== null && $parsedDate !== null && $fortnightPeriod !== null) {
            $isPaid = (bool) WorkforceFortnightPayment::where('workforce_id', $workforce->id)
                ->where('year', (int) $parsedDate->year)
                ->where('month', (int) $parsedDate->month)
                ->where('fortnight_period', $fortnightPeriod)
                ->value('is_paid');

            if ($isPaid) {
                $ym = $parsedDate->format('Y-m');
                $errors['fortnight_period'][] = "Row {$rowNumber}: Fortnight {$ym} {$fortnightPeriod} for workforce #{$workforce->id} ({$workforce->full_name}) is already marked as paid and locked.";
            }
        }

        if (!empty($errors)) {
            return [
                'valid' => false,
                'normalized' => [],
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        return [
            'valid' => true,
            'normalized' => [
                'workforce_id' => (int) $workforce->id,
                'date' => $parsedDate->toDateString(),
                'fortnight_period' => $fortnightPeriod,
                'section_id' => $section ? (int) $section->id : null,
                'corporal_id' => $corporal ? (int) $corporal->id : null,
                'price' => round((float) $price, 2),
                'is_fixed_price' => (bool) $isFixedPrice,
            ],
            'errors' => [],
            'warnings' => $warnings,
        ];
    }

    public function findDuplicate(array $normalized, array $context = []): ?Model
    {
        if (empty($normalized['workforce_id']) || empty($normalized['date']) || empty($normalized['fortnight_period'])) {
            return null;
        }

        return FortnightActivity::query()
            ->where('workforce_id', (int) $normalized['workforce_id'])
            ->whereDate('date', (string) $normalized['date'])
            ->where('fortnight_period', (string) $normalized['fortnight_period'])
            ->first();
    }

    public function insertRow(array $normalized, array $context = []): Model
    {
        return FortnightActivity::create([
            'workforce_id' => (int) $normalized['workforce_id'],
            'date' => (string) $normalized['date'],
            'fortnight_period' => (string) $normalized['fortnight_period'],
            'section_id' => $normalized['section_id'] !== null ? (int) $normalized['section_id'] : null,
            'corporal_id' => $normalized['corporal_id'] !== null ? (int) $normalized['corporal_id'] : null,
            'price' => round((float) $normalized['price'], 2),
            'is_fixed_price' => (bool) ($normalized['is_fixed_price'] ?? false),
        ]);
    }

    public function updateRow(Model $existing, array $normalized, array $context = []): Model
    {
        /** @var FortnightActivity $existing */
        $existing->fill([
            'date' => (string) $normalized['date'],
            'fortnight_period' => (string) $normalized['fortnight_period'],
            'section_id' => $normalized['section_id'] !== null ? (int) $normalized['section_id'] : null,
            'corporal_id' => $normalized['corporal_id'] !== null ? (int) $normalized['corporal_id'] : null,
            'price' => round((float) $normalized['price'], 2),
            'is_fixed_price' => (bool) ($normalized['is_fixed_price'] ?? false),
        ]);
        $existing->save();

        return $existing->fresh() ?? $existing;
    }

    public function captureBeforeSnapshot(Model $existing): array
    {
        /** @var FortnightActivity $existing */
        return [
            'id' => (int) $existing->id,
            'before' => [
                'workforce_id' => (int) $existing->workforce_id,
                'date' => $existing->date instanceof Carbon
                    ? $existing->date->toDateString()
                    : (string) $existing->date,
                'fortnight_period' => (string) $existing->fortnight_period,
                'section_id' => $existing->section_id !== null ? (int) $existing->section_id : null,
                'corporal_id' => $existing->corporal_id !== null ? (int) $existing->corporal_id : null,
                'price' => round((float) $existing->price, 2),
                'is_fixed_price' => (bool) $existing->is_fixed_price,
            ],
        ];
    }

    public function computeRecordFingerprint(Model $record): string
    {
        /** @var FortnightActivity $record */
        $snap = $this->captureBeforeSnapshot($record);
        $payload = [
            'table' => $this->tableName(),
            'id' => (int) $record->getKey(),
            'fields' => $snap['before'],
            'updated_at' => $this->formatTimestampIso($record->getAttribute('updated_at')),
            'deleted_at' => $this->formatTimestampIso($record->getAttribute('deleted_at')),
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function captureInsertedVersion(Model $created, string $batchUuid): array
    {
        $fresh = $created->fresh() ?? $created;

        return [
            'kind' => 'inserted',
            'id' => (int) $fresh->getKey(),
            'batch_uuid' => $batchUuid,
            'after_updated_at' => $this->formatTimestampIso($fresh->getAttribute('updated_at')),
            'after_fingerprint' => $this->computeRecordFingerprint($fresh),
        ];
    }

    public function captureUpdateCompensation(array $beforeSnapshot, Model $updated, string $batchUuid): array
    {
        $fresh = $updated->fresh() ?? $updated;
        $before = is_array($beforeSnapshot['before'] ?? null) ? $beforeSnapshot['before'] : [];
        $afterState = $this->captureBeforeSnapshot($fresh)['before'];

        $changedFields = [];
        $afterValues = [];
        foreach ($before as $field => $beforeVal) {
            $afterVal = $afterState[$field] ?? null;
            if (!$this->valuesEqual($beforeVal, $afterVal)) {
                $changedFields[] = (string) $field;
                $afterValues[(string) $field] = $afterVal;
            }
        }

        return [
            'kind' => 'updated',
            'id' => (int) ($beforeSnapshot['id'] ?? $fresh->getKey()),
            'batch_uuid' => $batchUuid,
            'before' => $before,
            'changed_fields' => $changedFields,
            'after_values' => $afterValues,
            'after_updated_at' => $this->formatTimestampIso($fresh->getAttribute('updated_at')),
            'after_fingerprint' => $this->computeRecordFingerprint($fresh),
        ];
    }

    public function compensateInsertedIds(array $ids, array $insertedMetaById = [], array $context = []): array
    {
        $reverted = 0;
        $skipped = [];
        $conflicts = [];
        $records = [];
        $errors = [];

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($v) => $v > 0)));
        if (empty($cleanIds)) {
            return [
                'reverted_count' => 0,
                'skipped_ids' => [],
                'conflicts' => [],
                'records' => [],
                'errors' => [],
            ];
        }

        $activities = FortnightActivity::withTrashed()
            ->whereIn('id', $cleanIds)
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (FortnightActivity $a): int => (int) $a->id);

        $expectedBatchUuid = isset($context['batch_uuid']) ? (string) $context['batch_uuid'] : null;

        foreach ($cleanIds as $id) {
            /** @var FortnightActivity|null $activity */
            $activity = $activities->get($id);
            if (!$activity || $activity->trashed()) {
                $skipped[] = $id;
                $records[] = [
                    'id' => $id,
                    'kind' => 'inserted',
                    'status' => 'skipped',
                    'reason' => $activity ? 'already_deleted' : 'not_found',
                ];
                continue;
            }

            $meta = is_array($insertedMetaById[$id] ?? null) ? $insertedMetaById[$id] : null;
            if ($meta !== null && $expectedBatchUuid !== null && !empty($meta['batch_uuid']) && (string) $meta['batch_uuid'] !== $expectedBatchUuid) {
                $msg = "Skipped rollback of FortnightActivity #{$id}: record belongs to a different batch.";
                $conflicts[] = ['id' => $id, 'kind' => 'inserted', 'reason' => 'batch_scope_mismatch', 'message' => $msg];
                $errors[] = $msg;
                $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'conflict', 'reason' => 'batch_scope_mismatch'];
                continue;
            }

            if ($this->isActivityPeriodPaid($activity)) {
                $msg = "Skipped rollback of FortnightActivity #{$id}: fortnight period is marked as paid.";
                $skipped[] = $id;
                $conflicts[] = ['id' => $id, 'kind' => 'inserted', 'reason' => 'domain_lock_paid_fortnight', 'message' => $msg];
                $errors[] = $msg;
                $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'conflict', 'reason' => 'domain_lock_paid_fortnight'];
                continue;
            }

            if ($meta !== null && !empty($meta['after_fingerprint'])) {
                $liveFingerprint = $this->computeRecordFingerprint($activity);
                if (!hash_equals((string) $meta['after_fingerprint'], $liveFingerprint)) {
                    $msg = "Refused rollback of FortnightActivity #{$id}: record was modified after batch insertion.";
                    $conflicts[] = ['id' => $id, 'kind' => 'inserted', 'reason' => 'concurrent_modification', 'message' => $msg];
                    $errors[] = $msg;
                    $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'conflict', 'reason' => 'concurrent_modification'];
                    continue;
                }
            }

            $activity->delete();
            $reverted++;
            $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'reverted'];
        }

        return [
            'reverted_count' => $reverted,
            'skipped_ids' => $skipped,
            'conflicts' => $conflicts,
            'records' => $records,
            'errors' => $errors,
        ];
    }

    public function compensateUpdatedSnapshots(array $snapshots, array $context = []): array
    {
        $reverted = 0;
        $skipped = [];
        $conflicts = [];
        $records = [];
        $errors = [];

        $allowedFields = ['workforce_id', 'date', 'fortnight_period', 'section_id', 'corporal_id', 'price', 'is_fixed_price'];
        $expectedBatchUuid = isset($context['batch_uuid']) ? (string) $context['batch_uuid'] : null;

        foreach ($snapshots as $snap) {
            if (!is_array($snap) || (($snap['kind'] ?? 'updated') !== 'updated')) {
                continue;
            }

            $id = (int) ($snap['id'] ?? 0);
            $before = is_array($snap['before'] ?? null) ? $snap['before'] : null;
            if ($id <= 0 || $before === null) {
                continue;
            }

            if ($expectedBatchUuid !== null && !empty($snap['batch_uuid']) && (string) $snap['batch_uuid'] !== $expectedBatchUuid) {
                $msg = "Skipped restoring FortnightActivity #{$id}: snapshot belongs to a different batch.";
                $conflicts[] = ['id' => $id, 'kind' => 'updated', 'reason' => 'batch_scope_mismatch', 'message' => $msg];
                $errors[] = $msg;
                $records[] = ['id' => $id, 'kind' => 'updated', 'status' => 'conflict', 'reason' => 'batch_scope_mismatch'];
                continue;
            }

            /** @var FortnightActivity|null $activity */
            $activity = FortnightActivity::withTrashed()->whereKey($id)->lockForUpdate()->first();
            if (!$activity || $activity->trashed()) {
                $skipped[] = $id;
                $records[] = [
                    'id' => $id,
                    'kind' => 'updated',
                    'status' => 'skipped',
                    'reason' => $activity ? 'already_deleted' : 'not_found',
                ];
                continue;
            }

            $beforePaid = $this->isPeriodPaidValues(
                (int) ($before['workforce_id'] ?? $activity->workforce_id),
                (string) ($before['date'] ?? $activity->date),
                (string) ($before['fortnight_period'] ?? $activity->fortnight_period)
            );
            if ($this->isActivityPeriodPaid($activity) || $beforePaid) {
                $msg = "Skipped restoring FortnightActivity #{$id}: fortnight period is marked as paid.";
                $skipped[] = $id;
                $conflicts[] = ['id' => $id, 'kind' => 'updated', 'reason' => 'domain_lock_paid_fortnight', 'message' => $msg];
                $errors[] = $msg;
                $records[] = ['id' => $id, 'kind' => 'updated', 'status' => 'conflict', 'reason' => 'domain_lock_paid_fortnight'];
                continue;
            }

            if (!empty($snap['after_fingerprint'])) {
                $liveFingerprint = $this->computeRecordFingerprint($activity);
                if (!hash_equals((string) $snap['after_fingerprint'], $liveFingerprint)) {
                    $msg = "Refused restoring FortnightActivity #{$id}: record was modified by another process after batch update.";
                    $conflicts[] = ['id' => $id, 'kind' => 'updated', 'reason' => 'concurrent_modification', 'message' => $msg];
                    $errors[] = $msg;
                    $records[] = ['id' => $id, 'kind' => 'updated', 'status' => 'conflict', 'reason' => 'concurrent_modification'];
                    continue;
                }
            }

            if (!empty($snap['after_values']) && is_array($snap['after_values'])) {
                $liveState = $this->captureBeforeSnapshot($activity)['before'];
                $valuesMismatch = false;
                foreach ($snap['after_values'] as $k => $expectedAfterVal) {
                    if (!$this->valuesEqual($liveState[$k] ?? null, $expectedAfterVal)) {
                        $valuesMismatch = true;
                        break;
                    }
                }
                if ($valuesMismatch) {
                    $msg = "Refused restoring FortnightActivity #{$id}: live values no longer match batch after_values.";
                    $conflicts[] = ['id' => $id, 'kind' => 'updated', 'reason' => 'concurrent_modification', 'message' => $msg];
                    $errors[] = $msg;
                    $records[] = ['id' => $id, 'kind' => 'updated', 'status' => 'conflict', 'reason' => 'concurrent_modification'];
                    continue;
                }
            }

            $fieldsToRestore = (!empty($snap['changed_fields']) && is_array($snap['changed_fields']))
                ? array_values(array_intersect($allowedFields, array_map('strval', $snap['changed_fields'])))
                : array_values(array_intersect($allowedFields, array_keys($before)));

            $restorePayload = [];
            foreach ($fieldsToRestore as $field) {
                if (!array_key_exists($field, $before)) {
                    continue;
                }
                $restorePayload[$field] = match ($field) {
                    'workforce_id' => (int) $before[$field],
                    'date', 'fortnight_period' => (string) $before[$field],
                    'section_id', 'corporal_id' => $before[$field] !== null ? (int) $before[$field] : null,
                    'price' => round((float) $before[$field], 2),
                    'is_fixed_price' => (bool) $before[$field],
                    default => $before[$field],
                };
            }

            if (!empty($restorePayload)) {
                $activity->fill($restorePayload);
                $activity->save();
            }

            $reverted++;
            $records[] = [
                'id' => $id,
                'kind' => 'updated',
                'status' => 'reverted',
                'restored_fields' => array_keys($restorePayload),
            ];
        }

        return [
            'reverted_count' => $reverted,
            'skipped_ids' => $skipped,
            'conflicts' => $conflicts,
            'records' => $records,
            'errors' => $errors,
        ];
    }

    private function isActivityPeriodPaid(FortnightActivity $activity): bool
    {
        $date = $activity->date instanceof Carbon
            ? $activity->date
            : Carbon::parse((string) $activity->date);

        $period = $activity->fortnight_period ?: (((int) $date->day <= 15) ? 'Q1' : 'Q2');

        return $this->isPeriodPaidValues((int) $activity->workforce_id, $date->toDateString(), (string) $period);
    }

    private function isPeriodPaidValues(int $workforceId, string $rawDate, string $rawPeriod): bool
    {
        $date = Carbon::parse($rawDate);
        $period = $rawPeriod !== '' ? $rawPeriod : (((int) $date->day <= 15) ? 'Q1' : 'Q2');

        return (bool) WorkforceFortnightPayment::where('workforce_id', $workforceId)
            ->where('year', (int) $date->year)
            ->where('month', (int) $date->month)
            ->where('fortnight_period', $period)
            ->value('is_paid');
    }

    private function formatTimestampIso(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->utc()->setMicrosecond(0)->toIso8601String();
        }
        if ($value !== null && trim((string) $value) !== '') {
            try {
                return Carbon::parse((string) $value)->utc()->setMicrosecond(0)->toIso8601String();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        if ($a === null && $b === null) {
            return true;
        }
        if ($a === null || $b === null) {
            return false;
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return abs((float) $a - (float) $b) < 0.0001;
        }

        return $a === $b;
    }

    private function resolveWorkforce(array $row, array &$errors): ?Workforce
    {
        if (isset($row['workforce_id']) && $row['workforce_id'] !== '' && $row['workforce_id'] !== null) {
            if (!is_numeric($row['workforce_id']) || (int) $row['workforce_id'] <= 0) {
                $errors['workforce_id'][] = 'workforce_id must be a positive integer.';
                return null;
            }
            $wf = Workforce::whereNull('deleted_at')->find((int) $row['workforce_id']);
            if (!$wf) {
                $errors['workforce_id'][] = "Workforce #{$row['workforce_id']} does not exist or is archived.";
                return null;
            }
            return $wf;
        }

        $matricule = trim((string) ($row['workforce_matricule'] ?? $row['matricule'] ?? ''));
        if ($matricule !== '') {
            $matches = Workforce::whereNull('deleted_at')
                ->whereRaw('LOWER(TRIM(matricule)) = ?', [mb_strtolower($matricule, 'UTF-8')])
                ->get();
            if ($matches->count() === 1) {
                return $matches->first();
            }
            $errors['workforce_id'][] = $matches->isEmpty()
                ? "No workforce found with matricule '{$matricule}'."
                : "Multiple workforces match matricule '{$matricule}'. Provide workforce_id.";
            return null;
        }

        $cni = trim((string) ($row['workforce_cni'] ?? $row['cni'] ?? ''));
        if ($cni !== '') {
            $matches = Workforce::whereNull('deleted_at')
                ->whereRaw('LOWER(TRIM(cni)) = ?', [mb_strtolower($cni, 'UTF-8')])
                ->get();
            if ($matches->count() === 1) {
                return $matches->first();
            }
            $errors['workforce_id'][] = $matches->isEmpty()
                ? "No workforce found with CNI '{$cni}'."
                : "Multiple workforces match CNI '{$cni}'. Provide workforce_id.";
            return null;
        }

        $name = trim((string) ($row['workforce_name'] ?? $row['full_name'] ?? ''));
        if ($name !== '') {
            $matches = Workforce::whereNull('deleted_at')
                ->whereRaw('LOWER(TRIM(full_name)) = ?', [mb_strtolower($name, 'UTF-8')])
                ->get();
            if ($matches->count() === 1) {
                return $matches->first();
            }
            $errors['workforce_id'][] = $matches->isEmpty()
                ? "No workforce found with name '{$name}'."
                : "Ambiguous workforce name '{$name}' ({$matches->count()} matches). Provide workforce_id or matricule.";
            return null;
        }

        $errors['workforce_id'][] = 'workforce_id (or matricule / cni / workforce_name) is required.';
        return null;
    }

    private function resolveSection(array $row, array &$errors): ?Section
    {
        if (isset($row['section_id']) && $row['section_id'] !== '' && $row['section_id'] !== null) {
            if (!is_numeric($row['section_id']) || (int) $row['section_id'] <= 0) {
                $errors['section_id'][] = 'section_id must be a positive integer.';
                return null;
            }
            $sec = Section::whereNull('deleted_at')->find((int) $row['section_id']);
            if (!$sec) {
                $errors['section_id'][] = "Section #{$row['section_id']} does not exist or is archived.";
                return null;
            }
            return $sec;
        }

        $name = trim((string) ($row['section_name'] ?? ''));
        if ($name !== '') {
            $matches = Section::whereNull('deleted_at')
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name, 'UTF-8')])
                ->get();
            if ($matches->count() === 1) {
                return $matches->first();
            }
            $errors['section_id'][] = $matches->isEmpty()
                ? "No section found with name '{$name}'."
                : "Ambiguous section name '{$name}'. Provide section_id.";
            return null;
        }

        return null;
    }

    private function resolveCorporal(array $row, array &$errors): ?Corporal
    {
        if (isset($row['corporal_id']) && $row['corporal_id'] !== '' && $row['corporal_id'] !== null) {
            if (!is_numeric($row['corporal_id']) || (int) $row['corporal_id'] <= 0) {
                $errors['corporal_id'][] = 'corporal_id must be a positive integer.';
                return null;
            }
            $corp = Corporal::whereNull('deleted_at')->find((int) $row['corporal_id']);
            if (!$corp) {
                $errors['corporal_id'][] = "Corporal #{$row['corporal_id']} does not exist or is archived.";
                return null;
            }
            return $corp;
        }

        $name = trim((string) ($row['corporal_name'] ?? ''));
        if ($name !== '') {
            $matches = Corporal::whereNull('deleted_at')
                ->whereRaw('LOWER(TRIM(full_name)) = ?', [mb_strtolower($name, 'UTF-8')])
                ->get();
            if ($matches->count() === 1) {
                return $matches->first();
            }
            $errors['corporal_id'][] = $matches->isEmpty()
                ? "No corporal found with name '{$name}'."
                : "Ambiguous corporal name '{$name}'. Provide corporal_id.";
            return null;
        }

        return null;
    }

    private function resolveAndValidatePrice(
        array $row,
        ?Section $section,
        ?Corporal $corporal,
        ?Workforce $workforce,
        int $rowNumber,
        array &$errors,
        array &$warnings
    ): float {
        $rawPrice = $row['price'] ?? null;

        if ($rawPrice === null || $rawPrice === '') {
            if ($section !== null && $section->daily_price !== null) {
                return (float) $section->daily_price;
            }
            if ($corporal !== null && $corporal->daily_price !== null) {
                return (float) $corporal->daily_price;
            }
            if ($workforce !== null && $workforce->daily_price !== null) {
                return (float) $workforce->daily_price;
            }
            $errors['price'][] = "Row {$rowNumber}: price is required when section/corporal has no default daily_price.";
            return 0.0;
        }

        if (!is_numeric($rawPrice)) {
            $errors['price'][] = "Row {$rowNumber}: price must be numeric.";
            return 0.0;
        }

        $val = (float) $rawPrice;
        if (!is_finite($val) || $val < 0) {
            $errors['price'][] = "Row {$rowNumber}: price must be >= 0.";
            return 0.0;
        }

        if ($section !== null && $section->is_price_modifiable === false && $section->daily_price !== null) {
            $defaultPrice = round((float) $section->daily_price, 2);
            if (abs(round($val, 2) - $defaultPrice) > 0.001) {
                $warnings[] = "Row {$rowNumber}: Section '{$section->name}' is marked non-modifiable (default {$defaultPrice} MAD), supplied {$val} MAD.";
            }
        }

        return $val;
    }

    private function parseDate(mixed $raw): ?Carbon
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if ($raw instanceof Carbon) {
            return $raw->copy()->startOfDay();
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }

        // Strict YYYY-MM-DD check first to avoid PHP rollover (e.g. 2026-02-31 -> 2026-03-03)
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $str, $m)) {
            $y = (int) $m[1];
            $mo = (int) $m[2];
            $d = (int) $m[3];
            if (!checkdate($mo, $d, $y)) {
                return null;
            }
            return Carbon::createFromDate($y, $mo, $d)->startOfDay();
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $str, $m)) {
            $d = (int) $m[1];
            $mo = (int) $m[2];
            $y = (int) $m[3];
            if (!checkdate($mo, $d, $y)) {
                return null;
            }
            return Carbon::createFromDate($y, $mo, $d)->startOfDay();
        }

        try {
            $parsed = Carbon::parse($str);
            return $parsed->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function parseBoolean(mixed $raw, string $field, int $rowNumber, array &$errors): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if ($raw === null || $raw === '') {
            return false;
        }
        if ($raw === 1 || $raw === '1') {
            return true;
        }
        if ($raw === 0 || $raw === '0') {
            return false;
        }
        if (is_string($raw)) {
            $lower = strtolower(trim($raw));
            if (in_array($lower, ['true', 'yes', 'oui', 'si', 'on'], true)) {
                return true;
            }
            if (in_array($lower, ['false', 'no', 'non', 'off'], true)) {
                return false;
            }
        }

        $errors[$field][] = "Row {$rowNumber}: Invalid boolean value for '{$field}'.";
        return false;
    }

    /**
     * @param array<int, string> $keys
     */
    private function hasNonEmpty(array $row, array $keys): bool
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $row) && $row[$k] !== null && trim((string) $row[$k]) !== '') {
                return true;
            }
        }

        return false;
    }
}
