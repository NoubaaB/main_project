<?php

namespace App\Http\Controllers;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\AiDatabaseService;
use App\Services\DakhlaAccountingPromptService;
use App\Services\LMStudioService;
use App\Services\MoroccanTaxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AIAssistantController extends Controller
{
    public function __construct(
        private LMStudioService $lmStudio,
        private AiDatabaseService $aiDb,
        private DakhlaAccountingPromptService $dakhlaPrompts,
        private MoroccanTaxService $taxService
    ) {
    }

    /**
     * GET /api/ai/models
     * Discover live LM Studio models, merge with qwen/qwen3.8-27b fallback,
     * and enforce User::isModelAllowed() permissions.
     */
    public function models(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $discovery = $this->lmStudio->listModels();
        $models = $discovery['models'];

        $filtered = array_values(array_filter($models, function (array $m) use ($user): bool {
            return $this->isModelAuthorizedForUser($user, $m['id']);
        }));

        // Ensure user always has at least their authorized fallback model
        if (empty($filtered)) {
            $fallbackId = $user->canSelectAIModel()
                ? $discovery['default_model']
                : $user->getDefaultAIModel();
            $filtered[] = [
                'id' => $fallbackId,
                'name' => $fallbackId,
                'tag' => 'Assigned Default',
                'provider' => 'lmstudio',
                'owned_by' => 'local',
                'is_default' => true,
                'is_embedding' => false,
                'supports_reasoning' => true,
            ];
        }

        $defaultModel = $this->resolveAuthorizedModel($user, null, array_column($filtered, 'id'))['model'];

        return response()->json([
            'models' => $filtered,
            'default_model' => $defaultModel,
            'can_select_model' => $user->canSelectAIModel(),
            'lmstudio_online' => $discovery['lmstudio_online'],
            'source' => $discovery['source'],
        ]);
    }

    /**
     * POST /api/ai/chat/stream
     * Live SSE streaming pipeline: meta -> stage -> sql -> thinking -> answer -> chart -> action -> done.
     */
    public function stream(Request $request): StreamedResponse|JsonResponse
    {
        $validated = $this->validateChatRequest($request);
        /** @var User $user */
        $user = $request->user();

        $discovery = $this->lmStudio->listModels();
        $liveIds = array_column($discovery['models'], 'id');
        $modelCheck = $this->resolveAuthorizedModel($user, $validated['model'] ?? null, $liveIds);
        if (!$modelCheck['allowed']) {
            return response()->json([
                'message' => $modelCheck['error'],
                'code' => 'model_not_allowed',
            ], 403);
        }

        $validated['resolved_model'] = $modelCheck['model'];

        return new StreamedResponse(function () use ($user, $validated) {
            if (!app()->runningUnitTests()) {
                if (function_exists('apache_setenv')) {
                    @apache_setenv('no-gzip', '1');
                }
                @ini_set('zlib.output_compression', '0');
                @ini_set('implicit_flush', '1');
                while (ob_get_level() > 0) {
                    @ob_end_flush();
                }
                ob_implicit_flush(true);
                @set_time_limit(0);
            }

            $emit = function (string $event, array $payload): void {
                echo "event: {$event}\n";
                echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
                if (!app()->runningUnitTests()) {
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    @flush();
                }
            };

            try {
                $this->runAssistantPipeline($user, $validated, true, $emit);
            } catch (Throwable $e) {
                Log::error('[AIAssistantController::stream] Error: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                ]);
                $emit('error', [
                    'message' => $e->getMessage(),
                    'code' => 'stream_error',
                    'recoverable' => false,
                ]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * POST /api/ai/chat
     * Non-streaming JSON endpoint using the exact same Dakhla + SQL + CRUD + Excel pipeline.
     */
    public function chat(Request $request): JsonResponse
    {
        $validated = $this->validateChatRequest($request);
        /** @var User $user */
        $user = $request->user();

        $discovery = $this->lmStudio->listModels();
        $liveIds = array_column($discovery['models'], 'id');
        $modelCheck = $this->resolveAuthorizedModel($user, $validated['model'] ?? null, $liveIds);
        if (!$modelCheck['allowed']) {
            return response()->json([
                'message' => $modelCheck['error'],
                'code' => 'model_not_allowed',
            ], 403);
        }

        $validated['resolved_model'] = $modelCheck['model'];

        try {
            $result = $this->runAssistantPipeline($user, $validated, false, function (): void {
                // Non-streaming JSON response uses the final assembled payload directly.
            });

            return response()->json($result, 200);
        } catch (Throwable $e) {
            Log::error('[AIAssistantController::chat] Error: ' . $e->getMessage());
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'chat_error',
            ], 502);
        }
    }

    /**
     * POST /api/ai/actions/execute
     * Execute a confirmed (or direct) CRUD operation via AiDatabaseService inside a DB transaction,
     * broadcasting ModelChanged and returning the Rule 5 Summary Snackbar payload.
     */
    public function executeAction(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $actionPayload = $request->input('action');
        if (!is_array($actionPayload)) {
            $actionPayload = $request->only(['type', 'action', 'operation', 'table', 'model', 'records', 'data', 'values', 'where', 'id', 'ids', 'summary', 'force']);
        }

        if (empty($actionPayload) || (empty($actionPayload['table']) && empty($actionPayload['model']))) {
            return response()->json([
                'success' => false,
                'title' => 'Invalid Action Payload',
                'message' => 'A valid action payload with table/model and operation type is required.',
            ], 422);
        }

        $result = $this->aiDb->executeCrudAction($user, $actionPayload);
        $messageId = $request->input('message_id');

        if ($messageId) {
            $msg = ChatMessage::forUser($user->id)->find($messageId);
            if ($msg) {
                $meta = is_array($msg->metadata) ? $msg->metadata : [];
                $existingAction = is_array($meta['action'] ?? null) ? $meta['action'] : $actionPayload;
                $existingAction['status'] = $result['success'] ? 'executed' : 'failed';
                $existingAction['execution_result'] = $result;
                $meta['action'] = $existingAction;
                $msg->metadata = $meta;
                $msg->save();
            }
        }

        $snackbar = [
            'show' => true,
            'action' => $result['action'],
            'broadcast_action' => $result['broadcast_action'] ?? null,
            'table' => $result['table'],
            'model' => $result['model'] ?? null,
            'record_id' => $result['record_id'],
            'record_ids' => $result['record_ids'] ?? [],
            'affected_count' => $result['affected_count'],
            'title' => $result['title'],
            'message' => $result['message'],
            'summary_fields' => $result['summary_fields'] ?? [],
        ];

        $responseBody = array_merge($result, [
            'record_data' => $result['records'][0] ?? [],
            'snackbar' => $snackbar,
        ]);

        if (!$result['success']) {
            $err = strtolower((string) ($result['error'] ?? $result['message'] ?? ''));
            $isAuthErr = str_contains($err, 'permission')
                || str_contains($err, 'privilege')
                || str_contains($err, 'not allow')
                || str_contains($err, 'disabled')
                || str_contains($err, 'protected');

            return response()->json($responseBody, $isAuthErr ? 403 : 422);
        }

        return response()->json($responseBody, 200);
    }

    /**
     * GET /api/ai/conversations
     */
    public function listConversations(Request $request): JsonResponse
    {
        $user = $request->user();
        $conversations = ChatConversation::forUser($user->id)
            ->recentFirst()
            ->withCount('messages')
            ->with('latestMessage')
            ->limit(100)
            ->get()
            ->map(fn (ChatConversation $c) => $this->formatConversation($c))
            ->values();

        return response()->json([
            'conversations' => $conversations,
        ]);
    }

    /**
     * POST /api/ai/conversations
     */
    public function createConversation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'summary' => 'nullable|string|max:1000',
        ]);

        $conversation = ChatConversation::create([
            'user_id' => $request->user()->id,
            'title' => !empty($data['title']) ? $data['title'] : 'New Conversation',
            'summary' => $data['summary'] ?? null,
            'last_message_at' => now(),
        ]);

        $conversation->loadCount('messages');

        return response()->json([
            'conversation' => $this->formatConversation($conversation),
        ], 201);
    }

    /**
     * GET /api/ai/conversations/{id}/messages
     */
    public function conversationMessages(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = ChatConversation::forUser($user->id)->find($id);

        if (!$conversation) {
            return response()->json(['message' => 'Conversation not found'], 404);
        }

        $perPage = max(1, min((int) $request->query('per_page', 50), 200));
        $beforeId = $request->query('before_id');

        $query = ChatMessage::forUser($user->id)
            ->forConversation($conversation->id)
            ->with('replyTo')
            ->orderByDesc('id');

        if ($beforeId) {
            $query->where('id', '<', (int) $beforeId);
        }

        $fetched = $query->limit($perPage + 1)->get();
        $hasMore = $fetched->count() > $perPage;
        if ($hasMore) {
            $fetched = $fetched->slice(0, $perPage);
        }

        $nextBeforeId = $hasMore ? $fetched->last()?->id : null;
        $chronological = $fetched->reverse()->values();

        return response()->json([
            'conversation' => $this->formatConversation($conversation),
            'messages' => $chronological->map(fn (ChatMessage $m) => $this->formatMessage($m))->values(),
            'has_more' => $hasMore,
            'next_before_id' => $nextBeforeId,
        ]);
    }

    /**
     * DELETE /api/ai/conversations/{id}
     */
    public function deleteConversation(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = ChatConversation::forUser($user->id)->find($id);

        if (!$conversation) {
            return response()->json(['message' => 'Conversation not found'], 404);
        }

        ChatMessage::forUser($user->id)->forConversation($conversation->id)->delete();
        $conversation->delete();

        return response()->json(['message' => 'Conversation deleted']);
    }

    /**
     * DELETE /api/ai/conversations
     */
    public function clearConversations(Request $request): JsonResponse
    {
        $user = $request->user();
        $convIds = ChatConversation::forUser($user->id)->pluck('id');

        if ($convIds->isNotEmpty()) {
            ChatMessage::forUser($user->id)->whereIn('conversation_id', $convIds)->delete();
        }
        ChatConversation::forUser($user->id)->delete();

        return response()->json(['message' => 'All conversations cleared']);
    }

    /**
     * GET /api/ai/conversations/{id}/export
     */
    public function exportConversation(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $conversation = ChatConversation::forUser($user->id)
            ->withCount('messages')
            ->find($id);

        if (!$conversation) {
            return response()->json(['message' => 'Conversation not found'], 404);
        }

        $messages = ChatMessage::forUser($user->id)
            ->forConversation($conversation->id)
            ->orderBy('id', 'asc')
            ->get()
            ->map(fn (ChatMessage $m) => $this->formatMessage($m))
            ->values();

        return response()->json([
            'version' => '1.0',
            'exported_at' => now()->toIso8601String(),
            'conversation' => $this->formatConversation($conversation),
            'messages' => $messages,
        ]);
    }

    /**
     * POST /api/ai/conversations/import
     */
    public function importConversation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'conversation' => 'nullable|array',
            'conversation.title' => 'nullable|string|max:255',
            'conversation.summary' => 'nullable|string|max:1000',
            'messages' => 'required|array|min:1',
            'messages.*.role' => 'required|string|in:user,agent,assistant,system',
            'messages.*.text' => 'nullable|string',
            'messages.*.content' => 'nullable|string',
            'messages.*.reasoning' => 'nullable',
            'messages.*.reaction' => 'nullable|in:like,dislike',
            'messages.*.file_name' => 'nullable|string|max:255',
            'messages.*.metadata' => 'nullable|array',
        ]);

        $user = $request->user();
        $convTitle = $data['conversation']['title'] ?? $data['title'] ?? 'Imported Conversation';
        $convSummary = $data['conversation']['summary'] ?? null;

        $conversation = ChatConversation::create([
            'user_id' => $user->id,
            'title' => $convTitle,
            'summary' => $convSummary,
            'last_message_at' => now(),
        ]);

        $importedCount = 0;
        foreach ($data['messages'] as $rawMsg) {
            $text = (string) ($rawMsg['text'] ?? $rawMsg['content'] ?? '');
            if ($text === '') {
                continue;
            }
            $role = in_array($rawMsg['role'], ['assistant', 'agent'], true)
                ? ChatMessage::ROLE_AGENT
                : $rawMsg['role'];

            $reasoning = $rawMsg['reasoning'] ?? null;
            if (is_array($reasoning)) {
                $reasoning = json_encode($reasoning, JSON_UNESCAPED_UNICODE);
            }

            ChatMessage::create([
                'user_id' => $user->id,
                'conversation_id' => $conversation->id,
                'role' => $role,
                'text' => $text,
                'reasoning' => is_string($reasoning) ? $reasoning : null,
                'reaction' => $rawMsg['reaction'] ?? null,
                'file_name' => $rawMsg['file_name'] ?? null,
                'metadata' => $rawMsg['metadata'] ?? null,
            ]);
            $importedCount++;
        }

        $conversation->loadCount('messages');

        return response()->json([
            'conversation' => $this->formatConversation($conversation),
            'messages_imported' => $importedCount,
        ], 201);
    }

    /**
     * DELETE /api/ai/messages/{id}
     */
    public function deleteMessage(Request $request, int $id): JsonResponse
    {
        $deleted = ChatMessage::forUser($request->user()->id)
            ->where('id', $id)
            ->delete();

        if ($deleted) {
            return response()->json(['message' => 'Message deleted']);
        }

        return response()->json(['message' => 'Message not found'], 404);
    }

    /**
     * POST /api/ai/messages/{id}/react
     */
    public function reactMessage(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'reaction' => 'nullable|in:like,dislike',
        ]);

        $msg = ChatMessage::forUser($request->user()->id)->find($id);
        if (!$msg) {
            return response()->json(['message' => 'Message not found'], 404);
        }

        $msg->reaction = $data['reaction'];
        $msg->save();

        return response()->json([
            'message' => 'Reaction updated',
            'reaction' => $msg->reaction,
        ]);
    }

    /**
     * Unified execution pipeline shared by /api/ai/chat/stream and /api/ai/chat.
     */
    private function runAssistantPipeline(
        User $user,
        array $validated,
        bool $streamMode,
        callable $emit
    ): array {
        $question = trim((string) $validated['message']);
        $model = (string) $validated['resolved_model'];
        $thinkingLevel = (string) ($validated['thinking_level'] ?? 'high');
        $theme = (string) ($validated['theme'] ?? 'dark');
        $locale = $this->detectLanguage($question, $validated['locale'] ?? null);
        $replyToId = !empty($validated['reply_to_id']) ? (int) $validated['reply_to_id'] : null;
        $autoExecute = (bool) ($validated['auto_execute'] ?? false);

        $this->lmStudio->setReasoningEffort($thinkingLevel);

        // 1. Resolve or create ChatConversation
        $conversation = null;
        if (!empty($validated['conversation_id'])) {
            $conversation = ChatConversation::forUser($user->id)->find((string) $validated['conversation_id']);
        }
        if (!$conversation) {
            $conversation = ChatConversation::create([
                'user_id' => $user->id,
                'title' => Str::limit(trim(preg_replace('/\s+/', ' ', $question)), 120, '...'),
                'last_message_at' => now(),
            ]);
        }

        // 2. Normalize optional Excel payload (excel_data or excel_files)
        $excelPayload = $this->normalizeExcelPayload(
            $validated['excel_data'] ?? null,
            $validated['excel_files'] ?? null
        );
        $excelFilename = $excelPayload['filename'] ?? null;

        // 3. Persist User Message
        $userMsg = ChatMessage::create([
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'role' => ChatMessage::ROLE_USER,
            'text' => $question,
            'reply_to_id' => $replyToId,
            'file_name' => $excelFilename,
            'metadata' => array_filter([
                'theme' => $theme,
                'locale' => $locale,
                'excel_filename' => $excelFilename,
                'excel_row_count' => $excelPayload['rowCount'] ?? null,
            ], fn ($v) => $v !== null),
        ]);
        $conversation->touchLastMessage($question);

        $fiscal = $this->taxService->getCompanyFiscalContext();
        $prelimVisualIntent = $this->classifyVisualIntent($question, [], $excelPayload, null);
        $requestedChartCount = $this->detectRequestedChartCount($question, $prelimVisualIntent);
        $prelimExpectChart = $prelimVisualIntent === 'prefer_chart' && $this->hasChartableData([], $excelPayload);

        $metaPayload = [
            'conversation_id' => $conversation->id,
            'conversation_title' => $conversation->title,
            'user_message_id' => $userMsg->id,
            'model' => $model,
            'thinking_level' => $thinkingLevel,
            'locale' => $locale,
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'default_tva_rate' => (float) $fiscal['default_tva_rate'],
            'dakhla_zero_tva' => !$fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'fiscal_context' => $fiscal,
            'visual_intent' => $prelimVisualIntent,
            'expect_chart' => $prelimExpectChart,
            'expected_chart_count' => $prelimExpectChart ? max(1, $requestedChartCount) : 0,
        ];
        $emit('meta', $metaPayload);

        // 4. Analyze Excel if attached
        $excelStatsSummary = null;
        if ($excelPayload !== null) {
            $emit('stage', [
                'stage' => 'analyzing_excel',
                'label' => $this->stageLabel('analyzing_excel', $locale),
            ]);
            $excelPayload = $this->enrichExcelAnalytics($excelPayload);
            $excelStatsSummary = $this->buildExcelContextSnippet($excelPayload);
        }

        // 5. Inspect user CRUD authorization and detect explicit write intent
        $allowedCrudMap = $this->aiDb->getAllowedCrudTablesForUser($user);
        $canCrud = !empty($allowedCrudMap);
        $actionProposal = null;

        if ($canCrud && $this->looksLikeCrudRequest($question)) {
            $emit('stage', [
                'stage' => 'analyzing',
                'label' => $this->stageLabel('analyzing', $locale),
            ]);

            $actionProposal = $this->detectAndValidateCrudIntent(
                $user,
                $question,
                $allowedCrudMap,
                $model,
                $autoExecute
            );

            if ($actionProposal !== null) {
                $emit('action', $actionProposal);
            }
        }

        // 6. Generate & Execute verified MySQL SELECT query (single or multi-query decomposition)
        $sqlQuery = null;
        $sqlRows = [];
        $sqlError = null;
        $sqlDatasets = [];
        $focusedSchema = $this->aiDb->getFocusedSqlSchemaPrompt($question);
        $sqlRequestedCharts = $prelimVisualIntent !== 'none'
            ? $requestedChartCount
            : $this->detectRequestedChartCount($question, 'auto');

        $needsDatabase = $this->shouldQueryDatabase($question, $excelPayload !== null, $actionProposal !== null);
        if ($needsDatabase) {
            $emit('stage', [
                'stage' => 'querying',
                'label' => $this->stageLabel('querying', $locale),
            ]);

            [$sqlQuery, $sqlRows, $sqlError, $sqlDatasets] = $this->runDatabaseQueryLoop(
                $question,
                $focusedSchema,
                $model,
                $fiscal,
                $sqlRequestedCharts
            );

            if ($sqlQuery !== null || !empty($sqlDatasets)) {
                $emit('sql', [
                    'sqlQuery' => $sqlQuery,
                    'dataFound' => !empty($sqlRows) || !empty($sqlDatasets),
                    'rowCount' => count($sqlRows),
                    'datasetCount' => count($sqlDatasets),
                    'datasets' => !empty($sqlDatasets) ? $this->summarizeSqlDatasets($sqlDatasets) : [],
                    'previewRows' => array_slice($sqlRows, 0, 10),
                    'error' => $sqlError,
                ]);
            }
        }

        $visualIntent = $this->classifyVisualIntent($question, $sqlRows, $excelPayload, $actionProposal, $sqlQuery, $sqlDatasets);
        $requestedChartCount = $this->detectRequestedChartCount($question, $visualIntent);
        $expectChart = $this->computeExpectChart($visualIntent, $question, $sqlQuery, $sqlRows, $excelPayload, $sqlDatasets);
        $expectedChartCount = $expectChart ? max(1, $requestedChartCount) : 0;

        // 7. Stream or synthesize final grounded answer via LM Studio
        $emit('stage', [
            'stage' => 'synthesizing',
            'label' => $this->stageLabel('synthesizing', $locale, $fiscal),
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'visual_intent' => $visualIntent,
            'expect_chart' => $expectChart,
            'expected_chart_count' => $expectedChartCount,
        ]);

        $synthesisSchema = $this->selectCompactSynthesisSchema(
            $question,
            $sqlQuery,
            $canCrud ? array_keys($allowedCrudMap) : []
        );

        $systemPrompt = $this->dakhlaPrompts->buildChatSystemPrompt([
            'language' => $locale,
            'theme' => $theme,
            'can_crud' => $canCrud,
            'allowed_tables' => array_keys($allowedCrudMap),
            'schema_prompt' => $synthesisSchema,
            'has_excel' => $excelPayload !== null,
            'visual_intent' => $visualIntent,
            'expected_chart_count' => $expectedChartCount,
            'fiscal_context' => $fiscal,
        ]);

        $messages = $this->buildLmConversationMessages(
            $systemPrompt,
            $conversation->id,
            $user->id,
            $userMsg->id,
            $question,
            $sqlQuery,
            $sqlRows,
            $sqlError,
            $excelPayload,
            $excelStatsSummary,
            $actionProposal,
            $locale,
            $sqlDatasets
        );

        // Stream tokens live (and suppress raw fenced chart-spec / action-proposal blocks from answer stream)
        $chartSpec = null;
        $rawAnswer = '';
        $thinkingText = '';
        $thinkingTime = 0.0;
        $totalTime = 0.0;
        $usedModel = $model;
        $synthesisMaxTokens = $requestedChartCount >= 2 ? 8192 : 4096;

        if ($streamMode) {
            $streamResult = $this->streamWithStructuredBlockFilter(
                $messages,
                [
                    'model' => $model,
                    'reasoning_effort' => $thinkingLevel,
                    'temperature' => 0.25,
                    'max_tokens' => $synthesisMaxTokens,
                ],
                function (string $delta, float $elapsedSec) use ($emit): void {
                    $emit('thinking', [
                        'delta' => $delta,
                        'elapsed_ms' => (int) round($elapsedSec * 1000),
                    ]);
                },
                function (string $answerDelta) use ($emit): void {
                    $emit('answer', ['delta' => $answerDelta]);
                }
            );

            $rawAnswer = $streamResult['content'];
            $thinkingText = $streamResult['reasoning'];
            $thinkingTime = $streamResult['thinking_time'];
            $totalTime = $streamResult['total_time'];
            $usedModel = $streamResult['model'];
        } else {
            $syncResult = $this->lmStudio->chat($messages, [
                'model' => $model,
                'reasoning_effort' => $thinkingLevel,
                'temperature' => 0.25,
                'max_tokens' => $synthesisMaxTokens,
            ]);

            $rawAnswer = $syncResult['content'];
            $thinkingText = $syncResult['reasoning'];
            $thinkingTime = $syncResult['duration'];
            $totalTime = $syncResult['duration'];
            $usedModel = $syncResult['model'];
        }

        // 8. Extract ALL fenced chart-spec / action-proposal blocks emitted by LM Studio
        [$cleanAnswer, $extractedCharts, $extractedAction] = $this->extractStructuredBlocks($rawAnswer);

        $charts = [];
        if ($visualIntent !== 'none') {
            foreach ($extractedCharts as $rawSpec) {
                $candidate = $this->normalizeChartSpec($rawSpec, $fiscal);
                if ($candidate !== null && !$this->isDegenerateChartSpec($candidate)) {
                    $charts[] = $candidate;
                }
            }

            if (empty($charts) && $expectChart && count($sqlDatasets) >= 2) {
                $charts = $this->autoSynthesizeMultiCharts(
                    $question,
                    $sqlDatasets,
                    $locale,
                    $fiscal,
                    max(2, min(4, $requestedChartCount ?: count($sqlDatasets)))
                );
            }

            if (empty($charts) && $this->shouldAutoSynthesizeChart($question, $sqlRows, $excelPayload, $visualIntent, $sqlQuery, $sqlDatasets)) {
                $fallbackChart = $this->autoSynthesizeChart($question, $sqlRows, $excelPayload, $locale, $fiscal);
                if ($fallbackChart !== null && !$this->isDegenerateChartSpec($fallbackChart)) {
                    $charts[] = $fallbackChart;
                }
            }
        }

        $chartSpec = $charts[0] ?? null;
        if (!empty($charts)) {
            $emit('charts', ['charts' => $charts]);
            $emit('chart', $chartSpec);
        }

        if (($actionProposal === null || !($actionProposal['valid'] ?? false)) && $extractedAction !== null && $canCrud) {
            $candidate = $this->validateOrExecuteAction($user, $extractedAction, $autoExecute);
            if ($candidate !== null && (($candidate['valid'] ?? false) || $actionProposal === null)) {
                $actionProposal = $candidate;
                $emit('action', $actionProposal);
            }
        }

        // 9. Persist assistant ChatMessage & emit done
        $metadata = [
            'model' => $usedModel,
            'thinking_level' => $thinkingLevel,
            'thinking_time' => $thinkingTime,
            'total_time' => $totalTime,
            'sqlQuery' => $sqlQuery,
            'sqlDatasets' => !empty($sqlDatasets) ? $this->summarizeSqlDatasets($sqlDatasets) : [],
            'dataFound' => !empty($sqlRows) || !empty($sqlDatasets),
            'rowCount' => count($sqlRows),
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'default_tva_rate' => (float) $fiscal['default_tva_rate'],
            'dakhla_zero_tva' => !$fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'fiscal_context' => $fiscal,
            'visual_intent' => $visualIntent,
            'expect_chart' => $expectChart,
            'expected_chart_count' => $expectedChartCount,
            'chart' => $chartSpec,
            'charts' => $charts,
            'action' => $actionProposal,
            'excel_filename' => $excelFilename,
        ];

        $assistantMsg = ChatMessage::create([
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'role' => ChatMessage::ROLE_AGENT,
            'text' => $cleanAnswer !== '' ? $cleanAnswer : $rawAnswer,
            'reasoning' => $thinkingText !== '' ? $thinkingText : null,
            'reply_to_id' => $userMsg->id,
            'metadata' => $metadata,
        ]);

        $conversation->touchLastMessage();

        $donePayload = [
            'conversation_id' => $conversation->id,
            'message' => $this->formatMessage($assistantMsg),
            'reasoning' => $assistantMsg->reasoning,
            'thinking_time' => $thinkingTime,
            'metadata' => $metadata,
            'answer' => $assistantMsg->text,
            'sqlQuery' => $sqlQuery,
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'default_tva_rate' => (float) $fiscal['default_tva_rate'],
            'dakhla_zero_tva' => !$fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'fiscal_context' => $fiscal,
            'chart' => $chartSpec,
            'charts' => $charts,
            'action' => $actionProposal,
            'model' => $usedModel,
        ];

        $emit('done', $donePayload);

        return $donePayload;
    }

    /**
     * Stream via LMStudioService while intercepting ```chart-spec ... ```, ```action-proposal ... ```,
     * and structured ```json / bare ``` chart/action JSON blocks so raw JSON does not pollute
     * the live Markdown answer stream.
     */
    private function streamWithStructuredBlockFilter(
        array $messages,
        array $options,
        callable $onThinking,
        callable $onAnswer
    ): array {
        $rawCollected = '';
        $pending = '';
        // null | 'strict' (chart-spec / action-proposal) | 'inspect' (```json or bare ```\n{)
        $fenceMode = null;
        $fenceHeader = '';
        $fenceBody = '';

        $flushVisible = function (string $text) use ($onAnswer): void {
            if ($text !== '') {
                $onAnswer($text);
            }
        };

        $result = $this->lmStudio->streamChat(
            $messages,
            $options,
            $onThinking,
            function (string $delta) use (
                &$rawCollected,
                &$pending,
                &$fenceMode,
                &$fenceHeader,
                &$fenceBody,
                $flushVisible
            ): void {
                $rawCollected .= $delta;
                $pending .= $delta;

                while ($pending !== '') {
                    if ($fenceMode !== null) {
                        $closePos = strpos($pending, '```');
                        if ($closePos !== false) {
                            $fenceBody .= substr($pending, 0, $closePos);
                            $pending = substr($pending, $closePos + 3);

                            if ($fenceMode === 'inspect') {
                                $decoded = $this->lmStudio->decodeJsonObject($fenceBody);
                                $isStructured = is_array($decoded)
                                    && ($this->isChartSpecPayload($decoded) || $this->isActionProposalPayload($decoded));

                                if (!$isStructured) {
                                    $flushVisible($fenceHeader . $fenceBody . '```');
                                } else {
                                    $pending = ltrim($pending, "\r\n");
                                }
                            } else {
                                $pending = ltrim($pending, "\r\n");
                            }

                            $fenceMode = null;
                            $fenceHeader = '';
                            $fenceBody = '';
                            continue;
                        }

                        // Keep last 2 chars in $pending in case closing ``` straddles chunks
                        if (strlen($pending) > 2) {
                            $fenceBody .= substr($pending, 0, -2);
                            $pending = substr($pending, -2);
                        }

                        // Safety valve: if an inspectable fence exceeds 64KB without closing, flush it as normal code
                        if ($fenceMode === 'inspect' && strlen($fenceBody) > 65536) {
                            $flushVisible($fenceHeader . $fenceBody . $pending);
                            $fenceMode = null;
                            $fenceHeader = '';
                            $fenceBody = '';
                            $pending = '';
                        }
                        break;
                    }

                    // 1. Strict structured fences: ```chart-spec or ```action-proposal
                    if (preg_match('/```(?:chart-spec|action-proposal)\b/i', $pending, $m, PREG_OFFSET_CAPTURE)) {
                        $offset = $m[0][1];
                        $flushVisible(substr($pending, 0, $offset));
                        $fenceMode = 'strict';
                        $fenceHeader = $m[0][0];
                        $fenceBody = '';
                        $pending = substr($pending, $offset + strlen($m[0][0]));
                        continue;
                    }

                    // 2. ```json fence (wait until closing ``` to determine whether it is chart/action JSON)
                    if (preg_match('/```json\b/i', $pending, $m, PREG_OFFSET_CAPTURE)) {
                        $offset = $m[0][1];
                        $flushVisible(substr($pending, 0, $offset));
                        $fenceMode = 'inspect';
                        $fenceHeader = $m[0][0];
                        $fenceBody = '';
                        $pending = substr($pending, $offset + strlen($m[0][0]));
                        continue;
                    }

                    // 3. Bare ``` fence: inspect only when the first non-whitespace char inside is '{' or '['
                    if (preg_match('/```(?=[ \t]*\r?\n[ \t]*\S)/', $pending, $m, PREG_OFFSET_CAPTURE)) {
                        $offset = $m[0][1];
                        $afterTicks = substr($pending, $offset + 3);
                        if (preg_match('/^[ \t]*\r?\n[ \t]*[\{\[]/', $afterTicks)) {
                            $flushVisible(substr($pending, 0, $offset));
                            $fenceMode = 'inspect';
                            $fenceHeader = '```';
                            $fenceBody = '';
                            $pending = $afterTicks;
                            continue;
                        }
                    }

                    // Hold back trailing partial fence opener across chunk boundaries (e.g. ```, ```chart-, ```json, ```\n  )
                    if (preg_match('/`{1,3}(?:[a-z-]*|[ \t]*\r?\n?[ \t]*)$/i', $pending, $tailMatch, PREG_OFFSET_CAPTURE)) {
                        $tailOffset = $tailMatch[0][1];
                        $tail = $tailMatch[0][0];
                        if (strlen($tail) <= 28) {
                            $flushVisible(substr($pending, 0, $tailOffset));
                            $pending = $tail;
                            break;
                        }
                    }

                    $flushVisible($pending);
                    $pending = '';
                    break;
                }
            }
        );

        if ($fenceMode === 'inspect') {
            $remainingBody = $fenceBody . $pending;
            $decoded = $this->lmStudio->decodeJsonObject($remainingBody);
            $isStructured = is_array($decoded)
                && ($this->isChartSpecPayload($decoded) || $this->isActionProposalPayload($decoded));
            if (!$isStructured) {
                $flushVisible($fenceHeader . $remainingBody);
            }
        } elseif ($fenceMode === null && $pending !== '') {
            $flushVisible($pending);
        }

        $result['content'] = $rawCollected !== '' ? $rawCollected : ($result['content'] ?? '');
        return $result;
    }

    /**
     * Determine whether multi-query SQL decomposition should split a multi-chart/dashboard
     * request into 2-4 crisp independent queries rather than one giant UNION query.
     */
    private function shouldUseMultiQuerySql(string $question, int $requestedChartCount): bool
    {
        if ($requestedChartCount >= 2) {
            return true;
        }

        return (bool) preg_match(
            '/\b(multi[- ]?(?:chart|query|angle|dimension)|dashboards?|tableau(?:x)?\s+de\s+bord|comprehensive|all\s+operations|toutes\s+les\s+op[eé]rations|analyse\s+compl[eè]te|vue\s+d\'ensemble)\b/ui',
            $question
        );
    }

    /**
     * Summarize executed multi-SQL datasets cleanly for SSE sql events and message metadata.
     *
     * @return array<int, array<string, mixed>>
     */
    private function summarizeSqlDatasets(array $datasets): array
    {
        return array_values(array_map(fn (array $ds): array => [
            'key' => (string) ($ds['key'] ?? ''),
            'title' => (string) ($ds['title'] ?? ''),
            'row_count' => (int) ($ds['row_count'] ?? 0),
            'success' => (bool) ($ds['success'] ?? false),
            'error' => $ds['error'] ?? null,
        ], $datasets));
    }

    /**
     * Generate SQL via LM Studio (single SELECT or 2-4 decomposed queries for multi-charts),
     * validate with AiDatabaseService, execute read-only, and auto-repair failed queries.
     *
     * @return array{
     *   0: ?string,
     *   1: array<int, array<string, mixed>>,
     *   2: ?string,
     *   3: array<string, array<string, mixed>>
     * }
     */
    private function runDatabaseQueryLoop(
        string $question,
        string $schemaPrompt,
        string $model,
        ?array $fiscal = null,
        int $requestedChartCount = 1
    ): array {
        $fiscal = $fiscal ?? $this->taxService->getCompanyFiscalContext();

        if ($this->shouldUseMultiQuerySql($question, $requestedChartCount)) {
            $multiSqlSystem = $this->dakhlaPrompts->buildMultiSqlGenerationSystemPrompt($schemaPrompt, [
                'fiscal_context' => $fiscal,
                'query_count' => max(2, min(4, $requestedChartCount >= 2 ? $requestedChartCount : 4)),
                'expected_chart_count' => $requestedChartCount,
            ]);

            $chatResult = $this->lmStudio->chat([
                ['role' => 'system', 'content' => $multiSqlSystem],
                ['role' => 'user', 'content' => $question],
            ], [
                'model' => $model,
                'temperature' => 0.1,
                'max_tokens' => 4096,
                'reasoning_effort' => 'low',
            ]);

            $parsed = $this->lmStudio->decodeJsonObject($chatResult['content']);
            $rawItems = [];
            if (is_array($parsed)) {
                if (is_array($parsed['queries'] ?? null)) {
                    $rawItems = $parsed['queries'];
                } elseif (array_is_list($parsed) && isset($parsed[0]['sql'])) {
                    $rawItems = $parsed;
                }
            }

            $validItems = array_values(array_filter(
                $rawItems,
                fn ($item) => is_array($item) && trim((string) ($item['sql'] ?? ($item['query'] ?? ''))) !== ''
            ));

            if (!empty($validItems)) {
                if (
                    count($validItems) === 1
                    && preg_match('/\bno_db_query_needed\b/i', (string) ($validItems[0]['sql'] ?? $validItems[0]['query'] ?? ''))
                ) {
                    return [null, [], null, []];
                }

                $multi = $this->aiDb->executeMultiSelectQueries($validItems, 60);
                $datasets = $multi['datasets'] ?? [];
                $failed = $multi['failed_queries'] ?? [];

                // Retry up to 2 failed datasets individually using focused single-SQL generation
                if (!empty($failed) && count($failed) <= 2) {
                    $singleSqlSystem = $this->dakhlaPrompts->buildSqlGenerationSystemPrompt($schemaPrompt, [
                        'fiscal_context' => $fiscal,
                    ]);

                    foreach ($failed as $fail) {
                        $failedKey = (string) ($fail['key'] ?? '');
                        if ($failedKey === '' || !isset($datasets[$failedKey])) {
                            continue;
                        }

                        $retryPrompt = "The previous SQL query (dataset '{$failedKey}': {$fail['title']}) failed with error:\n{$fail['error']}\n\n"
                            . "Faulty SQL:\n{$fail['sql']}\n\n"
                            . "Original user question:\n{$question}\n\n"
                            . "Return ONLY one corrected raw SELECT query for '{$fail['title']}':";

                        $corrected = $this->lmStudio->generateSQL($singleSqlSystem, $retryPrompt, [
                            'model' => $model,
                            'reasoning_effort' => 'low',
                        ]);

                        if ($corrected) {
                            $retryExec = $this->aiDb->executeSelectQuery($corrected, 60);
                            $effectiveSql = $retryExec['sql'] !== '' ? $retryExec['sql'] : $corrected;
                            $datasets[$failedKey] = [
                                'key' => $failedKey,
                                'title' => (string) ($fail['title'] ?? $datasets[$failedKey]['title']),
                                'sql' => $effectiveSql,
                                'row_count' => (int) ($retryExec['row_count'] ?? 0),
                                'columns' => $retryExec['columns'] ?? [],
                                'execution_ms' => (float) ($retryExec['execution_ms'] ?? 0.0),
                                'rows' => $retryExec['rows'] ?? [],
                                'error' => $retryExec['error'] ?? null,
                                'success' => (bool) ($retryExec['success'] ?? false),
                            ];
                        }
                    }
                }

                $combinedSuccessParts = [];
                $combinedAttemptedParts = [];
                $flattenedRows = [];
                $errors = [];
                $sentinelOnly = true;

                foreach ($datasets as $key => $ds) {
                    $dsRows = is_array($ds['rows'] ?? null) ? $ds['rows'] : [];
                    if (!empty($ds['success']) && $this->isNoDbSentinel($dsRows)) {
                        unset($datasets[$key]);
                        continue;
                    }
                    $sentinelOnly = false;

                    $commented = "-- [{$key}] {$ds['title']}\n" . rtrim((string) ($ds['sql'] ?? ''), ';') . ';';
                    $combinedAttemptedParts[] = $commented;

                    if (!empty($ds['success'])) {
                        $combinedSuccessParts[] = $commented;
                        foreach ($dsRows as $row) {
                            if (count($flattenedRows) < 120) {
                                $flattenedRows[] = $row;
                            }
                        }
                    } elseif (!empty($ds['error'])) {
                        $errors[] = "[{$key}] {$ds['error']}";
                    }
                }

                if (empty($datasets) && $sentinelOnly) {
                    return [null, [], null, []];
                }

                $combinedSql = implode("\n\n", !empty($combinedSuccessParts) ? $combinedSuccessParts : $combinedAttemptedParts);
                $overallError = empty($combinedSuccessParts) && !empty($errors) ? implode(' | ', $errors) : null;

                return [$combinedSql !== '' ? $combinedSql : null, $flattenedRows, $overallError, $datasets];
            }

            // Graceful fallback: if model output clean raw SQL instead of JSON wrapper, execute directly
            $prefetchedSql = $this->lmStudio->cleanSQL($chatResult['content']);
            if ($prefetchedSql && preg_match('/^(SELECT|WITH)\b/i', $prefetchedSql)) {
                return $this->executeSingleSqlFlow($question, $schemaPrompt, $model, $fiscal, $prefetchedSql);
            }

            return $this->executeSingleSqlFlow($question, $schemaPrompt, $model, $fiscal);
        }

        return $this->executeSingleSqlFlow($question, $schemaPrompt, $model, $fiscal);
    }

    /**
     * Execute a single SELECT query with one automatic SQL error self-correction retry.
     *
     * @return array{0: ?string, 1: array<int, array<string, mixed>>, 2: ?string, 3: array<string, array<string, mixed>>}
     */
    private function executeSingleSqlFlow(
        string $question,
        string $schemaPrompt,
        string $model,
        array $fiscal,
        ?string $prefetchedSql = null
    ): array {
        $sqlSystem = $this->dakhlaPrompts->buildSqlGenerationSystemPrompt($schemaPrompt, [
            'fiscal_context' => $fiscal,
        ]);
        $rawSql = $prefetchedSql ?? $this->lmStudio->generateSQL($sqlSystem, $question, [
            'model' => $model,
            'reasoning_effort' => 'low',
        ]);

        if (!$rawSql) {
            return [null, [], null, []];
        }

        $exec = $this->aiDb->executeSelectQuery($rawSql);
        $finalSql = $exec['sql'] ?: $rawSql;

        // Treat sentinel query as "no DB lookup needed"
        if ($exec['success'] && $this->isNoDbSentinel($exec['rows'])) {
            return [null, [], null, []];
        }

        // One-pass self-correction if MySQL/SQLite returned an execution error
        if (!$exec['success'] && !empty($exec['error'])) {
            $retryPrompt = "The previous SQL query failed with error:\n{$exec['error']}\n\n"
                . "Faulty SQL:\n{$finalSql}\n\n"
                . "Original user question:\n{$question}\n\n"
                . "Return ONLY the corrected raw SELECT query:";

            $corrected = $this->lmStudio->generateSQL($sqlSystem, $retryPrompt, [
                'model' => $model,
                'reasoning_effort' => 'low',
            ]);

            if ($corrected) {
                $retryExec = $this->aiDb->executeSelectQuery($corrected);
                $finalSql = $retryExec['sql'] ?: $corrected;
                if ($retryExec['success']) {
                    if ($this->isNoDbSentinel($retryExec['rows'])) {
                        return [null, [], null, []];
                    }
                    return [$finalSql, $retryExec['rows'], null, []];
                }
                return [$finalSql, [], $retryExec['error'], []];
            }
        }

        return [$finalSql, $exec['rows'] ?? [], $exec['error'] ?? null, []];
    }

    private function isNoDbSentinel(array $rows): bool
    {
        return count($rows) === 1 && array_key_exists('no_db_query_needed', $rows[0]);
    }

    private function detectAndValidateCrudIntent(
        User $user,
        string $question,
        array $allowedCrudMap,
        string $model,
        bool $autoExecute
    ): ?array {
        $allowedTables = array_keys($allowedCrudMap);
        $crudSchema = $this->aiDb->getSchemaForTables($this->guessRelevantTables($question, $allowedTables));
        $crudPrompt = $this->dakhlaPrompts->buildCrudIntentSystemPrompt($crudSchema, $allowedTables);

        try {
            $parsed = $this->lmStudio->chatJson($crudPrompt, $question, [
                'model' => $model,
                'reasoning_effort' => 'low',
            ]);
        } catch (Throwable $e) {
            Log::warning('[AIAssistantController] CRUD intent parse skipped: ' . $e->getMessage());
            return null;
        }

        if (!is_array($parsed)) {
            return null;
        }

        $intent = strtolower((string) ($parsed['intent'] ?? $parsed['action'] ?? $parsed['type'] ?? 'read'));
        if (!in_array($intent, ['insert', 'update', 'delete'], true)) {
            return null;
        }

        return $this->validateOrExecuteAction($user, $parsed, $autoExecute);
    }

    private function validateOrExecuteAction(User $user, array $rawProposal, bool $autoExecute): ?array
    {
        if (empty($rawProposal['action'])) {
            $rawProposal['action'] = (string) ($rawProposal['type'] ?? $rawProposal['operation'] ?? $rawProposal['intent'] ?? '');
        }

        $validation = $this->aiDb->validateCrudProposal($user, $rawProposal);
        $norm = $validation['normalized'] ?? [];

        $type = $norm['action'] ?? strtolower((string) ($rawProposal['action'] ?? $rawProposal['type'] ?? $rawProposal['intent'] ?? ''));
        if (!in_array($type, ['insert', 'update', 'delete'], true)) {
            return null;
        }

        $table = $norm['table'] ?? (string) ($rawProposal['table'] ?? '');
        $model = $norm['config']['model'] ?? Str::studly(Str::singular($table));
        $records = $norm['records'] ?? ($rawProposal['records'] ?? (isset($rawProposal['data']) ? [$rawProposal['data']] : []));
        $where = $norm['where'] ?? ($rawProposal['where'] ?? []);
        $summary = (string) ($rawProposal['summary'] ?? ucfirst($type) . " on {$table}");

        $actionCard = [
            'id' => 'act_' . Str::uuid()->toString(),
            'type' => $type,
            'table' => $table,
            'model' => $model,
            'records' => is_array($records) ? array_values($records) : [],
            'data' => $norm['data'] ?? ($rawProposal['data'] ?? null),
            'where' => is_array($where) ? $where : [],
            'summary' => $summary,
            'requires_confirmation' => true,
            'valid' => (bool) ($validation['valid'] ?? false),
            'validation_error' => $validation['error'] ?? null,
            'status' => ($validation['valid'] ?? false) ? 'pending' : 'invalid',
            'execution_result' => null,
        ];

        if ($autoExecute && ($validation['valid'] ?? false)) {
            $execResult = $this->aiDb->executeCrudAction($user, $rawProposal);
            $actionCard['status'] = $execResult['success'] ? 'executed' : 'failed';
            $actionCard['requires_confirmation'] = false;
            $actionCard['execution_result'] = $execResult;
        }

        return $actionCard;
    }

    private function validateChatRequest(Request $request): array
    {
        return $request->validate([
            'message' => 'required|string|max:20000',
            'conversation_id' => 'nullable|string|max:64',
            'model' => 'nullable|string|max:150',
            'thinking_level' => 'nullable|string|in:low,medium,high',
            'locale' => 'nullable|string|max:10',
            'theme' => 'nullable|string|in:light,dark',
            'reply_to_id' => 'nullable|integer',
            'excel_data' => 'nullable|array',
            'excel_files' => 'nullable|array',
            'auto_execute' => 'nullable|boolean',
        ]);
    }

    private function isModelAuthorizedForUser(User $user, string $modelId): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (!$user->canSelectAIModel()) {
            return $user->isModelAllowed($modelId);
        }

        // If user or role explicitly defines allowed_ai_models, enforce User::isModelAllowed()
        $hasExplicitUserList = !empty($user->allowed_ai_models) && is_array($user->allowed_ai_models);
        $hasExplicitRoleList = $user->role && !empty($user->role->allowed_ai_models) && is_array($user->role->allowed_ai_models);

        if ($hasExplicitUserList || $hasExplicitRoleList) {
            return $user->isModelAllowed($modelId);
        }

        // Unrestricted users with ai model selection enabled may use live LM Studio models + allowed list
        return true;
    }

    /**
     * @return array{allowed: bool, model: string, error: ?string}
     */
    private function resolveAuthorizedModel(User $user, ?string $requestedModel, array $liveIds): array
    {
        $lmDefault = $this->lmStudio->getDefaultModel();

        if ($requestedModel === null || trim($requestedModel) === '') {
            $userDefault = $user->getDefaultAIModel();
            if ($userDefault !== '' && (in_array($userDefault, $liveIds, true) || $userDefault === $lmDefault)) {
                return ['allowed' => true, 'model' => $userDefault, 'error' => null];
            }
            if (!$user->canSelectAIModel() && $userDefault !== '') {
                // Keep LM Studio functional if user has legacy Gemini default and no explicit restriction to block LM Studio default
                $chosen = !empty($liveIds) ? $liveIds[0] : $lmDefault;
                return ['allowed' => true, 'model' => $chosen, 'error' => null];
            }
            return ['allowed' => true, 'model' => $lmDefault, 'error' => null];
        }

        $requestedModel = trim($requestedModel);
        if (!$this->isModelAuthorizedForUser($user, $requestedModel)) {
            return [
                'allowed' => false,
                'model' => $lmDefault,
                'error' => "You are not authorized to use AI model '{$requestedModel}'.",
            ];
        }

        return ['allowed' => true, 'model' => $requestedModel, 'error' => null];
    }

    private function buildLmConversationMessages(
        string $systemPrompt,
        string $conversationId,
        int $userId,
        int $currentUserMsgId,
        string $question,
        ?string $sqlQuery,
        array $sqlRows,
        ?string $sqlError,
        ?array $excelPayload,
        ?string $excelStatsSummary,
        ?array $actionProposal,
        string $locale,
        array $sqlDatasets = []
    ): array {
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        // Load up to 6 recent turns (excluding current message) for context continuity within 16k limit
        $history = ChatMessage::forUser($userId)
            ->forConversation($conversationId)
            ->where('id', '<', $currentUserMsgId)
            ->orderByDesc('id')
            ->limit(6)
            ->get()
            ->reverse();

        foreach ($history as $msg) {
            $role = $msg->isFromAssistant() ? 'assistant' : 'user';
            $content = Str::limit((string) $msg->text, 1400, '...');
            $messages[] = ['role' => $role, 'content' => $content];
        }

        // Build enriched current turn prompt
        $parts = ["User Question: {$question}"];

        $rowCount = count($sqlRows);
        if (!empty($sqlDatasets)) {
            $parts[] = '=== MULTI-QUERY MYSQL DATASETS EXECUTED (' . count($sqlDatasets) . ') ===';
            foreach ($sqlDatasets as $ds) {
                $dsKey = (string) ($ds['key'] ?? 'dataset');
                $dsTitle = (string) ($ds['title'] ?? $dsKey);
                $dsSql = (string) ($ds['sql'] ?? '');
                $dsRows = is_array($ds['rows'] ?? null) ? array_slice($ds['rows'], 0, 25) : [];
                $dsCount = (int) ($ds['row_count'] ?? count($dsRows));
                $dsErr = $ds['error'] ?? null;

                if ($dsErr && empty($dsRows)) {
                    $parts[] = "=== DATASET [{$dsKey}]: {$dsTitle} (ERROR) ===\nSQL: {$dsSql}\nError: {$dsErr}";
                    continue;
                }

                $dsJson = json_encode($dsRows, JSON_UNESCAPED_UNICODE);
                $parts[] = "=== DATASET [{$dsKey}]: {$dsTitle} ({$dsCount} rows) ===\nSQL: {$dsSql}\nRows (JSON): {$dsJson}";
            }
        } elseif ($sqlQuery !== null) {
            $cappedRows = array_slice($sqlRows, 0, 60);
            $rowsJson = json_encode($cappedRows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $parts[] = "=== LIVE MYSQL QUERY EXECUTED ===\nSQL: {$sqlQuery}\nRows returned: {$rowCount}";
            if ($sqlError) {
                $parts[] = "SQL Execution Error: {$sqlError}";
            } else {
                $parts[] = "Data Rows (JSON):\n{$rowsJson}";
            }
        }

        if ($excelPayload !== null && $excelStatsSummary !== null) {
            $dbSnippet = $sqlQuery !== null ? "SQL: {$sqlQuery} ({$rowCount} rows)" : null;
            $parts[] = $this->dakhlaPrompts->buildExcelAnalysisPrompt(
                [
                    'filename' => $excelPayload['filename'] ?? 'spreadsheet.xlsx',
                    'sheetName' => $excelPayload['sheetName'] ?? 'Sheet1',
                    'rowCount' => $excelPayload['rowCount'] ?? 0,
                    'columnCount' => $excelPayload['columnCount'] ?? 0,
                    'statistics' => $excelPayload['statistics'] ?? [],
                    'accountingCues' => $excelPayload['accountingCues'] ?? [],
                    'sampleRows' => array_slice($excelPayload['sampleRows'] ?? ($excelPayload['rows'] ?? []), 0, 40),
                ],
                $question,
                $dbSnippet,
                $locale
            );
        }

        if ($actionProposal !== null) {
            $actionJson = json_encode([
                'type' => $actionProposal['type'],
                'table' => $actionProposal['table'],
                'status' => $actionProposal['status'],
                'summary' => $actionProposal['summary'],
                'records' => $actionProposal['records'],
                'where' => $actionProposal['where'],
                'validation_error' => $actionProposal['validation_error'],
                'execution_result' => $actionProposal['execution_result'],
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $parts[] = "=== DATABASE CRUD OPERATION CONTEXT ===\n{$actionJson}\nExplain this clearly in your answer. Do NOT emit a duplicate action-proposal block unless correcting invalid fields.";
        }

        $messages[] = [
            'role' => 'user',
            'content' => implode("\n\n", $parts),
        ];

        return $messages;
    }

    /**
     * Keep synthesis schema compact so total prompt stays comfortably under 16k tokens.
     */
    private function selectCompactSynthesisSchema(string $question, ?string $sqlQuery, array $allowedTables): string
    {
        $relevant = $this->guessRelevantTables($question . ' ' . ($sqlQuery ?? ''), $allowedTables);
        return $this->aiDb->getSchemaForTables(array_slice($relevant, 0, 14));
    }

    private function guessRelevantTables(string $text, array $fallbackTables = []): array
    {
        $lower = mb_strtolower($text, 'UTF-8');
        $map = [
            'charge|achat|frais|réception|reception|glace|emballage' => ['charges', 'detail_charges', 'charge_categories', 'detail_charge_categories', 'static_charges', 'suppliers'],
            'shipping|vente|expédition|expedition|client|export' => ['shippings', 'detail_shippings', 'shipping_categories', 'detail_shipping_categories', 'clients'],
            'production|usine|congélation|congelation|guano|farine|rendement' => ['productions', 'detail_productions', 'production_categories', 'quality_controls', 'fish_types'],
            'facture|invoice|paiement|payment|règlement|reglement|tva|balance|dette|créance|creance|fournisseur' => ['supplier_invoices', 'supplier_payments', 'suppliers', 'client_invoices', 'client_payments', 'clients', 'storage_invoices'],
            'stock|warehouse|entrepôt|entrepot|frigo|chambre|inventaire|transfert|séjour|sejour' => ['warehouses', 'warehouse_balances', 'warehouse_balance_operations', 'inventories', 'warehouse_transfers', 'sejour_rates', 'fish_types', 'fish_type_waps'],
            'ouvrier|workforce|quinzaine|fortnight|caporal|corporal|section|équipe|team|absence|salaire|cnss' => ['workforces', 'fortnight_activities', 'workforce_fortnight_payments', 'corporals', 'sections', 'teams', 'workforce_movements'],
            'poisson|fish|espèce|espece|famille|family' => ['fish_types', 'fish_families', 'fish_type_waps', 'fisheries', 'origins', 'ships', 'trucks'],
        ];

        $picked = [];
        foreach ($map as $pattern => $tables) {
            if (preg_match('/(' . $pattern . ')/ui', $lower)) {
                $picked = array_merge($picked, $tables);
            }
        }

        if (empty($picked)) {
            $picked = !empty($fallbackTables)
                ? array_slice($fallbackTables, 0, 10)
                : ['charges', 'shippings', 'productions', 'supplier_invoices', 'client_invoices', 'warehouses', 'warehouse_balances', 'workforces', 'static_charges'];
        }

        return array_values(array_unique($picked));
    }

    private function shouldQueryDatabase(string $question, bool $hasExcel, bool $hasCrudProposal): bool
    {
        if ($hasCrudProposal) {
            return false;
        }

        $lower = mb_strtolower(trim($question), 'UTF-8');

        // Pure greetings
        if (preg_match('/^(bonjour|salut|hello|hi|hey|hola|buenos dias|السلام عليكم|مرحبا)[!.\s]*$/ui', $lower)) {
            return false;
        }

        // Pure conceptual Dakhla TVA rule questions without DB metrics requested
        if (
            preg_match('/\b(tva|taxe|rate|taux|loi\s*69|pcgm|cgnc|art\.?\s*146)\b/ui', $lower)
            && !preg_match('/\b(total|sum|montant|combien|how much|list|liste|show|affiche|montre|facture|invoice|charge|shipping|vente|achat|stock|db|database|base de données|enregistre|compar)\b/ui', $lower)
        ) {
            return false;
        }

        // If Excel is attached, query DB only if user asks to compare/cross-check against DB/ERP tables
        if ($hasExcel) {
            return (bool) preg_match('/\b(db|database|mysql|erp|main_project|villamar|compar|reconcil|rapproch|vs|against|table|charge|shipping|supplier|client|invoice|facture|stock|warehouse)\b/ui', $lower);
        }

        return true;
    }

    private function looksLikeCrudRequest(string $question): bool
    {
        return (bool) preg_match(
            '/\b(insert|create|add|register|store|update|edit|modify|change|set|delete|remove|drop|ajouter|ajoute|créer|crée|cree|insérer|insere|enregistrer|modifier|modifie|mettre à jour|supprimer|supprime|effacer|crear|añadir|insertar|actualizar|modificar|eliminar|borrar|أضف|انشئ|عدل|حدث|احذف)\b/ui',
            $question
        );
    }

    /**
     * Extract ALL ```chart-spec ... ``` and ```action-proposal ... ``` fenced blocks from final response.
     * Supports multiple separate chart-spec blocks as well as {"charts": [...]} wrapper objects.
     *
     * @return array{0: string, 1: array<int, array<string, mixed>>, 2: ?array<string, mixed>}
     */
    private function extractStructuredBlocks(string $rawAnswer): array
    {
        $chartSpecs = [];
        $actionProposal = null;

        $collectCharts = function (array $decoded) use (&$chartSpecs): void {
            if (isset($decoded['charts']) && is_array($decoded['charts'])) {
                foreach ($decoded['charts'] as $item) {
                    if (is_array($item) && $this->isSingleChartObject($item)) {
                        $chartSpecs[] = $item;
                    }
                }
                return;
            }
            if (array_is_list($decoded)) {
                foreach ($decoded as $item) {
                    if (is_array($item) && $this->isSingleChartObject($item)) {
                        $chartSpecs[] = $item;
                    }
                }
                return;
            }
            if ($this->isSingleChartObject($decoded)) {
                $chartSpecs[] = $decoded;
            }
        };

        $cleaned = preg_replace_callback('/```chart-spec\s*([\s\S]*?)```/i', function (array $m) use ($collectCharts): string {
            $decoded = $this->lmStudio->decodeJsonObject($m[1]);
            if (is_array($decoded)) {
                $collectCharts($decoded);
            }
            return '';
        }, $rawAnswer) ?? $rawAnswer;

        $cleaned = preg_replace_callback('/```action-proposal\s*([\s\S]*?)```/i', function (array $m) use (&$actionProposal): string {
            $decoded = $this->lmStudio->decodeJsonObject($m[1]);
            if (is_array($decoded)) {
                $actionProposal = $decoded;
            }
            return '';
        }, $cleaned) ?? $cleaned;

        // Defensive fallback if model used ```json or bare ``` for chart-spec or action-proposal
        $cleaned = preg_replace_callback('/```(?:json)?\s*([\s\S]*?)```/i', function (array $m) use ($collectCharts, &$actionProposal): string {
            $decoded = $this->lmStudio->decodeJsonObject($m[1]);
            if (!is_array($decoded)) {
                return $m[0];
            }
            if ($this->isChartSpecPayload($decoded)) {
                $collectCharts($decoded);
                return '';
            }
            if ($this->isActionProposalPayload($decoded)) {
                if ($actionProposal === null) {
                    $actionProposal = $decoded;
                }
                return '';
            }
            return $m[0];
        }, $cleaned) ?? $cleaned;

        // Strip any trailing unclosed chart-spec / action-proposal fence if stream hit max_tokens
        $cleaned = preg_replace('/```(?:chart-spec|action-proposal)\s*\{[\s\S]*$/i', '', $cleaned) ?? $cleaned;

        $cleaned = preg_replace("/\n{3,}/", "\n\n", trim($cleaned)) ?? trim($cleaned);

        return [$cleaned, $chartSpecs, $actionProposal];
    }

    private function isSingleChartObject(array $decoded): bool
    {
        return isset($decoded['series']) && (
            isset($decoded['type'])
            || isset($decoded['categories'])
            || isset($decoded['labels'])
        );
    }

    private function isChartSpecPayload(array $decoded): bool
    {
        if (isset($decoded['charts']) && is_array($decoded['charts'])) {
            return true;
        }
        if (array_is_list($decoded) && !empty($decoded) && is_array($decoded[0])) {
            return $this->isSingleChartObject($decoded[0]);
        }
        return $this->isSingleChartObject($decoded);
    }

    private function isActionProposalPayload(array $decoded): bool
    {
        return isset($decoded['table']) && (isset($decoded['type']) || isset($decoded['action']) || isset($decoded['intent']));
    }

    private function normalizeChartSpec(array $spec, ?array $fiscal = null): ?array
    {
        $fiscal = $fiscal ?? $this->taxService->getCompanyFiscalContext();
        $appliesTva = (bool) ($fiscal['applies_tva'] ?? false);
        $fiscalBadge = (string) ($fiscal['badge_label'] ?? 'Dakhla • 0% TVA');
        $rawType = strtolower(trim((string) ($spec['type'] ?? 'bar')));
        $type = match ($rawType) {
            'column', 'verticalbar', 'vertical_bar' => 'bar',
            'horizontalbar', 'horizontal_bar', 'hbar', 'horizontal' => 'horizontalBar',
            'stackedbar', 'stacked_bar', 'stacked' => 'stackedBar',
            'line', 'lines' => 'line',
            'area', 'areas' => 'area',
            'donut', 'doughnut' => 'donut',
            'pie' => 'pie',
            'radialbar', 'radial_bar', 'radial', 'gauge' => 'radialBar',
            'radar' => 'radar',
            'mixed', 'combo', 'dual', 'dual_axis' => 'mixed',
            'treemap', 'tree_map' => 'treemap',
            'scatter', 'bubble' => 'scatter',
            default => in_array($rawType, [
                'bar', 'horizontalBar', 'stackedBar', 'line', 'area',
                'donut', 'pie', 'radialBar', 'radar', 'mixed', 'treemap', 'scatter',
            ], true) ? $rawType : 'bar',
        };

        $rawCategories = $spec['categories'] ?? ($spec['labels'] ?? []);
        $categories = is_array($rawCategories)
            ? array_values(array_map(fn ($c) => (string) $c, $rawCategories))
            : [];

        $rawSeries = $spec['series'] ?? [];
        $series = [];
        if (is_array($rawSeries)) {
            // Handle flat numeric series (donut / pie / radialBar) -> wrap into single series object
            if (!empty($rawSeries) && is_numeric(reset($rawSeries))) {
                $series[] = [
                    'name' => (string) ($spec['title'] ?? 'Values'),
                    'data' => array_values(array_map(fn ($v) => round((float) $v, 2), $rawSeries)),
                ];
            } else {
                foreach ($rawSeries as $s) {
                    if (!is_array($s)) {
                        continue;
                    }
                    $rawPoints = $s['data'] ?? [];
                    $data = [];
                    if (is_array($rawPoints)) {
                        foreach ($rawPoints as $pt) {
                            if (is_numeric($pt)) {
                                $data[] = round((float) $pt, 2);
                            } elseif (is_array($pt)) {
                                if (isset($pt['x']) || isset($pt['y'])) {
                                    $data[] = [
                                        'x' => is_numeric($pt['x'] ?? null) ? round((float) $pt['x'], 2) : (string) ($pt['x'] ?? ''),
                                        'y' => round((float) ($pt['y'] ?? 0), 2),
                                    ];
                                } elseif (isset($pt[0], $pt[1]) && is_numeric($pt[0]) && is_numeric($pt[1])) {
                                    $data[] = [round((float) $pt[0], 2), round((float) $pt[1], 2)];
                                }
                            }
                        }
                    }
                    if (!empty($data)) {
                        $seriesEntry = [
                            'name' => (string) ($s['name'] ?? 'Series'),
                            'data' => $data,
                        ];
                        if (!empty($s['type'])) {
                            $sType = strtolower((string) $s['type']);
                            $seriesEntry['type'] = $sType === 'bar' ? 'column' : $sType;
                        }
                        $series[] = $seriesEntry;
                    }
                }
            }
        }

        if (empty($series) && empty($spec['kpis'])) {
            return null;
        }

        $kpis = [];
        if (is_array($spec['kpis'] ?? null)) {
            foreach ($spec['kpis'] as $k) {
                if (!is_array($k) || empty($k['label'])) {
                    continue;
                }
                $icon = (string) ($k['icon'] ?? 'mdi-chart-box');
                if (!str_starts_with($icon, 'mdi-')) {
                    $icon = 'mdi-' . ltrim($icon, '-');
                }
                $kpis[] = [
                    'label' => (string) $k['label'],
                    'value' => (string) ($k['value'] ?? '0'),
                    'rawValue' => isset($k['rawValue']) && is_numeric($k['rawValue']) ? (float) $k['rawValue'] : null,
                    'icon' => $icon,
                    'color' => (string) ($k['color'] ?? '#42A5F5'),
                    'subtitle' => isset($k['subtitle']) ? (string) $k['subtitle'] : null,
                ];
            }
        }

        $isCurrency = array_key_exists('is_currency', $spec) ? (bool) $spec['is_currency'] : true;
        $unit = isset($spec['unit']) ? (string) $spec['unit'] : ($isCurrency ? (string) ($spec['currency'] ?? 'DH') : '');
        $valueFormat = strtolower((string) ($spec['value_format'] ?? ''));
        if (!in_array($valueFormat, ['currency', 'weight', 'percent', 'number'], true)) {
            if ($unit === '%' || $type === 'radialBar') {
                $valueFormat = 'percent';
            } elseif (preg_match('/^(kg|ton|t)$/i', $unit)) {
                $valueFormat = 'weight';
            } elseif ($isCurrency) {
                $valueFormat = 'currency';
            } else {
                $valueFormat = 'number';
            }
        }

        $layout = strtolower((string) ($spec['layout'] ?? ''));
        if (!in_array($layout, ['full', 'half'], true)) {
            $layout = in_array($type, ['mixed', 'treemap', 'scatter'], true) || count($categories) > 8 ? 'full' : 'half';
        }

        $height = isset($spec['height']) && is_numeric($spec['height'])
            ? max(220, min(420, (int) $spec['height']))
            : 300;

        $colors = [];
        if (is_array($spec['colors'] ?? null)) {
            foreach ($spec['colors'] as $clr) {
                if (is_string($clr) && trim($clr) !== '') {
                    $colors[] = trim($clr);
                }
            }
        }

        $defaultSubtitle = $appliesTva
            ? "{$fiscalBadge} • Amounts in DH"
            : "{$fiscalBadge} • HT = Net";

        return [
            'id' => isset($spec['id']) ? (string) $spec['id'] : ('chart_' . Str::random(8)),
            'title' => (string) ($spec['title'] ?? 'Analytics Overview'),
            'subtitle' => isset($spec['subtitle']) ? (string) $spec['subtitle'] : $defaultSubtitle,
            'type' => $type,
            'layout' => $layout,
            'height' => $height,
            'colors' => $colors,
            'currency' => (string) ($spec['currency'] ?? 'DH'),
            'unit' => $unit,
            'value_format' => $valueFormat,
            'is_currency' => $valueFormat === 'currency' || $isCurrency,
            'company_city' => (string) ($spec['company_city'] ?? $fiscal['company_city']),
            'applies_tva' => array_key_exists('applies_tva', $spec) ? (bool) $spec['applies_tva'] : $appliesTva,
            'default_tva_rate' => (float) ($fiscal['default_tva_rate'] ?? 0.0),
            'dakhla_zero_tva' => array_key_exists('dakhla_zero_tva', $spec) ? (bool) $spec['dakhla_zero_tva'] : !$appliesTva,
            'fiscal_badge' => (string) ($spec['fiscal_badge'] ?? $fiscalBadge),
            'insight' => isset($spec['insight']) ? trim((string) $spec['insight']) : null,
            'horizontal' => $type === 'horizontalBar' || (bool) ($spec['horizontal'] ?? false),
            'stacked' => $type === 'stackedBar' || (bool) ($spec['stacked'] ?? false),
            'show_data_labels' => (bool) ($spec['show_data_labels'] ?? false),
            'categories' => $categories,
            'series' => $series,
            'kpis' => $kpis,
            'table' => is_array($spec['table'] ?? null) ? $spec['table'] : null,
        ];
    }

    private function detectRequestedChartCount(string $question, string $visualIntent): int
    {
        if ($visualIntent === 'none') {
            return 0;
        }

        $wordMap = [
            'one' => 1, 'un' => 1, 'une' => 1, 'uno' => 1,
            'two' => 2, 'deux' => 2, 'dos' => 2,
            'three' => 3, 'trois' => 3, 'tres' => 3,
            'four' => 4, 'quatre' => 4, 'cuatro' => 4,
            'five' => 5, 'cinq' => 5, 'cinco' => 5,
            'six' => 6,
        ];

        if (preg_match_all(
            '/\b(\d+|one|two|three|four|five|six|un|une|deux|trois|quatre|cinq|uno|dos|tres|cuatro|cinco)[\s-]+(?:[a-zà-ÿ0-9-]+[\s-]+){0,4}(?:charts?|graphs?|graphiques?|visuals?|visualizations?|visualisations?|diagrams?|diagrammes?|gr[aá]ficos?|gr[aá]ficas?)\b/ui',
            $question,
            $matches
        )) {
            $best = 1;
            foreach ($matches[1] as $rawTok) {
                $token = mb_strtolower($rawTok, 'UTF-8');
                $val = $wordMap[$token] ?? (int) $token;
                if ($val > $best) {
                    $best = $val;
                }
            }
            return max(1, min(8, $best));
        }

        if (preg_match('/\b(multi[- ]?charts?|multiple\s+charts?|several\s+charts?|plusieurs\s+graphiques?|dashboards?|tableau(?:x)?\s+de\s+bord|varios\s+gr[aá]ficos?)\b/ui', $question)) {
            return 3;
        }

        return $visualIntent === 'prefer_chart' ? 1 : 0;
    }

    /**
     * Classify whether the user query calls for text-only output ('none'), explicit visuals ('prefer_chart'),
     * or selective automatic visualization ('auto').
     */
    private function classifyVisualIntent(
        string $question,
        array $sqlRows,
        ?array $excelPayload,
        ?array $actionProposal,
        ?string $sqlQuery = null,
        array $sqlDatasets = []
    ): string {
        $lower = mb_strtolower($question, 'UTF-8');

        // 1. Explicit text-only / no-chart request overrides everything
        if (preg_match(
            '/\b(no\s+charts?|without\s+(?:a\s+)?charts?|no\s+graphs?|without\s+(?:a\s+)?graphs?|text\s+only|only\s+text|just\s+text|plain\s+text|no\s+visuals?|sans\s+graphiques?|pas\s+de\s+graphiques?|aucun\s+graphique|en\s+texte|seulement\s+texte|texte\s+uniquement|solo\s+texto|sin\s+gr[aá]ficos?|sin\s+diagramas?|بدون\s*رسم|نص\s*فقط|بدون\s*مخطط)\b/ui',
            $lower
        )) {
            return 'none';
        }

        // 2. CRUD writes never emit charts
        if ($actionProposal !== null || $this->looksLikeCrudRequest($question)) {
            return 'none';
        }

        $hasExcel = $excelPayload !== null;
        $hasMultiDatasets = !empty($sqlDatasets);
        $excelRows = $hasExcel ? ($excelPayload['rows'] ?? ($excelPayload['sampleRows'] ?? [])) : [];
        $hasChartKeyword = $this->hasVisualAnalyticsKeyword($lower);

        // 3. Conversational / definition / accounting rule question with no data rows (unless user explicitly asks for a visual comparison)
        if (count($sqlRows) === 0 && !$hasMultiDatasets && !$hasExcel && !$hasChartKeyword) {
            return 'none';
        }

        // Scalar 1-row SQL result without multi-datasets or Excel cannot produce meaningful multi-category visuals
        if (count($sqlRows) === 1 && !$hasMultiDatasets && !$hasExcel) {
            return 'none';
        }

        // 4. Plain non-aggregated entity / directory lookup (even with >= 2 rows)
        $sqlUpper = strtoupper((string) $sqlQuery);
        $isSqlAggregated = str_contains($sqlUpper, 'GROUP BY')
            || (bool) preg_match('/\b(SUM|AVG|COUNT)\s*\(/i', $sqlUpper);

        $isDirectoryLookup = (bool) preg_match(
            '/\b(list|lister|liste|show|afficher|affiche|find|trouver|what\s+is|who\s+is|email|phone|t[eé]l[eé]phone|address|adresse|name|nom|status|statut|active|actif|warehouses?|entrep[oô]ts?|suppliers?|fournisseurs?|clients?|workers?|ouvriers?|corporals?|caporaux|sections?|categories|cat[eé]gories|ships?|trucks?|navires?|camions?)\b/ui',
            $lower
        );
        if ($isDirectoryLookup && !$hasChartKeyword && !$isSqlAggregated && !$hasMultiDatasets && count($excelRows) < 2) {
            return 'none';
        }

        // 5. Explicit chart / statistics / comparison / trend / multi-dataset / Excel analytics intent
        if ($hasChartKeyword || count($sqlDatasets) >= 2 || ($hasExcel && count($excelRows) >= 2 && preg_match('/\b(analy[sz]e|stat|total|sum|distribut|compar|chart|graph|visual)\b/ui', $lower))) {
            return 'prefer_chart';
        }

        // 6. Multi-row analytical DB or Excel results default to selective 'auto'
        if ($this->hasChartableData($sqlRows, $excelPayload, $sqlDatasets)) {
            return 'auto';
        }

        return 'none';
    }

    private function hasVisualAnalyticsKeyword(string $lower): bool
    {
        return (bool) preg_match(
            '/\b(charts?|graphs?|graphiques?|diagram(?:me)?s?|visual(?:s|ization|isation)?|stats?|statistics?|statistiques?|analytics?|analytiques?|dashboards?|tableau(?:x)?\s+de\s+bord|trends?|tendances?|[eé]volutions?|compar(?:e|ison|aison|er)?|breakdowns?|r[eé]partitions?|distributions?|rankings?|classements?|top\s*\d*|monthly|par\s+mois|mensuels?|yearly|annuels?|par\s+an|kpis?|ratios?|margins?|marges?|gr[aá]ficos?|gr[aá]ficas?|estad[ií]sticas?|تطور|رسم|إحصائيات|مقارنة)\b/ui',
            $lower
        );
    }

    private function computeExpectChart(
        string $visualIntent,
        string $question,
        ?string $sqlQuery,
        array $sqlRows,
        ?array $excelPayload,
        array $sqlDatasets = []
    ): bool {
        if ($visualIntent === 'none') {
            return false;
        }

        if ($visualIntent === 'prefer_chart') {
            return $this->hasChartableData($sqlRows, $excelPayload, $sqlDatasets);
        }

        return $this->shouldAutoSynthesizeChart($question, $sqlRows, $excelPayload, $visualIntent, $sqlQuery, $sqlDatasets);
    }

    private function hasChartableData(array $sqlRows, ?array $excelPayload, array $sqlDatasets = []): bool
    {
        if ($this->hasChartableDatasetMap($sqlDatasets)) {
            return true;
        }
        if ($this->hasChartableNumericRows($sqlRows)) {
            return true;
        }
        $excelRows = $excelPayload ? ($excelPayload['rows'] ?? ($excelPayload['sampleRows'] ?? [])) : [];
        return $this->hasChartableNumericRows($excelRows);
    }

    private function hasChartableDatasetMap(array $sqlDatasets): bool
    {
        if (empty($sqlDatasets)) {
            return false;
        }

        foreach ($sqlDatasets as $ds) {
            if (empty($ds['success'])) {
                continue;
            }
            $rows = is_array($ds['rows'] ?? null) ? $ds['rows'] : [];
            if ($this->hasChartableNumericRows($rows)) {
                return true;
            }
        }

        return false;
    }

    private function hasChartableNumericRows(array $rows): bool
    {
        if (count($rows) < 2) {
            return false;
        }

        $first = (array) $rows[0];
        $numericCols = [];
        foreach ($first as $col => $val) {
            if (is_numeric($val) && !preg_match('/^(id|.*_id|is_.*|has_.*|allow_.*|enable_.*|year|month_num|day)$/i', (string) $col)) {
                $numericCols[] = (string) $col;
            }
        }

        if (empty($numericCols)) {
            return false;
        }

        $sliced = array_slice($rows, 0, 20);
        foreach ($numericCols as $col) {
            foreach ($sliced as $r) {
                $v = ((array) $r)[$col] ?? 0;
                if (is_numeric($v) && (float) $v != 0.0) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasAggregatedNumericSeries(array $rows): bool
    {
        if (count($rows) < 2) {
            return false;
        }

        $first = (array) $rows[0];
        foreach ($first as $col => $val) {
            if (
                is_numeric($val)
                && preg_match('/^(?:total|sum|avg|count|nbr|montant|amount|revenue|margin|marge|weight|poids|cost|cout).*|.*(?:_dh|_mad|_kg|_sum|_avg|_count|_total)$/i', (string) $col)
                && !preg_match('/^(total_weight)$/i', (string) $col)
            ) {
                return true;
            }
        }

        return false;
    }

    private function isDegenerateChartSpec(array $spec): bool
    {
        $series = $spec['series'] ?? [];
        if (empty($series)) {
            return true;
        }

        $type = (string) ($spec['type'] ?? 'bar');
        $maxPoints = 0;
        $hasNonZero = false;
        foreach ($series as $s) {
            $data = $s['data'] ?? [];
            $maxPoints = max($maxPoints, count($data));
            foreach ($data as $val) {
                $num = is_array($val) ? ($val['y'] ?? ($val[1] ?? 0)) : $val;
                if ((float) $num != 0.0) {
                    $hasNonZero = true;
                }
            }
        }

        $catCount = count($spec['categories'] ?? []);
        if ($type !== 'radialBar' && $maxPoints < 2 && $catCount < 2) {
            return true;
        }

        return !$hasNonZero;
    }

    private function shouldAutoSynthesizeChart(
        string $question,
        array $sqlRows,
        ?array $excelPayload,
        string $visualIntent = 'auto',
        ?string $sqlQuery = null,
        array $sqlDatasets = []
    ): bool {
        if ($visualIntent === 'none') {
            return false;
        }

        if ($visualIntent === 'prefer_chart') {
            return $this->hasChartableData($sqlRows, $excelPayload, $sqlDatasets);
        }

        if ($this->hasChartableDatasetMap($sqlDatasets)) {
            return true;
        }

        // 'auto': only auto-synthesize when SQL represents a genuine statistical/time-series aggregation
        if ($this->hasChartableNumericRows($sqlRows)) {
            $sqlUpper = strtoupper((string) $sqlQuery);
            $isAggregatedQuery = str_contains($sqlUpper, 'GROUP BY')
                || (bool) preg_match('/\b(SUM|AVG|COUNT)\s*\(/i', $sqlUpper)
                || $this->hasAggregatedNumericSeries($sqlRows);
            return $isAggregatedQuery;
        }

        return false;
    }

    /**
     * Emergency multi-chart synthesizer: builds up to $maxCharts diverse ApexCharts specs
     * from multi-query SQL datasets when LM Studio omitted or truncated ```chart-spec``` blocks.
     *
     * @return array<int, array<string, mixed>>
     */
    private function autoSynthesizeMultiCharts(
        string $question,
        array $sqlDatasets,
        string $locale,
        array $fiscal,
        int $maxCharts = 4
    ): array {
        $charts = [];
        $usedTypes = [];
        $palette = ['#1565C0', '#00897B', '#E65100', '#6A1B9A'];

        foreach ($sqlDatasets as $ds) {
            if (count($charts) >= $maxCharts) {
                break;
            }
            if (empty($ds['success'])) {
                continue;
            }

            $rows = is_array($ds['rows'] ?? null) ? $ds['rows'] : [];
            if (!$this->hasChartableNumericRows($rows)) {
                continue;
            }

            $title = (string) ($ds['title'] ?? Str::headline((string) ($ds['key'] ?? 'Analytics')));
            $dsType = $this->pickDatasetChartType($ds, $usedTypes, count($charts));
            $color = $palette[count($charts) % count($palette)];

            $spec = $this->buildChartSpecFromRows($title, $rows, $dsType, $locale, $fiscal, [
                'colors' => [$color],
                'layout' => in_array($dsType, ['mixed', 'area'], true) && count($charts) % 3 === 0 ? 'full' : 'half',
                'include_kpis' => count($charts) < 2,
            ]);

            if ($spec !== null && !$this->isDegenerateChartSpec($spec)) {
                $charts[] = $spec;
                $usedTypes[] = $spec['type'];
            }
        }

        return $charts;
    }

    private function pickDatasetChartType(array $ds, array $usedTypes, int $index): string
    {
        $rows = is_array($ds['rows'] ?? null) ? $ds['rows'] : [];
        $first = (array) ($rows[0] ?? []);
        $keyLower = strtolower((string) ($ds['key'] ?? '') . ' ' . ($ds['title'] ?? ''));

        $numericCols = [];
        $labelCol = '';
        foreach ($first as $col => $val) {
            if (is_numeric($val) && !preg_match('/^(id|.*_id|year|month_num|day)$/i', (string) $col)) {
                $numericCols[] = (string) $col;
            } elseif ($labelCol === '' && !is_numeric($val)) {
                $labelCol = strtolower((string) $col);
            }
        }

        $preferred = [];
        if (preg_match('/(month|date|trend|time|evol|period|quinzaine|week)/i', $keyLower . ' ' . $labelCol)) {
            $preferred[] = 'area';
            $preferred[] = 'line';
        }
        if (count($numericCols) >= 2) {
            $preferred[] = 'mixed';
        }
        if (count($rows) <= 7 && count($numericCols) === 1 && preg_match('/(cat|species|share|status|type|break|sect|dist)/i', $keyLower . ' ' . $labelCol)) {
            $preferred[] = 'donut';
            $preferred[] = 'pie';
        }
        if (preg_match('/(top|rank|supplier|client|warehouse|worker|ranking)/i', $keyLower . ' ' . $labelCol)) {
            $preferred[] = 'horizontalBar';
        }

        $fallbackOrder = ['area', 'donut', 'horizontalBar', 'mixed', 'bar', 'radar'];
        foreach (array_merge($preferred, $fallbackOrder) as $candidate) {
            if (!in_array($candidate, $usedTypes, true)) {
                return $candidate;
            }
        }

        return $fallbackOrder[$index % count($fallbackOrder)];
    }

    private function autoSynthesizeChart(string $question, array $sqlRows, ?array $excelPayload, string $locale, ?array $fiscal = null): ?array
    {
        $fiscal = $fiscal ?? $this->taxService->getCompanyFiscalContext();
        $rows = count($sqlRows) >= 2
            ? $sqlRows
            : ($excelPayload['rows'] ?? ($excelPayload['sampleRows'] ?? []));

        $lower = mb_strtolower($question, 'UTF-8');
        $type = 'bar';
        if (preg_match('/\b(trend|evolution|évolution|monthly|par mois|line|ligne|area|courbe)\b/ui', $lower)) {
            $type = 'line';
        } elseif (preg_match('/\b(donut|pie|share|part|répartition|repartition|proportion)\b/ui', $lower) && count($rows) <= 8) {
            $type = 'donut';
        }

        return $this->buildChartSpecFromRows(Str::limit($question, 72, '...'), $rows, $type, $locale, $fiscal);
    }

    /**
     * Build a normalized ApexCharts spec from tabular SQL/Excel rows.
     */
    private function buildChartSpecFromRows(
        string $title,
        array $rows,
        string $type,
        string $locale,
        array $fiscal,
        array $overrides = []
    ): ?array {
        if (count($rows) < 2) {
            return null;
        }

        $appliesTva = (bool) ($fiscal['applies_tva'] ?? false);
        $fiscalBadge = (string) ($fiscal['badge_label'] ?? 'Dakhla • 0% TVA');

        $first = (array) $rows[0];
        $labelCol = null;
        $numericCols = [];

        foreach ($first as $col => $val) {
            if (is_numeric($val) && !preg_match('/^(id|.*_id|year|month_num)$/i', (string) $col)) {
                $numericCols[] = (string) $col;
            } elseif ($labelCol === null && !is_numeric($val)) {
                $labelCol = (string) $col;
            }
        }

        if ($labelCol === null) {
            $keys = array_keys($first);
            $labelCol = $keys[0] ?? null;
        }

        if ($labelCol === null || empty($numericCols)) {
            return null;
        }

        $sliced = array_slice($rows, 0, 20);
        $categories = array_map(fn ($r) => (string) (((array) $r)[$labelCol] ?? '-'), $sliced);

        $primaryCol = $numericCols[0];
        $isCurrency = (bool) preg_match('/(price|amount|total|montant|cost|paid|debt|balance|net|ht|dh|mad)/i', $primaryCol);

        $series = [];
        $selectedNumCols = array_slice($numericCols, 0, 3);
        foreach ($selectedNumCols as $idx => $nCol) {
            $seriesEntry = [
                'name' => Str::headline($nCol),
                'data' => array_map(fn ($r) => round((float) (((array) $r)[$nCol] ?? 0), 2), $sliced),
            ];
            if ($type === 'mixed') {
                $seriesEntry['type'] = $idx === 0 ? 'column' : 'line';
            }
            $series[] = $seriesEntry;
        }

        $sumPrimary = array_sum($series[0]['data']);
        $avgPrimary = count($series[0]['data']) > 0 ? $sumPrimary / count($series[0]['data']) : 0;
        $maxPrimary = max($series[0]['data']);

        $unit = $isCurrency ? 'DH' : (preg_match('/(weight|kg|poids)/i', $primaryCol) ? 'KG' : '');
        $fmt = fn (float $v): string => number_format($v, 2, '.', ' ') . ($unit ? " {$unit}" : '');
        $includeKpis = (bool) ($overrides['include_kpis'] ?? true);

        return $this->normalizeChartSpec([
            'title' => $title,
            'subtitle' => $isCurrency
                ? ($appliesTva ? "{$fiscalBadge} • HT / TTC (DH)" : "{$fiscalBadge} • HT = Net (DH)")
                : 'Verified Analytics',
            'type' => $type,
            'layout' => $overrides['layout'] ?? null,
            'colors' => $overrides['colors'] ?? [],
            'currency' => 'DH',
            'unit' => $unit,
            'value_format' => $isCurrency ? 'currency' : ($unit === 'KG' ? 'weight' : 'number'),
            'is_currency' => $isCurrency,
            'company_city' => $fiscal['company_city'],
            'applies_tva' => $appliesTva,
            'dakhla_zero_tva' => !$appliesTva,
            'fiscal_badge' => $fiscalBadge,
            'categories' => $categories,
            'series' => $series,
            'kpis' => $includeKpis ? [
                [
                    'label' => Str::headline($primaryCol) . ' (Total)',
                    'value' => $fmt($sumPrimary),
                    'rawValue' => round($sumPrimary, 2),
                    'icon' => $isCurrency ? 'mdi-cash-multiple' : 'mdi-sigma',
                    'color' => '#42A5F5',
                    'subtitle' => $isCurrency ? $fiscalBadge : null,
                ],
                [
                    'label' => 'Average',
                    'value' => $fmt($avgPrimary),
                    'rawValue' => round($avgPrimary, 2),
                    'icon' => 'mdi-chart-bell-curve',
                    'color' => '#00897B',
                ],
                [
                    'label' => 'Peak',
                    'value' => $fmt($maxPrimary),
                    'rawValue' => round($maxPrimary, 2),
                    'icon' => 'mdi-arrow-top-right-thick',
                    'color' => '#E65100',
                ],
            ] : [],
            'table' => [
                'headers' => array_merge([Str::headline($labelCol)], array_map(fn ($c) => Str::headline($c), $selectedNumCols)),
                'rows' => array_map(function ($r) use ($labelCol, $selectedNumCols) {
                    $arr = (array) $r;
                    $rowOut = [(string) ($arr[$labelCol] ?? '-')];
                    foreach ($selectedNumCols as $c) {
                        $rowOut[] = is_numeric($arr[$c] ?? null) ? round((float) $arr[$c], 2) : ($arr[$c] ?? '-');
                    }
                    return $rowOut;
                }, $sliced),
            ],
        ], $fiscal);
    }

    private function normalizeExcelPayload(?array $excelData, ?array $excelFiles): ?array
    {
        if (is_array($excelData) && !empty($excelData)) {
            $sheets = is_array($excelData['sheets'] ?? null) ? $excelData['sheets'] : [];
            $primarySheet = $sheets[0] ?? [];
            $headers = $excelData['headers'] ?? ($primarySheet['headers'] ?? []);
            $rows = $excelData['rows'] ?? ($excelData['sampleRows'] ?? ($primarySheet['rows'] ?? []));

            return [
                'filename' => (string) ($excelData['filename'] ?? $excelData['name'] ?? 'spreadsheet.xlsx'),
                'sheetName' => (string) ($excelData['sheetName'] ?? $primarySheet['name'] ?? 'Sheet1'),
                'sheets' => $sheets,
                'headers' => is_array($headers) ? array_values($headers) : [],
                'rows' => is_array($rows) ? array_values($rows) : [],
                'sampleRows' => is_array($excelData['sampleRows'] ?? null) ? array_values($excelData['sampleRows']) : (is_array($rows) ? array_slice($rows, 0, 50) : []),
                'rowCount' => (int) ($excelData['rowCount'] ?? count(is_array($rows) ? $rows : [])),
                'columnCount' => (int) ($excelData['columnCount'] ?? count(is_array($headers) ? $headers : [])),
                'columns' => is_array($excelData['columns'] ?? null) ? $excelData['columns'] : [],
                'statistics' => is_array($excelData['statistics'] ?? null) ? $excelData['statistics'] : [],
                'accountingCues' => is_array($excelData['accountingCues'] ?? null) ? $excelData['accountingCues'] : [],
                'summaryText' => (string) ($excelData['summaryText'] ?? ''),
            ];
        }

        if (is_array($excelFiles) && !empty($excelFiles)) {
            $first = (array) $excelFiles[0];
            $headers = is_array($first['headers'] ?? null) ? $first['headers'] : [];
            $rows = is_array($first['rows'] ?? null) ? $first['rows'] : [];
            return [
                'filename' => (string) ($first['name'] ?? 'spreadsheet.xlsx'),
                'sheetName' => 'Sheet1',
                'sheets' => [],
                'headers' => $headers,
                'rows' => $rows,
                'sampleRows' => array_slice($rows, 0, 50),
                'rowCount' => count($rows),
                'columnCount' => count($headers),
                'columns' => [],
                'statistics' => [],
                'accountingCues' => [],
                'summaryText' => '',
            ];
        }

        return null;
    }

    /**
     * Compute server-side statistics if caller sent raw rows without precomputed stats.
     */
    private function enrichExcelAnalytics(array $excel): array
    {
        $rows = $excel['rows'] ?? [];
        if (empty($rows)) {
            return $excel;
        }

        $headers = $excel['headers'];
        if (empty($headers) && is_array($rows[0] ?? null)) {
            $headers = array_keys((array) $rows[0]);
            $excel['headers'] = $headers;
            $excel['columnCount'] = count($headers);
        }

        if (!empty($excel['statistics'])) {
            return $excel;
        }

        $stats = [];
        $totalRows = count($rows);
        foreach ($headers as $colIdx => $colName) {
            $values = [];
            foreach ($rows as $r) {
                $arr = (array) $r;
                $v = array_key_exists($colName, $arr) ? $arr[$colName] : ($arr[$colIdx] ?? null);
                if ($v !== null && $v !== '') {
                    $values[] = $v;
                }
            }

            $numeric = [];
            foreach ($values as $v) {
                if (is_numeric($v)) {
                    $numeric[] = (float) $v;
                } elseif (is_string($v) && preg_match('/^-?\d[\d\s]*([.,]\d+)?$/', trim($v))) {
                    $cleaned = str_replace([' ', ','], ['', '.'], trim($v));
                    if (is_numeric($cleaned)) {
                        $numeric[] = (float) $cleaned;
                    }
                }
            }

            $nonNull = count($values);
            $fillRate = $totalRows > 0 ? round(($nonNull / $totalRows) * 100, 1) : 0.0;

            if (count($numeric) >= max(1, (int) floor($nonNull * 0.6))) {
                sort($numeric);
                $cnt = count($numeric);
                $sum = array_sum($numeric);
                $mid = (int) floor($cnt / 2);
                $median = ($cnt % 2 === 0)
                    ? (($numeric[$mid - 1] + $numeric[$mid]) / 2.0)
                    : $numeric[$mid];

                $stats[$colName] = [
                    'type' => 'numeric',
                    'count' => $cnt,
                    'non_null' => $nonNull,
                    'fill_rate_pct' => $fillRate,
                    'sum' => round($sum, 2),
                    'avg' => round($sum / $cnt, 2),
                    'min' => round($numeric[0], 2),
                    'max' => round($numeric[$cnt - 1], 2),
                    'median' => round($median, 2),
                ];
            } else {
                $freq = [];
                foreach ($values as $v) {
                    $k = (string) $v;
                    $freq[$k] = ($freq[$k] ?? 0) + 1;
                }
                arsort($freq);
                $stats[$colName] = [
                    'type' => 'categorical',
                    'non_null' => $nonNull,
                    'unique' => count($freq),
                    'fill_rate_pct' => $fillRate,
                    'top_values' => array_slice($freq, 0, 5, true),
                ];
            }
        }

        $excel['statistics'] = $stats;
        return $excel;
    }

    private function buildExcelContextSnippet(array $excel): string
    {
        return "File: {$excel['filename']} ({$excel['rowCount']} rows x {$excel['columnCount']} cols)";
    }

    private function detectLanguage(string $text, ?string $fallback = null): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        if (preg_match('/[\x{0600}-\x{06FF}]/u', $lower)) {
            return 'ar';
        }

        $fr = preg_match_all('/\b(bonjour|salut|donne|affiche|montre|combien|quel|quelle|quels|quelles|charges?|achats?|ventes?|factures?|fournisseurs?|clients?|ouvriers?|quinzaine|mois|année|dakhla|tva|dans|des|les|pour|avec|est|sont)\b/ui', $lower);
        $es = preg_match_all('/\b(hola|dame|muestra|cuanto|cuánto|cuantos|facturas?|proveedores|clientes|ventas|compras|mes|año|con|para|los|las|del)\b/ui', $lower);
        $en = preg_match_all('/\b(hello|show|give|what|how|much|many|total|charges|shippings|invoices|suppliers|clients|workforce|month|year|with|for|the|and|compare|chart)\b/ui', $lower);

        if ($fr > $en && $fr > $es) {
            return 'fr';
        }
        if ($es > $en && $es > $fr) {
            return 'es';
        }
        if ($en > $fr && $en > $es) {
            return 'en';
        }

        $cleanFallback = strtolower((string) $fallback);
        return in_array($cleanFallback, ['en', 'fr', 'es', 'ar'], true) ? $cleanFallback : 'fr';
    }

    private function stageLabel(string $stage, string $locale, ?array $fiscal = null): string
    {
        $city = (string) ($fiscal['company_city'] ?? 'Morocco');
        $labels = [
            'analyzing' => [
                'en' => 'Analyzing request & schema...',
                'fr' => 'Analyse de la requête et du schéma...',
                'es' => 'Analizando solicitud y esquema...',
                'ar' => 'تحليل الطلب وبنية قاعدة البيانات...',
            ],
            'analyzing_excel' => [
                'en' => 'Analyzing Excel spreadsheet & statistics...',
                'fr' => 'Analyse statistique du fichier Excel...',
                'es' => 'Analizando hoja de cálculo Excel...',
                'ar' => 'تحليل بيانات ملف إكسل والإحصائيات...',
            ],
            'querying' => [
                'en' => 'Querying live MySQL database...',
                'fr' => 'Interrogation de la base MySQL en direct...',
                'es' => 'Consultando la base de datos MySQL...',
                'ar' => 'جاري استعلام قاعدة بيانات MySQL...',
            ],
            'synthesizing' => [
                'en' => "Synthesizing {$city} accounting response & charts...",
                'fr' => "Synthèse comptable {$city} et graphiques...",
                'es' => "Sintetizando respuesta contable {$city} y gráficos...",
                'ar' => 'إعداد التحليل المحاسبي والرسوم البيانية...',
            ],
        ];

        return $labels[$stage][$locale] ?? $labels[$stage]['en'] ?? ucfirst($stage);
    }

    private function formatConversation(ChatConversation $c): array
    {
        $latest = $c->relationLoaded('latestMessage') ? $c->latestMessage : null;
        return [
            'id' => $c->id,
            'title' => $c->title,
            'summary' => $c->summary ?? ($latest ? Str::limit(strip_tags((string) $latest->text), 120) : null),
            'message_count' => (int) ($c->messages_count ?? $c->messages()->count()),
            'last_message_at' => $c->last_message_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    private function formatMessage(ChatMessage $m): array
    {
        $meta = is_array($m->metadata) ? $m->metadata : [];
        $replyTo = null;
        if ($m->relationLoaded('replyTo') && $m->replyTo) {
            $replyTo = [
                'id' => $m->replyTo->id,
                'role' => $m->replyTo->role,
                'text' => Str::limit((string) $m->replyTo->text, 140),
            ];
        }

        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'role' => $m->role,
            'text' => $m->text,
            'reasoning' => $m->decoded_reasoning,
            'thinking_time' => $meta['thinking_time'] ?? null,
            'reply_to_id' => $m->reply_to_id,
            'reply_to' => $replyTo,
            'file_name' => $m->file_name,
            'file_url' => $m->file_path ? asset('storage/' . $m->file_path) : null,
            'reaction' => $m->reaction,
            'metadata' => $meta,
            'ts' => $m->created_at ? (int) ($m->created_at->timestamp * 1000) : null,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }
}
