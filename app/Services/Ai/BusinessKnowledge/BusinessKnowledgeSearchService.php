<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessKnowledgeNote;
use App\Models\AiBusinessRule;
use App\Models\AiBusinessRuleAlias;
use App\Models\AiBusinessRuleVersion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Multilingual search & deterministic resolution service for Business Knowledge rules and notes.
 *
 * Implements:
 * - Correction A (`resolveVersionForCalculation`): historical/current approved version resolution
 *   by requested period (`period_start`..`period_end`) and `effective_from`/`effective_to`, rejecting
 *   unapproved or out-of-period versions and flagging period boundary conflicts.
 * - Correction B (`search`): deterministic specificity hierarchy (`effective_date` specificity ->
 *   `scope` -> `category` -> query/alias `specificity`) with explicit `conflict_detected` whenever
 *   two or more distinct applicable approved rules tie at top specificity (never using DB ID or
 *   insertion order to pick a methodology).
 */
class BusinessKnowledgeSearchService
{
    private const STOP_WORDS = [
        'the', 'of', 'in', 'for', 'to', 'and', 'or', 'is', 'are', 'what', 'how', 'calculate', 'compute',
        'le', 'la', 'les', 'de', 'du', 'des', 'et', 'ou', 'est', 'quel', 'quelle', 'calculer',
        'el', 'los', 'las', 'del', 'y', 'o', 'es', 'cual', 'calcular',
        'في', 'من', 'على', 'ما', 'هو', 'هي', 'كم', 'نسبة', 'ديال', 'شحال',
    ];

    public function __construct(
        private readonly BusinessKnowledgePermissionGuard $guard,
        private readonly BusinessKnowledgeSourceRegistry $registry
    ) {}

    /**
     * Search ONLY approved, non-archived rule versions effective for the requested period/date
     * and active non-executable knowledge notes.
     *
     * @return array<string, mixed>
     */
    public function search(
        string $query,
        ?string $category = null,
        ?string $scope = null,
        ?string $asOfDate = null,
        ?string $periodStart = null,
        ?string $periodEnd = null,
        bool $includeNotes = true,
        ?User $user = null
    ): array {
        [$targetStart, $targetEnd] = $this->resolveSearchWindow($asOfDate, $periodStart, $periodEnd);
        $normalizedQuery = AiBusinessRuleAlias::normalizeAlias($query);
        $queryTokens = $this->tokenize($normalizedQuery);

        $versionsQuery = AiBusinessRuleVersion::query()
            ->executable()
            ->effectiveForPeriod($targetStart, $targetEnd)
            ->with(['rule', 'aliases'])
            ->whereHas('rule', function (Builder $q) use ($category, $scope): void {
                $q->where('is_archived', false)
                    ->whereNull('deleted_at');

                if ($category !== null && trim($category) !== '') {
                    $q->where('category', trim($category));
                }

                if ($scope !== null && trim($scope) !== '') {
                    $q->where('scope', trim($scope));
                }
            });

        $candidateVersions = $versionsQuery->get();

        // Group matching versions by rule_id so a rule spanning period boundaries is detected cleanly
        $byRule = [];
        foreach ($candidateVersions as $version) {
            $rule = $version->rule;
            if ($rule === null) {
                continue;
            }

            $matchResult = $this->scoreVersionMatch($rule, $version, $normalizedQuery, $queryTokens);
            if ($matchResult['match_specificity'] === 0) {
                continue;
            }

            $specificityTuple = [
                $this->effectiveDateSpecificity($version),
                $this->scopeSpecificity($rule, $scope),
                $this->categorySpecificity($rule, $category),
                $matchResult['match_specificity'],
                $matchResult['token_coverage'],
            ];

            $byRule[$rule->id][] = [
                'rule' => $rule,
                'version' => $version,
                'match' => $matchResult,
                'tuple' => $specificityTuple,
            ];
        }

        $candidates = [];
        foreach ($byRule as $ruleId => $entries) {
            if (count($entries) > 1) {
                // Sort within the same rule by effective_date_specificity descending, keeping conflict info
                usort($entries, fn (array $a, array $b): int => $this->compareTuples($b['tuple'], $a['tuple']));
            }

            $best = $entries[0];
            $best['period_version_conflict'] = count($entries) > 1;
            $candidates[] = $best;
        }

        // Sort deterministically by specificity hierarchy ONLY (never by DB id or insertion order)
        usort($candidates, function (array $a, array $b): int {
            $cmp = $this->compareTuples($b['tuple'], $a['tuple']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) $a['rule']->code, (string) $b['rule']->code);
        });

        $conflictDetected = false;
        $topTierRules = [];

        if (count($candidates) > 1) {
            $topTuple = $candidates[0]['tuple'];
            foreach ($candidates as $cand) {
                if ($this->compareTuples($cand['tuple'], $topTuple) === 0) {
                    $topTierRules[] = $cand;
                }
            }
            if (count($topTierRules) > 1) {
                $conflictDetected = true;
            }
        }

        $formattedRules = array_map(
            fn (array $cand): array => $this->formatRuleMatch($cand['rule'], $cand['version'], $cand, $user),
            $candidates
        );

        $formattedTopTier = $conflictDetected
            ? array_map(
                fn (array $cand): array => $this->formatRuleMatch($cand['rule'], $cand['version'], $cand, $user),
                $topTierRules
            )
            : [];

        $notes = $includeNotes
            ? $this->searchNotes($normalizedQuery, $queryTokens, $category)
            : [];

        return [
            'query' => $query,
            'normalized_query' => $normalizedQuery,
            'period_start' => $targetStart,
            'period_end' => $targetEnd,
            'methodology_defined' => count($formattedRules) > 0,
            'conflict_detected' => $conflictDetected,
            'selected_rule' => (!$conflictDetected && count($formattedRules) > 0) ? $formattedRules[0] : null,
            'conflicting_rules' => $formattedTopTier,
            'rules' => $formattedRules,
            'notes' => $notes,
        ];
    }

    /**
     * Correction A: Resolve the exact approved rule version applicable to `[periodStart, periodEnd]`
     * (or verify an explicitly requested `version_number` is both approved and applicable to that period).
     * Never executes draft, pending, rejected, archived, or out-of-period versions, and flags
     * `period_version_conflict` when a period spans multiple distinct approved versions.
     *
     * @return array{
     *     ok: bool,
     *     outcome: string,
     *     rule?: AiBusinessRule,
     *     version?: AiBusinessRuleVersion,
     *     period_start?: ?string,
     *     period_end?: ?string,
     *     period_version_conflict: bool,
     *     conflicting_versions?: array<int, array<string, mixed>>,
     *     reason?: string,
     *     error?: string
     * }
     */
    public function resolveVersionForCalculation(
        AiBusinessRule $rule,
        ?string $periodStart = null,
        ?string $periodEnd = null,
        ?int $requestedVersionNumber = null
    ): array {
        if ($rule->is_archived || (method_exists($rule, 'trashed') && $rule->trashed())) {
            return [
                'ok' => false,
                'outcome' => 'not_found',
                'period_version_conflict' => false,
                'reason' => 'rule_archived',
                'error' => 'Business rule is archived and cannot be executed.',
            ];
        }

        $parsedStart = null;
        $parsedEnd = null;
        try {
            if ($periodStart !== null && trim($periodStart) !== '') {
                $parsedStart = Carbon::parse($periodStart)->toDateString();
            }
            if ($periodEnd !== null && trim($periodEnd) !== '') {
                $parsedEnd = Carbon::parse($periodEnd)->toDateString();
            }
        } catch (Throwable) {
            return [
                'ok' => false,
                'outcome' => 'validation_error',
                'period_version_conflict' => false,
                'reason' => 'invalid_period',
                'error' => 'Calculation period dates must be valid YYYY-MM-DD dates.',
            ];
        }

        if ($parsedStart !== null && $parsedEnd === null) {
            $parsedEnd = $parsedStart;
        } elseif ($parsedEnd !== null && $parsedStart === null) {
            $parsedStart = $parsedEnd;
        }

        if ($parsedStart !== null && $parsedEnd !== null && $parsedStart > $parsedEnd) {
            return [
                'ok' => false,
                'outcome' => 'validation_error',
                'period_version_conflict' => false,
                'reason' => 'invalid_period_range',
                'error' => 'period_start cannot be after period_end.',
            ];
        }

        // If no period is supplied, evaluate applicability as of today
        $effectiveStart = $parsedStart ?? now()->toDateString();
        $effectiveEnd = $parsedEnd ?? $effectiveStart;

        if ($requestedVersionNumber !== null) {
            /** @var AiBusinessRuleVersion|null $explicit */
            $explicit = AiBusinessRuleVersion::query()
                ->where('rule_id', $rule->id)
                ->where('version_number', $requestedVersionNumber)
                ->first();

            if ($explicit === null) {
                return [
                    'ok' => false,
                    'outcome' => 'not_found',
                    'period_version_conflict' => false,
                    'reason' => 'version_not_found',
                    'error' => "Rule version v{$requestedVersionNumber} does not exist.",
                ];
            }

            if (!$explicit->isExecutable()) {
                return [
                    'ok' => false,
                    'outcome' => 'validation_error',
                    'period_version_conflict' => false,
                    'reason' => 'unapproved_version',
                    'error' => "Rule version v{$requestedVersionNumber} has status '{$explicit->status}' and is not approved for execution.",
                ];
            }

            if (!$this->versionOverlapsPeriod($explicit, $effectiveStart, $effectiveEnd)) {
                return [
                    'ok' => false,
                    'outcome' => 'validation_error',
                    'period_version_conflict' => false,
                    'reason' => 'version_not_effective_for_period',
                    'error' => "Rule version v{$requestedVersionNumber} is not effective for period {$effectiveStart} to {$effectiveEnd}.",
                ];
            }

            $overlappingApproved = AiBusinessRuleVersion::query()
                ->where('rule_id', $rule->id)
                ->executable()
                ->effectiveForPeriod($effectiveStart, $effectiveEnd)
                ->orderBy('version_number')
                ->get();

            if ($overlappingApproved->count() > 1) {
                return [
                    'ok' => false,
                    'outcome' => 'conflict',
                    'period_version_conflict' => true,
                    'period_start' => $effectiveStart,
                    'period_end' => $effectiveEnd,
                    'conflicting_versions' => $overlappingApproved->map(fn (AiBusinessRuleVersion $v): array => [
                        'version_id' => $v->id,
                        'version_number' => $v->version_number,
                        'status' => $v->status,
                        'effective_from' => $v->effective_from?->format('Y-m-d'),
                        'effective_to' => $v->effective_to?->format('Y-m-d'),
                    ])->values()->all(),
                    'reason' => 'period_spans_multiple_versions',
                    'error' => "Requested period {$effectiveStart} to {$effectiveEnd} spans multiple approved versions of '{$rule->code}'. Split the calculation by version effective dates.",
                ];
            }

            return [
                'ok' => true,
                'outcome' => 'success',
                'rule' => $rule,
                'version' => $explicit,
                'period_start' => $effectiveStart,
                'period_end' => $effectiveEnd,
                'period_version_conflict' => false,
            ];
        }

        // Resolve automatically from approved versions effective for [effectiveStart, effectiveEnd]
        $matchingApproved = AiBusinessRuleVersion::query()
            ->where('rule_id', $rule->id)
            ->executable()
            ->effectiveForPeriod($effectiveStart, $effectiveEnd)
            ->orderBy('version_number')
            ->get();

        if ($matchingApproved->isEmpty()) {
            return [
                'ok' => false,
                'outcome' => 'not_found',
                'period_start' => $effectiveStart,
                'period_end' => $effectiveEnd,
                'period_version_conflict' => false,
                'reason' => 'no_effective_approved_version',
                'error' => "No approved version of '{$rule->code}' is effective for period {$effectiveStart} to {$effectiveEnd}.",
            ];
        }

        if ($matchingApproved->count() > 1) {
            return [
                'ok' => false,
                'outcome' => 'conflict',
                'period_start' => $effectiveStart,
                'period_end' => $effectiveEnd,
                'period_version_conflict' => true,
                'conflicting_versions' => $matchingApproved->map(fn (AiBusinessRuleVersion $v): array => [
                    'version_id' => $v->id,
                    'version_number' => $v->version_number,
                    'status' => $v->status,
                    'effective_from' => $v->effective_from?->format('Y-m-d'),
                    'effective_to' => $v->effective_to?->format('Y-m-d'),
                ])->values()->all(),
                'reason' => 'period_spans_multiple_versions',
                'error' => "Requested period {$effectiveStart} to {$effectiveEnd} spans multiple approved versions of '{$rule->code}'. Split the calculation by version effective dates.",
            ];
        }

        /** @var AiBusinessRuleVersion $resolved */
        $resolved = $matchingApproved->first();

        return [
            'ok' => true,
            'outcome' => 'success',
            'rule' => $rule,
            'version' => $resolved,
            'period_start' => $effectiveStart,
            'period_end' => $effectiveEnd,
            'period_version_conflict' => false,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveSearchWindow(?string $asOfDate, ?string $periodStart, ?string $periodEnd): array
    {
        $start = null;
        $end = null;

        try {
            if ($periodStart !== null && trim($periodStart) !== '') {
                $start = Carbon::parse($periodStart)->toDateString();
            }
            if ($periodEnd !== null && trim($periodEnd) !== '') {
                $end = Carbon::parse($periodEnd)->toDateString();
            }
            if ($start === null && $end === null && $asOfDate !== null && trim($asOfDate) !== '') {
                $start = Carbon::parse($asOfDate)->toDateString();
                $end = $start;
            }
        } catch (Throwable) {
            $start = null;
            $end = null;
        }

        if ($start === null && $end === null) {
            $today = now()->toDateString();
            return [$today, $today];
        }

        $start = $start ?? $end;
        $end = $end ?? $start;

        if ($start > $end) {
            return [$end, $start];
        }

        return [$start, $end];
    }

    private function versionOverlapsPeriod(AiBusinessRuleVersion $version, string $start, string $end): bool
    {
        $from = $version->effective_from?->format('Y-m-d');
        $to = $version->effective_to?->format('Y-m-d');

        if ($from !== null && $from > $end) {
            return false;
        }
        if ($to !== null && $to < $start) {
            return false;
        }

        return true;
    }

    /**
     * @param array<int, string> $queryTokens
     * @return array{match_specificity: int, token_coverage: int, matched_via: string}
     */
    private function scoreVersionMatch(
        AiBusinessRule $rule,
        AiBusinessRuleVersion $version,
        string $normalizedQuery,
        array $queryTokens
    ): array {
        if ($normalizedQuery === '') {
            return [
                'match_specificity' => 1,
                'token_coverage' => 0,
                'matched_via' => 'all',
            ];
        }

        $normalizedCode = AiBusinessRuleAlias::normalizeAlias((string) $rule->code);
        if ($normalizedCode === $normalizedQuery) {
            return ['match_specificity' => 4, 'token_coverage' => 100, 'matched_via' => 'code_exact'];
        }

        $normalizedNames = array_filter([
            AiBusinessRuleAlias::normalizeAlias((string) $version->name_en),
            AiBusinessRuleAlias::normalizeAlias((string) $version->name_fr),
            AiBusinessRuleAlias::normalizeAlias((string) $version->name_es),
            AiBusinessRuleAlias::normalizeAlias((string) ($version->name_ar ?? '')),
        ]);

        foreach ($normalizedNames as $name) {
            if ($name === $normalizedQuery) {
                return ['match_specificity' => 4, 'token_coverage' => 100, 'matched_via' => 'name_exact'];
            }
        }

        // Version-scoped aliases ONLY
        foreach ($version->aliases as $alias) {
            $normAlias = $alias->normalized_alias !== ''
                ? $alias->normalized_alias
                : AiBusinessRuleAlias::normalizeAlias((string) $alias->alias);

            if ($normAlias === $normalizedQuery) {
                return [
                    'match_specificity' => $alias->is_primary ? 4 : 3,
                    'token_coverage' => 100,
                    'matched_via' => $alias->is_primary ? 'primary_alias_exact' : 'alias_exact',
                ];
            }
        }

        $normalizedKeywords = [];
        foreach ((is_array($version->keywords) ? $version->keywords : []) as $kw) {
            if (is_string($kw)) {
                $nk = AiBusinessRuleAlias::normalizeAlias($kw);
                if ($nk !== '') {
                    $normalizedKeywords[] = $nk;
                    if ($nk === $normalizedQuery) {
                        return ['match_specificity' => 3, 'token_coverage' => 100, 'matched_via' => 'keyword_exact'];
                    }
                }
            }
        }

        $searchableTexts = array_merge(
            [$normalizedCode],
            $normalizedNames,
            $normalizedKeywords,
            $version->aliases->map(
                fn (AiBusinessRuleAlias $a): string => $a->normalized_alias !== ''
                    ? $a->normalized_alias
                    : AiBusinessRuleAlias::normalizeAlias((string) $a->alias)
            )->all()
        );

        $haystack = implode(' ', array_filter($searchableTexts));
        if ($haystack === '') {
            return ['match_specificity' => 0, 'token_coverage' => 0, 'matched_via' => 'none'];
        }

        // Check full-phrase containment in any field
        foreach ($searchableTexts as $text) {
            if ($text !== '' && (str_contains($text, $normalizedQuery) || (mb_strlen($text, 'UTF-8') >= 3 && str_contains($normalizedQuery, $text)))) {
                $coverage = $this->computeTokenCoverage($queryTokens, $haystack);
                return [
                    'match_specificity' => 2,
                    'token_coverage' => max(80, $coverage),
                    'matched_via' => 'phrase_contains',
                ];
            }
        }

        if (empty($queryTokens)) {
            return ['match_specificity' => 0, 'token_coverage' => 0, 'matched_via' => 'none'];
        }

        $matchedTokens = 0;
        foreach ($queryTokens as $token) {
            if (str_contains($haystack, $token)) {
                $matchedTokens++;
            }
        }

        if ($matchedTokens === 0) {
            return ['match_specificity' => 0, 'token_coverage' => 0, 'matched_via' => 'none'];
        }

        $coverage = (int) round(($matchedTokens / count($queryTokens)) * 100);
        $specificity = ($matchedTokens === count($queryTokens)) ? 2 : 1;

        return [
            'match_specificity' => $specificity,
            'token_coverage' => $coverage,
            'matched_via' => $specificity === 2 ? 'all_tokens' : 'partial_tokens',
        ];
    }

    private function effectiveDateSpecificity(AiBusinessRuleVersion $version): int
    {
        $hasFrom = $version->effective_from !== null;
        $hasTo = $version->effective_to !== null;

        if ($hasFrom && $hasTo) {
            return 3;
        }
        if ($hasFrom) {
            return 2;
        }
        if ($hasTo) {
            return 1;
        }

        return 0;
    }

    private function scopeSpecificity(AiBusinessRule $rule, ?string $requestedScope): int
    {
        if ($requestedScope !== null && trim($requestedScope) !== '' && $rule->scope === trim($requestedScope)) {
            return 2;
        }

        return $rule->scope === AiBusinessRule::SCOPE_COMPANY ? 0 : 1;
    }

    private function categorySpecificity(AiBusinessRule $rule, ?string $requestedCategory): int
    {
        if ($requestedCategory !== null && trim($requestedCategory) !== '' && $rule->category === trim($requestedCategory)) {
            return 2;
        }

        return $rule->category === AiBusinessRule::CATEGORY_GENERAL ? 0 : 1;
    }

    /**
     * @param array<int, int> $a
     * @param array<int, int> $b
     */
    private function compareTuples(array $a, array $b): int
    {
        $count = max(count($a), count($b));
        for ($i = 0; $i < $count; $i++) {
            $va = $a[$i] ?? 0;
            $vb = $b[$i] ?? 0;
            if ($va !== $vb) {
                return $va <=> $vb;
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $cand
     * @return array<string, mixed>
     */
    private function formatRuleMatch(
        AiBusinessRule $rule,
        AiBusinessRuleVersion $version,
        array $cand,
        ?User $user
    ): array {
        $requiredSourcePermissions = [];
        foreach (is_array($version->variables) ? $version->variables : [] as $var) {
            $srcKey = is_array($var) ? trim((string) ($var['source_key'] ?? '')) : '';
            if ($srcKey !== '') {
                foreach ($this->registry->requiredPermissionsForSource($srcKey) as $perm) {
                    $requiredSourcePermissions[] = $perm;
                }
            }
        }
        $requiredSourcePermissions = array_values(array_unique($requiredSourcePermissions));

        $authorizedToCalculate = null;
        if ($user !== null) {
            $hasUse = $this->guard->hasExplicitPermission($user, BusinessKnowledgePermissionGuard::PERM_USE);
            $sourceAccess = $this->guard->canAccessRuleSources($user, $version, $this->registry);
            $authorizedToCalculate = $hasUse && ($sourceAccess['allowed'] ?? false);
        }

        return [
            'rule_id' => $rule->id,
            'code' => $rule->code,
            'category' => $rule->category,
            'scope' => $rule->scope,
            'rule_type' => $rule->rule_type,
            'version_id' => $version->id,
            'version_number' => $version->version_number,
            'status' => $version->status,
            'immutable_hash' => $version->immutable_hash,
            'effective_from' => $version->effective_from?->format('Y-m-d'),
            'effective_to' => $version->effective_to?->format('Y-m-d'),
            'names' => [
                'fr' => $version->name_fr,
                'en' => $version->name_en,
                'es' => $version->name_es,
                'ar' => $version->name_ar,
            ],
            'formula_human' => [
                'fr' => $version->formula_human_fr,
                'en' => $version->formula_human_en,
                'es' => $version->formula_human_es,
            ],
            'unit' => $version->unit,
            'precision' => $version->precision,
            'rounding_mode' => $version->rounding_mode,
            'allowed_filters' => $version->allowed_filters ?? [],
            'required_source_permissions' => $requiredSourcePermissions,
            'user_authorized_to_calculate' => $authorizedToCalculate,
            'period_version_conflict' => (bool) ($cand['period_version_conflict'] ?? false),
            'specificity_score' => $cand['tuple'],
            'matched_via' => $cand['match']['matched_via'] ?? 'unknown',
        ];
    }

    /**
     * @param array<int, string> $queryTokens
     * @return array<int, array<string, mixed>>
     */
    private function searchNotes(string $normalizedQuery, array $queryTokens, ?string $category): array
    {
        $notesQuery = AiBusinessKnowledgeNote::query()
            ->active()
            ->when($category !== null && trim($category) !== '', fn (Builder $q) => $q->where('category', trim($category)));

        $matched = [];
        foreach ($notesQuery->get() as $note) {
            $haystack = AiBusinessRuleAlias::normalizeAlias(implode(' ', array_filter([
                $note->code,
                $note->title_fr,
                $note->title_en,
                $note->title_es,
                $note->title_ar,
                $note->content_fr,
                $note->content_en,
                $note->content_es,
                $note->content_ar,
                is_array($note->keywords) ? implode(' ', $note->keywords) : '',
            ])));

            if ($normalizedQuery === '') {
                $score = 1;
            } elseif (str_contains($haystack, $normalizedQuery)) {
                $score = 100;
            } else {
                $hits = 0;
                foreach ($queryTokens as $token) {
                    if (str_contains($haystack, $token)) {
                        $hits++;
                    }
                }
                if ($hits === 0) {
                    continue;
                }
                $score = (int) round(($hits / max(1, count($queryTokens))) * 80);
            }

            $matched[] = [
                'note_id' => $note->id,
                'code' => $note->code,
                'category' => $note->category,
                'linked_rule_id' => $note->linked_rule_id,
                'titles' => [
                    'fr' => $note->title_fr,
                    'en' => $note->title_en,
                    'es' => $note->title_es,
                    'ar' => $note->title_ar,
                ],
                'contents' => [
                    'fr' => $note->content_fr,
                    'en' => $note->content_en,
                    'es' => $note->content_es,
                    'ar' => $note->content_ar,
                ],
                'score' => $score,
            ];
        }

        usort($matched, static function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];
            return $cmp !== 0 ? $cmp : strcmp((string) $a['code'], (string) $b['code']);
        });

        return $matched;
    }

    /**
     * @return array<int, string>
     */
    private function tokenize(string $normalized): array
    {
        if ($normalized === '') {
            return [];
        }

        $parts = preg_split('/[^\p{L}\p{N}_]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            if (mb_strlen($part, 'UTF-8') < 2) {
                continue;
            }
            if (in_array($part, self::STOP_WORDS, true)) {
                continue;
            }
            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    /**
     * @param array<int, string> $tokens
     */
    private function computeTokenCoverage(array $tokens, string $haystack): int
    {
        if (empty($tokens)) {
            return 100;
        }
        $hits = 0;
        foreach ($tokens as $token) {
            if (str_contains($haystack, $token)) {
                $hits++;
            }
        }

        return (int) round(($hits / count($tokens)) * 100);
    }
}
