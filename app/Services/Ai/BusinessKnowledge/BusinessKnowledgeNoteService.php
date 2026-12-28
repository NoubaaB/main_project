<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessKnowledgeNote;
use App\Models\AiBusinessRule;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lifecycle service for non-executable free-text Business Knowledge Notes
 * (procedures, terminology, policies, FAQs).
 */
class BusinessKnowledgeNoteService
{
    public function __construct(
        private readonly BusinessKnowledgePermissionGuard $guard
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @throws ValidationException
     */
    public function createDraft(User $actor, array $payload): AiBusinessKnowledgeNote
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_CREATE,
            'Forbidden: ai.business_knowledge.create permission is required.'
        );

        $code = trim((string) ($payload['code'] ?? ''));
        $category = trim((string) ($payload['category'] ?? AiBusinessKnowledgeNote::CATEGORY_PROCEDURE));

        $errors = [];
        if ($code === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_\-]{1,79}$/', $code)) {
            $errors['code'][] = 'Note code must be 2-80 alphanumeric/underscore/hyphen characters.';
        } elseif (AiBusinessKnowledgeNote::withTrashed()->whereRaw('LOWER(code) = ?', [mb_strtolower($code, 'UTF-8')])->exists()) {
            $errors['code'][] = "Note code '{$code}' already exists.";
        }

        if (!in_array($category, AiBusinessKnowledgeNote::CATEGORIES, true)) {
            $errors['category'][] = "Invalid note category '{$category}'.";
        }

        $titles = $this->validateTitles($payload, $errors);
        $linkedRuleId = $this->validateLinkedRuleId($payload['linked_rule_id'] ?? null, $errors);

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }

        return AiBusinessKnowledgeNote::create([
            'code' => $code,
            'category' => $category,
            'status' => AiBusinessKnowledgeNote::STATUS_DRAFT,
            'title_fr' => $titles['title_fr'],
            'title_en' => $titles['title_en'],
            'title_es' => $titles['title_es'],
            'title_ar' => $titles['title_ar'],
            'content_fr' => $this->nullableTrimmed($payload['content_fr'] ?? null),
            'content_en' => $this->nullableTrimmed($payload['content_en'] ?? null),
            'content_es' => $this->nullableTrimmed($payload['content_es'] ?? null),
            'content_ar' => $this->nullableTrimmed($payload['content_ar'] ?? null),
            'keywords' => $this->normalizeKeywords($payload['keywords'] ?? null),
            'linked_rule_id' => $linkedRuleId,
            'created_by' => $freshActor->id,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @throws ValidationException
     */
    public function updateDraft(User $actor, AiBusinessKnowledgeNote $note, array $payload): AiBusinessKnowledgeNote
    {
        $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_EDIT,
            'Forbidden: ai.business_knowledge.edit permission is required.'
        );

        return DB::transaction(function () use ($note, $payload): AiBusinessKnowledgeNote {
            /** @var AiBusinessKnowledgeNote $freshNote */
            $freshNote = AiBusinessKnowledgeNote::findOrFail($note->id);

            if (!in_array($freshNote->status, [AiBusinessKnowledgeNote::STATUS_DRAFT, AiBusinessKnowledgeNote::STATUS_REJECTED], true)) {
                throw ValidationException::withMessages([
                    'status' => ["Only draft or rejected notes can be edited (current status: '{$freshNote->status}')."],
                ]);
            }

            $merged = [
                'title_fr' => $payload['title_fr'] ?? $freshNote->title_fr,
                'title_en' => $payload['title_en'] ?? $freshNote->title_en,
                'title_es' => $payload['title_es'] ?? $freshNote->title_es,
                'title_ar' => array_key_exists('title_ar', $payload) ? $payload['title_ar'] : $freshNote->title_ar,
            ];

            $errors = [];
            $titles = $this->validateTitles($merged, $errors);

            $category = array_key_exists('category', $payload)
                ? trim((string) $payload['category'])
                : $freshNote->category;
            if (!in_array($category, AiBusinessKnowledgeNote::CATEGORIES, true)) {
                $errors['category'][] = "Invalid note category '{$category}'.";
            }

            $linkedRuleId = array_key_exists('linked_rule_id', $payload)
                ? $this->validateLinkedRuleId($payload['linked_rule_id'], $errors)
                : $freshNote->linked_rule_id;

            if (!empty($errors)) {
                throw ValidationException::withMessages($errors);
            }

            $freshNote->update([
                'category' => $category,
                'status' => AiBusinessKnowledgeNote::STATUS_DRAFT,
                'title_fr' => $titles['title_fr'],
                'title_en' => $titles['title_en'],
                'title_es' => $titles['title_es'],
                'title_ar' => $titles['title_ar'],
                'content_fr' => array_key_exists('content_fr', $payload)
                    ? $this->nullableTrimmed($payload['content_fr'])
                    : $freshNote->content_fr,
                'content_en' => array_key_exists('content_en', $payload)
                    ? $this->nullableTrimmed($payload['content_en'])
                    : $freshNote->content_en,
                'content_es' => array_key_exists('content_es', $payload)
                    ? $this->nullableTrimmed($payload['content_es'])
                    : $freshNote->content_es,
                'content_ar' => array_key_exists('content_ar', $payload)
                    ? $this->nullableTrimmed($payload['content_ar'])
                    : $freshNote->content_ar,
                'keywords' => array_key_exists('keywords', $payload)
                    ? $this->normalizeKeywords($payload['keywords'])
                    : $freshNote->keywords,
                'linked_rule_id' => $linkedRuleId,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            return $freshNote->fresh();
        });
    }

    /**
     * @throws ValidationException
     */
    public function submitForApproval(User $actor, AiBusinessKnowledgeNote $note): AiBusinessKnowledgeNote
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            [
                BusinessKnowledgePermissionGuard::PERM_CREATE,
                BusinessKnowledgePermissionGuard::PERM_EDIT,
            ],
            'Forbidden: ai.business_knowledge.create or ai.business_knowledge.edit permission is required.'
        );

        return DB::transaction(function () use ($freshActor, $note): AiBusinessKnowledgeNote {
            /** @var AiBusinessKnowledgeNote $freshNote */
            $freshNote = AiBusinessKnowledgeNote::findOrFail($note->id);

            if (!in_array($freshNote->status, [AiBusinessKnowledgeNote::STATUS_DRAFT, AiBusinessKnowledgeNote::STATUS_REJECTED], true)) {
                throw ValidationException::withMessages([
                    'status' => ["Only draft or rejected notes can be submitted (current status: '{$freshNote->status}')."],
                ]);
            }

            $freshNote->update([
                'status' => AiBusinessKnowledgeNote::STATUS_PENDING,
                'submitted_by' => $freshActor->id,
                'submitted_at' => now(),
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            return $freshNote->fresh();
        });
    }

    /**
     * @throws ValidationException
     */
    public function approveNote(User $actor, AiBusinessKnowledgeNote $note): AiBusinessKnowledgeNote
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_APPROVE,
            'Forbidden: ai.business_knowledge.approve permission is required.'
        );

        return DB::transaction(function () use ($freshActor, $note): AiBusinessKnowledgeNote {
            /** @var AiBusinessKnowledgeNote $freshNote */
            $freshNote = AiBusinessKnowledgeNote::findOrFail($note->id);

            if ($freshNote->status !== AiBusinessKnowledgeNote::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => ["Only pending notes can be approved (current status: '{$freshNote->status}')."],
                ]);
            }

            if ($freshNote->submitted_by !== null && (int) $freshNote->submitted_by === (int) $freshActor->id) {
                throw ValidationException::withMessages([
                    'approved_by' => ['Self-approval is prohibited: approver cannot be the submitter.'],
                ]);
            }

            if ($freshNote->submitted_by === null && (int) $freshNote->created_by === (int) $freshActor->id) {
                throw ValidationException::withMessages([
                    'approved_by' => ['Self-approval is prohibited: approver cannot be the creator when no separate submitter is recorded.'],
                ]);
            }

            $freshNote->update([
                'status' => AiBusinessKnowledgeNote::STATUS_ACTIVE,
                'approved_by' => $freshActor->id,
                'approved_at' => now(),
            ]);

            return $freshNote->fresh();
        });
    }

    /**
     * @throws ValidationException
     */
    public function rejectNote(User $actor, AiBusinessKnowledgeNote $note, string $reason): AiBusinessKnowledgeNote
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_APPROVE,
            'Forbidden: ai.business_knowledge.approve permission is required.'
        );

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => ['A rejection reason is required.'],
            ]);
        }

        return DB::transaction(function () use ($freshActor, $note, $cleanReason): AiBusinessKnowledgeNote {
            /** @var AiBusinessKnowledgeNote $freshNote */
            $freshNote = AiBusinessKnowledgeNote::findOrFail($note->id);

            if ($freshNote->status !== AiBusinessKnowledgeNote::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => ["Only pending notes can be rejected (current status: '{$freshNote->status}')."],
                ]);
            }

            $freshNote->update([
                'status' => AiBusinessKnowledgeNote::STATUS_REJECTED,
                'rejected_by' => $freshActor->id,
                'rejected_at' => now(),
                'rejection_reason' => $cleanReason,
            ]);

            return $freshNote->fresh();
        });
    }

    /**
     * @throws ValidationException
     */
    public function archiveNote(User $actor, AiBusinessKnowledgeNote $note): AiBusinessKnowledgeNote
    {
        $freshActor = $this->guard->assertPermission(
            $actor,
            BusinessKnowledgePermissionGuard::PERM_ARCHIVE,
            'Forbidden: ai.business_knowledge.archive permission is required.'
        );

        return DB::transaction(function () use ($freshActor, $note): AiBusinessKnowledgeNote {
            /** @var AiBusinessKnowledgeNote $freshNote */
            $freshNote = AiBusinessKnowledgeNote::findOrFail($note->id);

            if ($freshNote->status === AiBusinessKnowledgeNote::STATUS_ARCHIVED) {
                throw ValidationException::withMessages([
                    'status' => ['Note is already archived.'],
                ]);
            }

            $freshNote->update([
                'status' => AiBusinessKnowledgeNote::STATUS_ARCHIVED,
                'archived_by' => $freshActor->id,
                'archived_at' => now(),
            ]);

            return $freshNote->fresh();
        });
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, array<int, string>> $errors
     * @return array{title_fr: string, title_en: string, title_es: string, title_ar: ?string}
     */
    private function validateTitles(array $payload, array &$errors): array
    {
        $out = [];
        foreach (['title_fr', 'title_en', 'title_es'] as $field) {
            $val = trim((string) ($payload[$field] ?? ''));
            if ($val === '') {
                $errors[$field][] = "{$field} is required.";
            } elseif (mb_strlen($val, 'UTF-8') > 200) {
                $errors[$field][] = "{$field} must not exceed 200 characters.";
            }
            $out[$field] = $val;
        }

        $titleAr = $this->nullableTrimmed($payload['title_ar'] ?? null);
        if ($titleAr !== null && mb_strlen($titleAr, 'UTF-8') > 200) {
            $errors['title_ar'][] = 'title_ar must not exceed 200 characters.';
        }
        $out['title_ar'] = $titleAr;

        return $out;
    }

    /**
     * @param array<string, array<int, string>> $errors
     */
    private function validateLinkedRuleId(mixed $raw, array &$errors): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $id = (int) $raw;
        if ($id <= 0 || !AiBusinessRule::query()->whereKey($id)->exists()) {
            $errors['linked_rule_id'][] = 'linked_rule_id must reference an existing business rule.';
            return null;
        }

        return $id;
    }

    /**
     * @return array<int, string>|null
     */
    private function normalizeKeywords(mixed $keywords): ?array
    {
        if (!is_array($keywords)) {
            return null;
        }

        $out = [];
        foreach ($keywords as $item) {
            if (is_string($item)) {
                $clean = trim($item);
                if ($clean !== '') {
                    $out[] = mb_substr($clean, 0, 120, 'UTF-8');
                }
            }
        }

        return array_values(array_unique($out));
    }

    private function nullableTrimmed(mixed $value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
