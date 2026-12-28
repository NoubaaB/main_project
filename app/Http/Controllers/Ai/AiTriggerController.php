<?php

namespace App\Http\Controllers\Ai;

use App\Events\ModelChanged;
use App\Http\Controllers\Controller;
use App\Models\AiTrigger;
use App\Models\User;
use App\Services\Ai\Agent\AiSegmentPermissionGuard;
use App\Services\Ai\AiTriggerEvaluatorService;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\UnslothClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class AiTriggerController extends Controller
{
    private AiSegmentPermissionGuard $segmentGuard;

    public function __construct(
        private AiTriggerEvaluatorService $evaluator,
        private ErpSchemaInspector $schemaInspector,
        private DakhlaFiscalPromptBuilder $promptBuilder,
        private UnslothClient $lm,
        ?AiSegmentPermissionGuard $segmentGuard = null
    ) {
        $this->segmentGuard = $segmentGuard ?? app(AiSegmentPermissionGuard::class);
    }

    /**
     * List all AI triggers/watchers belonging strictly to the authenticated user (zero Super Admin cross-user leak).
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->segmentGuard->canViewTriggers($user)) {
            return $this->forbiddenTriggerResponse(
                AiSegmentPermissionGuard::PERM_TRIGGERS_VIEW,
                'You do not have explicit permission (ai.triggers.view) to view AI triggers.'
            );
        }

        $query = AiTrigger::query()
            ->forUser($user)
            ->orderByDesc('is_active')
            ->orderByDesc('id');

        $triggers = $query->get();
        $formatted = $triggers->map(fn (AiTrigger $t) => $this->evaluator->formatTriggerPayload($t))->values();

        return response()->json([
            'ok' => true,
            'triggers' => $formatted,
            'active_count' => $triggers->where('is_active', true)->count(),
            'total_fired_count' => (int) $triggers->sum('trigger_count'),
        ]);
    }

    /**
     * Create a new real-time AI Trigger from a structured payload or natural-language prompt.
     */
    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->segmentGuard->canCreateTriggers($user)) {
            return $this->forbiddenTriggerResponse(
                AiSegmentPermissionGuard::PERM_TRIGGERS_CREATE,
                'You do not have explicit permission (ai.triggers.create) to create AI triggers.'
            );
        }

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'natural_prompt' => 'nullable|string|max:2000',
            'target_table' => 'nullable|string|max:100',
            'table' => 'nullable|string|max:100',
            'metric_type' => 'nullable|string|max:32',
            'metric_column' => 'nullable|string|max:100',
            'scope' => 'nullable|string|max:32',
            'date_column' => 'nullable|string|max:100',
            'operator' => 'nullable|string|max:16',
            'threshold' => 'nullable|numeric',
            'filters' => 'nullable|array',
            'route_path' => 'nullable|string|max:255',
            'cooldown_minutes' => 'nullable|integer|min:0|max:43200',
            'is_active' => 'nullable|boolean',
            'unit' => 'nullable|string|max:32',
            'evaluate_now' => 'nullable|boolean',
        ]);

        $spec = $validated;
        $hasExplicitTable = !empty($spec['target_table']) || !empty($spec['table']);

        if (!$hasExplicitTable && !empty($validated['natural_prompt'])) {
            $extracted = $this->extractTriggerFromNaturalPrompt($user, (string) $validated['natural_prompt']);
            if ($extracted !== null) {
                $spec = array_merge($extracted, array_filter($validated, fn ($v) => $v !== null && $v !== ''));
            }
        }

        $evaluateNow = (bool) ($validated['evaluate_now'] ?? false);
        $result = $this->evaluator->parseAndCreateTrigger($user, $spec, $evaluateNow);

        if (empty($result['ok'])) {
            return response()->json($result, (int) ($result['status'] ?? 422));
        }

        $trigger = $result['trigger'];
        $this->broadcastTriggerChange($user, 'created', (int) $trigger['id'], $trigger);

        return response()->json([
            'ok' => true,
            'trigger' => $trigger,
            'evaluation' => $result['evaluation'] ?? null,
            'snackbar' => [
                'show' => true,
                'title' => 'AI Trigger Created',
                'subtitle' => $trigger['title'] ?? '',
                'table' => $trigger['target_table'] ?? '',
                'scope' => $trigger['scope'] ?? 'daily',
                'operator' => $trigger['operator'] ?? '>=',
                'threshold' => $trigger['threshold'] ?? 0,
                'actor_name' => $user->name,
                'timestamp' => now()->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * Update, pause, or resume an existing AI Trigger.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->segmentGuard->canEditTriggers($user)) {
            return $this->forbiddenTriggerResponse(
                AiSegmentPermissionGuard::PERM_TRIGGERS_EDIT,
                'You do not have explicit permission (ai.triggers.edit) to update AI triggers.'
            );
        }

        $trigger = AiTrigger::forUser($user)->find($id);
        if (!$trigger) {
            return response()->json(['ok' => false, 'message' => 'Trigger not found.'], 404);
        }

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|nullable|string|max:1000',
            'is_active' => 'sometimes|boolean',
            'threshold' => 'sometimes|numeric',
            'operator' => 'sometimes|string|in:>=,>,<=,<,==',
            'scope' => 'sometimes|string|in:daily,monthly,yearly,all_time',
            'cooldown_minutes' => 'sometimes|integer|min:0|max:43200',
            'filters' => 'sometimes|nullable|array',
        ]);

        if (array_key_exists('filters', $validated) && is_array($validated['filters'])) {
            $cols = Schema::hasTable($trigger->target_table) ? Schema::getColumnListing($trigger->target_table) : [];
            $cleanFilters = [];
            foreach ($validated['filters'] as $col => $val) {
                if (is_string($col) && in_array($col, $cols, true)) {
                    $cleanFilters[$col] = $val;
                }
            }
            $validated['filters'] = !empty($cleanFilters) ? $cleanFilters : null;
        }

        $shouldRecompute = array_key_exists('threshold', $validated)
            || array_key_exists('operator', $validated)
            || array_key_exists('scope', $validated)
            || array_key_exists('filters', $validated);

        $trigger->fill($validated);
        $trigger->save();

        if ($shouldRecompute && Schema::hasTable($trigger->target_table)) {
            $trigger->last_value = $this->evaluator->computeMetricValue($trigger);
            $trigger->last_evaluated_at = now();
            $trigger->save();
        }

        $formatted = $this->evaluator->formatTriggerPayload($trigger->fresh());
        $this->broadcastTriggerChange($user, 'updated', $trigger->id, $formatted);

        return response()->json([
            'ok' => true,
            'trigger' => $formatted,
            'snackbar' => [
                'show' => true,
                'title' => $trigger->is_active ? 'Trigger Activated' : 'Trigger Paused',
                'subtitle' => $trigger->title,
                'is_active' => (bool) $trigger->is_active,
                'actor_name' => $user->name,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Delete an AI Trigger and its execution logs.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->segmentGuard->canDeleteTriggers($user)) {
            return $this->forbiddenTriggerResponse(
                AiSegmentPermissionGuard::PERM_TRIGGERS_DELETE,
                'You do not have explicit permission (ai.triggers.delete) to delete AI triggers.'
            );
        }

        $trigger = AiTrigger::forUser($user)->find($id);
        if (!$trigger) {
            return response()->json(['ok' => false, 'message' => 'Trigger not found.'], 404);
        }

        $triggerId = (int) $trigger->id;
        $title = (string) $trigger->title;

        DB::transaction(function () use ($trigger): void {
            $trigger->delete();
        });

        $this->broadcastTriggerChange($user, 'deleted', $triggerId, ['id' => $triggerId, 'title' => $title]);

        return response()->json([
            'ok' => true,
            'deleted' => true,
            'id' => $triggerId,
            'message' => "Trigger '{$title}' deleted.",
            'snackbar' => [
                'show' => true,
                'title' => 'AI Trigger Deleted',
                'subtitle' => $title,
                'deleted_id' => $triggerId,
                'actor_name' => $user->name,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Manually evaluate a specific AI Trigger right now.
     */
    public function evaluate(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->segmentGuard->canEditTriggers($user)) {
            return $this->forbiddenTriggerResponse(
                AiSegmentPermissionGuard::PERM_TRIGGERS_EDIT,
                'You do not have explicit permission (ai.triggers.edit) to evaluate AI triggers.'
            );
        }

        $trigger = AiTrigger::forUser($user)->with('user.role')->find($id);
        if (!$trigger) {
            return response()->json(['ok' => false, 'message' => 'Trigger not found.'], 404);
        }

        $forceNotify = $request->boolean('force_notify', $request->boolean('force', false));
        $result = $this->evaluator->evaluateTrigger($trigger, $forceNotify);

        $fresh = $trigger->fresh();
        $formatted = $this->evaluator->formatTriggerPayload($fresh);

        $status = !empty($result['permission_denied']) ? 403 : (empty($result['ok']) ? 422 : 200);
        $measured = $result['measured_value'] ?? $formatted['last_value'] ?? 0;

        if (!isset($result['message'])) {
            $result['message'] = !empty($result['skipped'])
                ? "Trigger '{$fresh->title}' is paused."
                : "Evaluated '{$fresh->title}': {$measured} (threshold {$fresh->operator} {$fresh->threshold})";
        }

        return response()->json(array_merge($result, [
            'triggered' => (bool) ($result['matched'] ?? false),
            'trigger' => $formatted,
        ]), $status);
    }

    /**
     * Return recent execution & alert logs for an AI Trigger.
     */
    public function logs(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (!$this->segmentGuard->canViewTriggers($user)) {
            return $this->forbiddenTriggerResponse(
                AiSegmentPermissionGuard::PERM_TRIGGERS_VIEW,
                'You do not have explicit permission (ai.triggers.view) to view AI trigger logs.'
            );
        }

        $trigger = AiTrigger::forUser($user)->find($id);
        if (!$trigger) {
            return response()->json(['ok' => false, 'message' => 'Trigger not found.'], 404);
        }

        $limit = max(1, min(100, (int) $request->input('limit', 25)));
        $logs = $trigger->logs()
            ->orderByDesc('triggered_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn ($log) => [
                'id' => $log->id,
                'ai_trigger_id' => $log->ai_trigger_id,
                'measured_value' => $log->measured_value,
                'threshold' => $log->threshold,
                'matched' => (bool) $log->matched,
                'notification_id' => $log->notification_id,
                'message' => $log->message,
                'triggered_at' => $log->triggered_at?->toIso8601String(),
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'ok' => true,
            'trigger_id' => $trigger->id,
            'logs' => $logs,
        ]);
    }

    /**
     * Extract structured trigger specification from a natural-language request via the AI Engine.
     *
     * @return array<string, mixed>|null
     */
    private function extractTriggerFromNaturalPrompt(User $user, string $naturalPrompt): ?array
    {
        try {
            $prompts = $this->promptBuilder->buildTriggerExtractionPrompt($user, $naturalPrompt);
            $jsonResult = app(UnslothClient::class)->chatJson([
                ['role' => 'system', 'content' => $prompts['system']],
                ['role' => 'user', 'content' => $prompts['user']],
            ], $user->getDefaultAIModel(), ['thinking_mode' => 'off', 'temperature' => 0.1]);

            if (!empty($jsonResult['ok']) && is_array($jsonResult['data'])) {
                return $jsonResult['data'];
            }
        } catch (Throwable $e) {
            Log::warning('[AiTriggerController] Natural prompt extraction failed: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Broadcast trigger lifecycle changes to other tabs/sessions of the owning user.
     *
     * @param array<string, mixed> $payload
     */
    private function broadcastTriggerChange(User $user, string $action, int $triggerId, array $payload): void
    {
        try {
            broadcast(new ModelChanged(
                'AiTrigger',
                $action,
                $triggerId,
                $user->name,
                $payload,
                $user->id,
                AiSegmentPermissionGuard::PERM_TRIGGERS_VIEW,
                ['App.Models.User.' . $user->id]
            ))->toOthers();
        } catch (Throwable $e) {
            Log::warning('[AiTriggerController] Broadcast failed: ' . $e->getMessage());
        }
    }

    private function forbiddenTriggerResponse(string $requiredPermission, string $message): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'permission_denied' => true,
            'code' => 'permission_denied',
            'required_permission' => $requiredPermission,
            'message' => $message,
        ], 403);
    }
}
