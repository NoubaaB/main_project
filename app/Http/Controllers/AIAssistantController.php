<?php

namespace App\Http\Controllers;

use App\Events\ModelChanged;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\AiDatabaseService;
use App\Services\AiFrontendUiSkillService;
use App\Services\DakhlaAccountingPromptService;
use App\Services\LMStudioService;
use App\Services\MoroccanTaxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AIAssistantController extends Controller
{
    private AiFrontendUiSkillService $uiSkill;

    public function __construct(
        private LMStudioService $lmStudio,
        private AiDatabaseService $aiDb,
        private DakhlaAccountingPromptService $dakhlaPrompts,
        private MoroccanTaxService $taxService,
        ?AiFrontendUiSkillService $uiSkill = null
    ) {
        $this->uiSkill = $uiSkill ?? app(AiFrontendUiSkillService::class);
    }

    /**
     * GET /api/ai/models
     * Discover live non-embedding LM Studio models (`lms ls` + `/api/v0/models` + `/v1/models`),
     * merge with configured default fallback, and enforce User::isModelAllowed() permissions.
     */
    public function models(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $refresh = $request->boolean('refresh');
        $discovery = $this->lmStudio->listModels(false, $refresh);
        $models = array_values(array_filter($discovery['models'], function (array $m): bool {
            $id = (string) ($m['id'] ?? '');
            return $id !== '' && empty($m['is_embedding']) && !$this->lmStudio->isEmbeddingModel($id, $m);
        }));

        $filtered = array_values(array_filter($models, function (array $m) use ($user): bool {
            return $this->isModelAuthorizedForUser($user, (string) ($m['id'] ?? ''));
        }));

        // Ensure user always has at least their authorized fallback model
        if (empty($filtered)) {
            $fallbackId = $user->canSelectAIModel()
                ? $discovery['default_model']
                : $user->getDefaultAIModel();
            if ($this->lmStudio->isEmbeddingModel((string) $fallbackId)) {
                $fallbackId = $discovery['default_model'];
            }
            $fallbackMeta = $this->lmStudio->formatModelMeta((string) $fallbackId, [
                'owned_by' => 'local-fallback',
            ]);
            $fallbackMeta['is_default'] = true;
            $filtered[] = $fallbackMeta;
        }

        $excludedEmbeddings = $discovery['excluded_embedding_ids'] ?? [];
        $defaultModel = $this->resolveAuthorizedModel(
            $user,
            null,
            array_column($filtered, 'id'),
            $excludedEmbeddings
        )['model'];

        // Keep default model at index 0 so confidential labeling and legacy assertions stay consistent
        usort($filtered, function (array $a, array $b) use ($defaultModel): int {
            $aDef = ((string) ($a['id'] ?? '')) === $defaultModel;
            $bDef = ((string) ($b['id'] ?? '')) === $defaultModel;
            if ($aDef !== $bDef) {
                return $aDef ? -1 : 1;
            }
            $aLoaded = !empty($a['is_loaded']);
            $bLoaded = !empty($b['is_loaded']);
            if ($aLoaded !== $bLoaded) {
                return $aLoaded ? -1 : 1;
            }
            return strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
        });

        $canSelect = $user->canSelectAIModel();
        $hasDefaultInList = in_array($defaultModel, array_column($filtered, 'id'), true);
        $extraModelNumber = 1;
        $sanitizedModels = array_values(array_map(function (array $m, int $idx) use ($defaultModel, $hasDefaultInList, $canSelect, &$extraModelNumber): array {
            $id = (string) ($m['id'] ?? '');
            $slug = (string) ($m['slug'] ?? (str_contains($id, '/') ? substr($id, strrpos($id, '/') + 1) : $id));
            $isDefault = $hasDefaultInList ? ($id === $defaultModel) : ($idx === 0);
            $supportsReasoning = (bool) ($m['supports_reasoning'] ?? true);
            $state = (string) ($m['state'] ?? (!empty($m['is_loaded']) ? 'loaded' : 'not-loaded'));
            $isLoaded = (bool) ($m['is_loaded'] ?? ($state === 'loaded'));
            $modelType = (string) ($m['type'] ?? 'llm');
            if (!in_array($modelType, ['vlm', 'llm'], true)) {
                $modelType = 'llm';
            }
            $confidentialName = $isDefault ? 'Jupiter AI Assistant' : ('Jupiter AI Model ' . $extraModelNumber++);

            return [
                'id' => $id,
                'slug' => $slug,
                'model_key' => $slug,
                'name' => $confidentialName,
                'label' => $confidentialName,
                'display_label' => $canSelect ? $slug : 'Jupiter AI Assistant',
                'tag' => $isDefault ? 'Default' : ($supportsReasoning ? 'Reasoning' : 'Chat'),
                'provider' => 'internal',
                'owned_by' => 'jupiter',
                'state' => $state,
                'is_loaded' => $isLoaded,
                'model_type' => $modelType,
                'type' => $modelType,
                'context_length' => $m['context_length'] ?? null,
                'max_context_length' => $m['max_context_length'] ?? ($m['context_length'] ?? null),
                'loaded_context_length' => $m['loaded_context_length'] ?? null,
                'quantization' => $m['quantization'] ?? null,
                'arch' => $m['arch'] ?? null,
                'params' => $m['params'] ?? null,
                'is_default' => $isDefault,
                'is_embedding' => false,
                'supports_reasoning' => $supportsReasoning,
            ];
        }, $filtered, array_keys($filtered)));

        return response()->json([
            'models' => $sanitizedModels,
            'default_model' => $defaultModel,
            'can_select_model' => $canSelect,
            'can_view_thinking' => $user->canViewAIThinking(),
            'can_view_sql' => $user->canViewAISql(),
            'lmstudio_online' => $discovery['lmstudio_online'],
            'source' => $discovery['source'],
            'refreshed' => $refresh,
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

        $discovery = $this->lmStudio->listModels(false);
        $liveIds = array_column($discovery['models'], 'id');
        $modelCheck = $this->resolveAuthorizedModel(
            $user,
            $validated['model'] ?? null,
            $liveIds,
            $discovery['excluded_embedding_ids'] ?? []
        );
        if (!$modelCheck['allowed']) {
            return response()->json([
                'message' => $modelCheck['error'],
                'code' => $modelCheck['code'] ?? 'model_not_allowed',
            ], $modelCheck['status'] ?? 403);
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

        $discovery = $this->lmStudio->listModels(false);
        $liveIds = array_column($discovery['models'], 'id');
        $modelCheck = $this->resolveAuthorizedModel(
            $user,
            $validated['model'] ?? null,
            $liveIds,
            $discovery['excluded_embedding_ids'] ?? []
        );
        if (!$modelCheck['allowed']) {
            return response()->json([
                'message' => $modelCheck['error'],
                'code' => $modelCheck['code'] ?? 'model_not_allowed',
            ], $modelCheck['status'] ?? 403);
        }

        $validated['resolved_model'] = $modelCheck['model'];

        if (!app()->runningUnitTests()) {
            @set_time_limit(0);
            @ini_set('max_execution_time', '0');
        }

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
        if (!app()->runningUnitTests()) {
            @set_time_limit(0);
            @ini_set('max_execution_time', '0');
        }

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
                'error' => 'A valid action payload with table/model and operation type is required.',
                'reason_code' => 'validation_error',
                'permission_denied' => false,
            ], 422);
        }

        $messageId = $request->input('message_id');
        $msg = (is_numeric($messageId) && (int) $messageId > 0)
            ? ChatMessage::forUser($user->id)->find((int) $messageId)
            : null;
        $locale = $this->resolveCrudLocale(
            $request->input('locale') ?? ($msg?->metadata['locale'] ?? null),
            $msg?->text ?? ($actionPayload['summary'] ?? '')
        );

        $opRaw = strtolower(trim((string) ($actionPayload['action'] ?? $actionPayload['type'] ?? $actionPayload['operation'] ?? $actionPayload['intent'] ?? '')));
        $op = match ($opRaw) {
            'create', 'insert', 'add' => 'insert',
            'update', 'edit', 'modify' => 'update',
            'delete', 'remove', 'destroy' => 'delete',
            default => '',
        };
        $rawTable = trim((string) ($actionPayload['table'] ?? $actionPayload['model'] ?? ''));
        // Normalize typos/camelCase (e.g. "forntightActivities" → "fortnight_activities")
        if ($rawTable !== '') {
            $rawTable = $this->normalizeTableNameSafe($rawTable);
            $actionPayload['table'] = $rawTable;
        }
        $writeableTables = $this->aiDb->allWriteableTablesForClassification();

        $result = null;
        if ($rawTable !== '' && $op !== '' && in_array($rawTable, $writeableTables, true)) {
            $auth = $this->aiDb->canUserExecuteCrud($user, $rawTable, $op);
            if (!$auth['allowed']) {
                $deniedMsg = $this->buildLocalizedPermissionDeniedMessage(
                    $locale,
                    $op,
                    $rawTable,
                    (string) ($auth['role_name'] ?? ($user->role?->name ?? 'No Role')),
                    $auth['required_permission'] ?? null,
                    $auth['reason'] ?? null
                );

                $result = [
                    'success' => false,
                    'action' => $op,
                    'table' => $rawTable,
                    'model' => Str::studly(Str::singular($rawTable)),
                    'affected_count' => 0,
                    'record_id' => null,
                    'summary_fields' => [],
                    'title' => 'Permission Denied',
                    'message' => $deniedMsg,
                    'error' => $deniedMsg,
                    'reason_code' => $auth['reason_code'] ?? 'permission_denied',
                    'permission_denied' => true,
                    'required_permission' => $auth['required_permission'] ?? null,
                    'role_name' => $auth['role_name'] ?? ($user->role?->name ?? 'No Role'),
                ];
            }
        }

        if ($result === null) {
            $result = $this->aiDb->executeCrudAction($user, $actionPayload);
        }

        $isPermissionDenied = !$result['success'] && (
            (bool) ($result['permission_denied'] ?? false)
            || in_array((string) ($result['reason_code'] ?? ''), [
                'permission_denied',
                'user_inactive',
                'table_blocked',
                'super_admin_required',
                'table_not_whitelisted',
                'ai_crud_restricted',
            ], true)
        );

        if ($isPermissionDenied && !empty($result['action']) && !empty($result['table']) && ($result['permission_denied'] ?? false)) {
            $localized = $this->buildLocalizedPermissionDeniedMessage(
                $locale,
                (string) $result['action'],
                (string) $result['table'],
                (string) ($result['role_name'] ?? ($user->role?->name ?? 'No Role')),
                $result['required_permission'] ?? null,
                $result['error'] ?? $result['message'] ?? null
            );
            $result['permission_denied'] = true;
            $result['message'] = $localized;
            $result['error'] = $localized;
        }

        if ($msg) {
            $meta = is_array($msg->metadata) ? $msg->metadata : [];
            $existingAction = is_array($meta['action'] ?? null) ? $meta['action'] : $actionPayload;
            $errText = $result['error'] ?? $result['message'] ?? null;

            if ($result['success']) {
                $existingAction['status'] = 'executed';
                $existingAction['executed'] = true;
                $existingAction['valid'] = true;
                $existingAction['requires_confirmation'] = false;
                $existingAction['permission_denied'] = false;
                $existingAction['reason_code'] = null;
                $existingAction['error'] = null;
                $existingAction['validation_error'] = null;
            } elseif ($isPermissionDenied) {
                $existingAction['status'] = 'unauthorized';
                $existingAction['executed'] = false;
                $existingAction['valid'] = false;
                $existingAction['requires_confirmation'] = false;
                $existingAction['permission_denied'] = true;
                $existingAction['reason_code'] = $result['reason_code'] ?? 'permission_denied';
                $existingAction['required_permission'] = $result['required_permission'] ?? null;
                $existingAction['role_name'] = $result['role_name'] ?? ($user->role?->name ?? 'No Role');
                $existingAction['error'] = $errText;
                $existingAction['validation_error'] = $errText;
            } else {
                $existingAction['status'] = 'failed';
                $existingAction['executed'] = false;
                $existingAction['permission_denied'] = false;
                $existingAction['reason_code'] = $result['reason_code'] ?? 'validation_error';
                $existingAction['error'] = $errText;
                if (($result['reason_code'] ?? '') === 'validation_error') {
                    $existingAction['valid'] = false;
                    $existingAction['validation_error'] = $errText;
                }
            }

            $compactResult = $result;
            if (isset($compactResult['records']) && is_array($compactResult['records']) && count($compactResult['records']) > 50) {
                $compactResult['records'] = array_slice($compactResult['records'], 0, 50);
            }
            if (isset($compactResult['record_ids']) && is_array($compactResult['record_ids']) && count($compactResult['record_ids']) > 100) {
                $compactResult['record_ids'] = array_slice($compactResult['record_ids'], 0, 100);
            }
            if (isset($compactResult['affected_ids']) && is_array($compactResult['affected_ids']) && count($compactResult['affected_ids']) > 100) {
                $compactResult['affected_ids'] = array_slice($compactResult['affected_ids'], 0, 100);
            }

            $existingAction['execution_result'] = $compactResult;
            $meta['action'] = $existingAction;
            $msg->metadata = $meta;
            $msg->save();
        }

        $snackbar = [
            'show' => true,
            'action' => $result['action'],
            'broadcast_action' => $result['broadcast_action'] ?? null,
            'table' => $result['table'],
            'model' => $result['model'] ?? null,
            'record_id' => $result['record_id'],
            'record_ids' => $result['record_ids'] ?? ($result['affected_ids'] ?? []),
            'affected_count' => $result['affected_count'],
            'affected_ids' => $result['affected_ids'] ?? ($result['record_ids'] ?? []),
            'title' => $result['title'],
            'message' => $result['message'],
            'summary_fields' => $result['summary_fields'] ?? [],
        ];

        $responseBody = array_merge($result, [
            'record_data' => $result['records'][0] ?? [],
            'affected_ids' => $result['affected_ids'] ?? ($result['record_ids'] ?? []),
            'snackbar' => $snackbar,
        ]);

        if (!$result['success']) {
            return response()->json($responseBody, $isPermissionDenied ? 403 : 422);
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
        $canViewThinking = $user->canViewAIThinking();
        $canViewSql = $user->canViewAISql();

        return response()->json([
            'conversation' => $this->formatConversation($conversation),
            'messages' => $chronological->map(fn (ChatMessage $m) => $this->formatMessage($m, $canViewThinking, $canViewSql))->values(),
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

        $canViewThinking = $user->canViewAIThinking();
        $canViewSql = $user->canViewAISql();

        $messages = ChatMessage::forUser($user->id)
            ->forConversation($conversation->id)
            ->orderBy('id', 'asc')
            ->get()
            ->map(fn (ChatMessage $m) => $this->formatMessage($m, $canViewThinking, $canViewSql))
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
     * Delete any message owned by the current user (user or agent), detach reply references,
     * refresh conversation timestamp, broadcast ModelChanged, and return a Rule 5 Summary Snackbar.
     */
    public function deleteMessage(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $res = $this->deleteMessagesCore($user, [$id], null, false);
        if ($res === null) {
            return response()->json([
                'success' => false,
                'message' => 'Message not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Message deleted',
            'deleted_id' => $res['deleted_ids'][0],
            'conversation_id' => $res['conversation_ids'][0] ?? null,
            'affected_count' => 1,
            'snackbar' => $res['snackbar'],
        ]);
    }

    /**
     * POST /api/ai/messages/bulk-delete and DELETE /api/ai/messages
     * Bulk soft-delete multiple user/agent messages owned by the authenticated user.
     */
    public function bulkDeleteMessages(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'integer|min:1',
            'conversation_id' => 'nullable|string|max:64',
        ]);

        $res = $this->deleteMessagesCore(
            $user,
            $data['ids'],
            !empty($data['conversation_id']) ? (string) $data['conversation_id'] : null,
            true
        );

        if ($res === null) {
            return response()->json([
                'success' => false,
                'message' => 'No matching messages found',
            ], 404);
        }

        $count = $res['affected_count'];

        return response()->json([
            'success' => true,
            'message' => "{$count} message(s) deleted",
            'deleted_ids' => $res['deleted_ids'],
            'affected_count' => $count,
            'conversation_ids' => $res['conversation_ids'],
            'snackbar' => $res['snackbar'],
        ]);
    }

    /**
     * Shared transactional soft-delete helper for single & bulk AI message deletion.
     *
     * @param array<int, int|string> $rawIds
     * @return array{deleted_ids: array<int, int>, affected_count: int, conversation_ids: array<int, string>, snackbar: array<string, mixed>}|null
     */
    private function deleteMessagesCore(User $user, array $rawIds, ?string $conversationId, bool $isBulk): ?array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn (int $v) => $v > 0)));
        if (empty($uniqueIds)) {
            return null;
        }

        $query = ChatMessage::forUser($user->id)->whereIn('id', $uniqueIds);
        if ($conversationId !== null && $conversationId !== '') {
            $query->where('conversation_id', $conversationId);
        }

        $matched = $query->get(['id', 'conversation_id']);
        if ($matched->isEmpty()) {
            return null;
        }

        $deletedIds = $matched->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $touchedConvIds = $matched->pluck('conversation_id')->filter()->unique()->values()->all();

        DB::transaction(function () use ($user, $deletedIds, $touchedConvIds): void {
            ChatMessage::forUser($user->id)
                ->whereIn('reply_to_id', $deletedIds)
                ->update(['reply_to_id' => null]);

            ChatMessage::forUser($user->id)
                ->whereIn('id', $deletedIds)
                ->delete();

            foreach ($touchedConvIds as $convId) {
                $conv = ChatConversation::forUser($user->id)->find($convId);
                if (!$conv) {
                    continue;
                }
                $latest = ChatMessage::where('conversation_id', $conv->id)->latest('created_at')->first();
                $conv->last_message_at = $latest?->created_at ?? now();
                $conv->save();
            }
        });

        $affectedCount = count($deletedIds);
        $summaryFields = [
            ['label' => 'Operation', 'value' => $isBulk ? 'BULK DELETE' : 'DELETE'],
            ['label' => 'Affected Rows', 'value' => $affectedCount],
        ];

        $snackbar = [
            'show' => true,
            'action' => 'delete',
            'broadcast_action' => 'deleted',
            'table' => 'chat_messages',
            'model' => 'ChatMessage',
            'record_id' => $deletedIds[0],
            'record_ids' => $deletedIds,
            'affected_count' => $affectedCount,
            'title' => 'ChatMessage deleted',
            'message' => "{$affectedCount} ChatMessage record(s) deleted in chat_messages.",
            'summary_fields' => $summaryFields,
        ];

        $broadcastRecordData = [
            'action' => $isBulk ? 'bulk_delete' : 'delete',
            'table' => 'chat_messages',
            'conversation_id' => $touchedConvIds[0] ?? null,
            'message_ids' => $deletedIds,
            'affected_count' => $affectedCount,
            'summary_fields' => $summaryFields,
            '_via_ai' => true,
        ];
        if ($isBulk) {
            $broadcastRecordData['conversation_ids'] = $touchedConvIds;
        } else {
            $broadcastRecordData['message_id'] = $deletedIds[0];
        }

        try {
            broadcast(new ModelChanged(
                'ChatMessage',
                'deleted',
                $deletedIds[0],
                $user->name,
                $broadcastRecordData,
                $user->id,
                'ai_prompt.view'
            ));
        } catch (Throwable $e) {
            Log::warning('[AIAssistantController] ModelChanged broadcast skipped on message delete: ' . $e->getMessage());
        }

        return [
            'deleted_ids' => $deletedIds,
            'affected_count' => $affectedCount,
            'conversation_ids' => $touchedConvIds,
            'snackbar' => $snackbar,
        ];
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
        $isTemporary = (bool) ($validated['temporary'] ?? false);
        $clientHistory = is_array($validated['history'] ?? null) ? $validated['history'] : [];
        $rawReplyTo = $validated['reply_to_id'] ?? null;
        $replyToId = (!$isTemporary && is_numeric($rawReplyTo) && (int) $rawReplyTo > 0) ? (int) $rawReplyTo : null;
        $autoExecute = (bool) ($validated['auto_execute'] ?? false);

        $this->lmStudio->setReasoningEffort($thinkingLevel);

        // 1. Resolve or create ChatConversation (skipped completely in temporary chat mode)
        $conversation = null;
        if (!$isTemporary) {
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
        }

        // 2. Normalize optional Excel payload (excel_data or excel_files)
        $excelPayload = $this->normalizeExcelPayload(
            $validated['excel_data'] ?? null,
            $validated['excel_files'] ?? null
        );
        $excelFilename = $excelPayload['filename'] ?? null;

        // 3. Persist User Message (skipped completely in temporary chat mode)
        $userMsg = null;
        if (!$isTemporary && $conversation !== null) {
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
        }

        $fiscal = $this->taxService->getCompanyFiscalContext();
        $canViewThinking = $user->canViewAIThinking();
        $canViewSql = $user->canViewAISql();
        $isCrudRequest = $this->looksLikeCrudRequest($question);
        $isTechStackDisclosure = !$isCrudRequest && $this->uiSkill->isTechStackDisclosureQuestion($question);
        $prelimVisualIntent = $this->classifyVisualIntent($question, [], $excelPayload, null);
        $prelimUiIntent = $this->uiSkill->detectUiDashboardIntent($question, $prelimVisualIntent, [], []);
        $prelimExpectUi = $prelimUiIntent === 'vue_dashboard';
        $requestedChartCount = $this->detectRequestedChartCount($question, $prelimVisualIntent);
        $prelimExpectChart = $prelimVisualIntent === 'prefer_chart' && $this->hasChartableData([], $excelPayload);

        $metaPayload = [
            'temporary' => $isTemporary,
            'conversation_id' => $isTemporary ? null : $conversation?->id,
            'conversation_title' => $isTemporary ? null : $conversation?->title,
            'user_message_id' => $isTemporary ? null : $userMsg?->id,
            'model' => $model,
            'thinking_level' => $thinkingLevel,
            'locale' => $locale,
            'can_view_thinking' => $canViewThinking,
            'can_view_sql' => $canViewSql,
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'default_tva_rate' => (float) $fiscal['default_tva_rate'],
            'dakhla_zero_tva' => !$fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'fiscal_context' => $fiscal,
            'visual_intent' => $prelimVisualIntent,
            'expect_chart' => $prelimExpectChart,
            'expected_chart_count' => $prelimExpectChart ? max(1, $requestedChartCount) : 0,
            'ui_intent' => $prelimUiIntent,
            'expect_ui' => $prelimExpectUi,
            'expected_ui_count' => $prelimExpectUi ? 1 : 0,
        ];
        $emit('meta', $metaPayload);

        if ($isTechStackDisclosure) {
            return $this->completeTechStackConfidentialityResponse(
                $user,
                $conversation,
                $userMsg,
                $fiscal,
                $model,
                $thinkingLevel,
                $locale,
                $excelFilename,
                $streamMode,
                $emit,
                $isTemporary
            );
        }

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

        // 5. Inspect user CRUD authorization and detect explicit write intent (even when $allowedCrudMap is empty)
        $allowedCrudMap = $this->aiDb->getAllowedCrudTablesForUser($user);
        $canCrud = !empty($allowedCrudMap);
        $actionProposal = null;
        $crudParseFailed = false;

        if ($this->looksLikeCrudRequest($question)) {
            $emit('stage', [
                'stage' => 'analyzing',
                'label' => $this->stageLabel('analyzing', $locale),
            ]);

            $onCrudProgress = $streamMode
                ? function () use ($emit, $locale): void {
                    $emit('stage', [
                        'stage' => 'analyzing',
                        'label' => $this->stageLabel('analyzing', $locale),
                    ]);
                }
                : null;

            $actionProposal = $this->detectAndValidateCrudIntent(
                $user,
                $question,
                $allowedCrudMap,
                $model,
                $autoExecute,
                $locale,
                $onCrudProgress,
                $crudParseFailed
            );

            if ($actionProposal !== null) {
                $emit('action', $actionProposal);

                if (!empty($actionProposal['permission_denied'])) {
                    return $this->completeUnauthorizedCrudResponse(
                        $user,
                        $conversation,
                        $userMsg,
                        $actionProposal,
                        $fiscal,
                        $model,
                        $thinkingLevel,
                        $locale,
                        $excelFilename,
                        $streamMode,
                        $emit,
                        $isTemporary
                    );
                }
            }
            if ($crudParseFailed) {
                $errText = match ($locale) {
                    'fr' => 'Impossible d\'analyser l\'opération CRUD demandée (délai dépassé ou erreur du modèle IA). Aucune modification n\'a été effectuée dans la base de données. Veuillez réessayer ou réduire le nombre de lignes.',
                    'es' => 'No se pudo analizar la operación CRUD solicitada (tiempo agotado o error del modelo IA). No se realizaron cambios en la base de datos. Inténtalo de nuevo o reduce el número de filas.',
                    'ar' => 'تعذر تحليل عملية قاعدة البيانات المطلوبة (انتهت المهلة أو حدث خطأ في نموذج الذكاء الاصطناعي). لم يتم إجراء أي تغييرات.',
                    default => 'Unable to parse the requested database write operation (AI model timeout or invalid response). No database changes were made. Please retry or reduce the batch size.',
                };
                if ($streamMode) {
                    $emit('answer', ['delta' => $errText]);
                }

                return $this->finalizeAssistantPayload(
                    $user,
                    $conversation,
                    $userMsg,
                    $errText,
                    null,
                    0.0,
                    [
                        'model' => $model,
                        'thinking_level' => $thinkingLevel,
                        'thinking_time' => 0.0,
                        'total_time' => 0.0,
                        'sqlQuery' => null,
                        'sqlDatasets' => [],
                        'dataFound' => false,
                        'rowCount' => 0,
                        'temporary' => $isTemporary,
                        'crud_parse_failed' => true,
                        'company_city' => $fiscal['company_city'],
                        'applies_tva' => (bool) $fiscal['applies_tva'],
                        'default_tva_rate' => (float) $fiscal['default_tva_rate'],
                        'dakhla_zero_tva' => !$fiscal['applies_tva'],
                        'fiscal_badge' => $fiscal['badge_label'],
                        'fiscal_context' => $fiscal,
                        'visual_intent' => 'none',
                        'expect_chart' => false,
                        'expected_chart_count' => 0,
                        'ui_intent' => 'none',
                        'expect_ui' => false,
                        'expected_ui_count' => 0,
                        'ui_blocks' => [],
                        'suppress_duplicate_charts' => false,
                        'chart' => null,
                        'charts' => [],
                        'action' => null,
                        'excel_filename' => $excelFilename,
                    ],
                    null,
                    null,
                    [],
                    null,
                    $model,
                    $fiscal,
                    $isTemporary,
                    $emit
                );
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

        $needsDatabase = !$crudParseFailed && $this->shouldQueryDatabase($question, $excelPayload !== null, $actionProposal !== null);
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

            if (($sqlQuery !== null || !empty($sqlDatasets)) && $canViewSql) {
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
        $uiIntent = $this->uiSkill->detectUiDashboardIntent($question, $visualIntent, $sqlRows, $sqlDatasets);
        $expectUi = ($uiIntent === 'vue_dashboard');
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
            'ui_intent' => $uiIntent,
            'expect_ui' => $expectUi,
            'expected_ui_count' => $expectUi ? 1 : 0,
        ]);

        $synthesisMaxSchemaTables = ($actionProposal !== null && $sqlQuery === null) ? 3 : 14;
        $synthesisSchema = $this->selectCompactSynthesisSchema(
            $question,
            $sqlQuery,
            $canCrud ? array_keys($allowedCrudMap) : [],
            $synthesisMaxSchemaTables
        );

        $uiSkillPrompt = $uiIntent !== 'none'
            ? $this->uiSkill->buildFrontendArchitectSkillPrompt([
                'ui_intent' => $uiIntent,
                'theme' => $theme,
                'locale' => $locale,
                'fiscal_context' => $fiscal,
                'has_data' => !empty($sqlRows) || !empty($sqlDatasets) || $excelPayload !== null,
            ])
            : '';

        $systemPrompt = $this->dakhlaPrompts->buildChatSystemPrompt([
            'language' => $locale,
            'theme' => $theme,
            'can_crud' => $canCrud,
            'allowed_tables' => array_keys($allowedCrudMap),
            'schema_prompt' => $synthesisSchema,
            'has_excel' => $excelPayload !== null,
            'visual_intent' => $visualIntent,
            'expected_chart_count' => $expectedChartCount,
            'ui_intent' => $uiIntent,
            'ui_skill_prompt' => $uiSkillPrompt,
            'fiscal_context' => $fiscal,
        ]);

        $messages = $this->buildLmConversationMessages(
            $systemPrompt,
            $conversation?->id,
            $user->id,
            $userMsg?->id,
            $question,
            $sqlQuery,
            $sqlRows,
            $sqlError,
            $excelPayload,
            $excelStatsSummary,
            $actionProposal,
            $locale,
            $sqlDatasets,
            $isTemporary,
            $clientHistory
        );

        // Stream tokens live (and suppress raw fenced chart-spec / action-proposal / vue-ui blocks from answer stream)
        $chartSpec = null;
        $rawAnswer = '';
        $thinkingText = '';
        $thinkingTime = 0.0;
        $totalTime = 0.0;
        $usedModel = $model;
        $synthesisMaxTokens = ($actionProposal !== null && !$expectChart && $uiIntent === 'none')
            ? 1024
            : (($uiIntent === 'vue_dashboard' || $requestedChartCount >= 2) ? 8192 : ($uiIntent === 'vue_widget' ? 6144 : 4096));

        if ($streamMode) {
            $streamResult = $this->streamWithStructuredBlockFilter(
                $messages,
                [
                    'model' => $model,
                    'reasoning_effort' => $thinkingLevel,
                    'temperature' => 0.25,
                    'max_tokens' => $synthesisMaxTokens,
                ],
                function (string $delta, float $elapsedSec) use ($emit, $canViewThinking): void {
                    if (!$canViewThinking) {
                        return;
                    }
                    $emit('thinking', [
                        'delta' => $delta,
                        'elapsed_ms' => (int) round($elapsedSec * 1000),
                    ]);
                },
                function (string $answerDelta) use ($emit): void {
                    $emit('answer', ['delta' => $answerDelta]);
                },
                function () use ($emit, $locale, $fiscal, $uiIntent): void {
                    $emit('stage', [
                        'stage' => 'synthesizing_ui',
                        'label' => $this->stageLabel('synthesizing_ui', $locale, $fiscal),
                        'ui_intent' => $uiIntent,
                        'expect_ui' => true,
                    ]);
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

        // 8. Extract ALL fenced vue-ui / chart-spec / action-proposal blocks emitted by LM Studio
        [$cleanAfterUi, $extractedUiBlocks] = $this->uiSkill->extractUiBlocks($rawAnswer, $fiscal);
        [$cleanAnswer, $extractedCharts, $extractedAction] = $this->extractStructuredBlocks($cleanAfterUi);

        $uiBlocks = ($uiIntent !== 'none') ? $extractedUiBlocks : [];
        $uiAlreadyHasCharts = false;
        foreach ($uiBlocks as $blk) {
            if (!empty($blk['charts']) || !empty($blk['has_charts'])) {
                $uiAlreadyHasCharts = true;
                break;
            }
        }

        $charts = [];
        if ($visualIntent !== 'none') {
            foreach ($extractedCharts as $rawSpec) {
                $candidate = $this->normalizeChartSpec($rawSpec, $fiscal);
                if ($candidate !== null && !$this->isDegenerateChartSpec($candidate)) {
                    $charts[] = $candidate;
                }
            }

            if (empty($charts) && !$uiAlreadyHasCharts && $expectChart && count($sqlDatasets) >= 2) {
                $charts = $this->autoSynthesizeMultiCharts(
                    $question,
                    $sqlDatasets,
                    $locale,
                    $fiscal,
                    max(2, min(4, $requestedChartCount ?: count($sqlDatasets)))
                );
            }

            if (empty($charts) && !$uiAlreadyHasCharts && $this->shouldAutoSynthesizeChart($question, $sqlRows, $excelPayload, $visualIntent, $sqlQuery, $sqlDatasets)) {
                $fallbackChart = $this->autoSynthesizeChart($question, $sqlRows, $excelPayload, $locale, $fiscal);
                if ($fallbackChart !== null && !$this->isDegenerateChartSpec($fallbackChart)) {
                    $charts[] = $fallbackChart;
                }
            }
        }

        // Deterministic Vue+Vuetify+ApexCharts KPI Dashboard fallback when LM emitted 0 vue-ui blocks on dashboard intent
        if (
            $uiIntent === 'vue_dashboard'
            && empty($uiBlocks)
            && (!empty($charts) || !empty($sqlDatasets) || !empty($sqlRows) || $excelPayload !== null)
        ) {
            $synthesizedUi = $this->uiSkill->synthesizeDashboardUiFromData(
                $question,
                $sqlRows,
                $sqlDatasets,
                $charts,
                $excelPayload,
                $locale,
                $fiscal
            );
            if ($synthesizedUi !== null) {
                $uiBlocks[] = $synthesizedUi;
            }
        }

        $hasEmbeddedUiCharts = false;
        foreach ($uiBlocks as $blk) {
            if (!empty($blk['charts']) || !empty($blk['has_charts'])) {
                $hasEmbeddedUiCharts = true;
                break;
            }
        }
        $suppressDuplicateCharts = !empty($uiBlocks) && $hasEmbeddedUiCharts;

        $chartSpec = $charts[0] ?? null;
        if (!empty($charts)) {
            $emit('charts', ['charts' => $charts]);
            $emit('chart', $chartSpec);
        }

        if (!empty($uiBlocks)) {
            $emit('ui_blocks', [
                'ui_blocks' => $uiBlocks,
                'ui_intent' => $uiIntent,
                'suppress_duplicate_charts' => $suppressDuplicateCharts,
            ]);
        }

        if (($actionProposal === null || !($actionProposal['valid'] ?? false)) && $extractedAction !== null) {
            $candidate = $this->validateOrExecuteAction($user, $extractedAction, $autoExecute, $locale);
            if ($candidate !== null && (($candidate['valid'] ?? false) || $actionProposal === null)) {
                $actionProposal = $candidate;
                $emit('action', $actionProposal);
                if (!empty($actionProposal['permission_denied'])) {
                    $cleanAnswer = $this->buildLocalizedPermissionDeniedAnswer($locale, $actionProposal);
                }
            }
        }

        // 9. Persist assistant ChatMessage (or assemble temporary response) & emit done
        $metadata = [
            'model' => $usedModel,
            'thinking_level' => $thinkingLevel,
            'thinking_time' => $thinkingTime,
            'total_time' => $totalTime,
            'sqlQuery' => $sqlQuery,
            'sqlDatasets' => !empty($sqlDatasets) ? $this->summarizeSqlDatasets($sqlDatasets) : [],
            'dataFound' => !empty($sqlRows) || !empty($sqlDatasets),
            'rowCount' => count($sqlRows),
            'temporary' => $isTemporary,
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'default_tva_rate' => (float) $fiscal['default_tva_rate'],
            'dakhla_zero_tva' => !$fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'fiscal_context' => $fiscal,
            'visual_intent' => $visualIntent,
            'expect_chart' => $expectChart,
            'expected_chart_count' => $expectedChartCount,
            'ui_intent' => $uiIntent,
            'expect_ui' => $expectUi,
            'expected_ui_count' => $expectUi ? max(1, count($uiBlocks)) : 0,
            'ui_blocks' => $uiBlocks,
            'suppress_duplicate_charts' => $suppressDuplicateCharts,
            'chart' => $chartSpec,
            'charts' => $charts,
            'action' => $actionProposal,
            'excel_filename' => $excelFilename,
        ];

        $finalAnswerText = $cleanAnswer !== '' ? $cleanAnswer : $rawAnswer;
        $finalReasoningText = $thinkingText !== '' ? $thinkingText : null;

        return $this->finalizeAssistantPayload(
            $user,
            $conversation,
            $userMsg,
            $finalAnswerText,
            $finalReasoningText,
            $thinkingTime,
            $metadata,
            $sqlQuery,
            $chartSpec,
            $charts,
            $actionProposal,
            $usedModel,
            $fiscal,
            $isTemporary,
            $emit
        );
    }

    /**
     * Stream via LMStudioService while intercepting ```chart-spec ... ```, ```action-proposal ... ```,
     * ```vue-ui / ```ui-layout / ```vuetify / runnable ```vue UI blocks, and structured ```json / bare ```
     * chart/action JSON blocks so raw code/JSON does not pollute the live Markdown answer stream.
     */
    private function streamWithStructuredBlockFilter(
        array $messages,
        array $options,
        callable $onThinking,
        callable $onAnswer,
        ?callable $onUiFenceStart = null
    ): array {
        $rawCollected = '';
        $pending = '';
        // null | 'strict' | 'strict_ui' | 'inspect' | 'inspect_vue'
        $fenceMode = null;
        $fenceHeader = '';
        $fenceBody = '';
        $uiNotifiedInFence = false;

        $flushVisible = function (string $text) use ($onAnswer): void {
            if ($text !== '') {
                $onAnswer($text);
            }
        };

        $looksLikeVueUiBody = static function (string $body): bool {
            return (bool) preg_match('/<(?:template\b|v-[a-z0-9-]+|apexchart\b)/i', $body);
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
                &$uiNotifiedInFence,
                $flushVisible,
                $looksLikeVueUiBody,
                $onUiFenceStart
            ): void {
                $rawCollected .= $delta;
                $pending .= $delta;

                while ($pending !== '') {
                    if ($fenceMode !== null) {
                        if ($fenceMode === 'inspect_vue' && $looksLikeVueUiBody($fenceBody . $pending)) {
                            $fenceMode = 'strict_ui';
                            if (!$uiNotifiedInFence && $onUiFenceStart !== null) {
                                $uiNotifiedInFence = true;
                                $onUiFenceStart();
                            }
                        }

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
                            } elseif ($fenceMode === 'inspect_vue') {
                                if ($looksLikeVueUiBody($fenceBody)) {
                                    if (!$uiNotifiedInFence && $onUiFenceStart !== null) {
                                        $uiNotifiedInFence = true;
                                        $onUiFenceStart();
                                    }
                                    $pending = ltrim($pending, "\r\n");
                                } else {
                                    $flushVisible($fenceHeader . $fenceBody . '```');
                                }
                            } else {
                                $pending = ltrim($pending, "\r\n");
                            }

                            $fenceMode = null;
                            $fenceHeader = '';
                            $fenceBody = '';
                            $uiNotifiedInFence = false;
                            continue;
                        }

                        // Keep last 2 chars in $pending in case closing ``` straddles chunks
                        if (strlen($pending) > 2) {
                            $fenceBody .= substr($pending, 0, -2);
                            $pending = substr($pending, -2);
                        }

                        // Safety valve: if an inspectable fence exceeds 64KB without closing, flush it as normal code
                        if (in_array($fenceMode, ['inspect', 'inspect_vue'], true) && strlen($fenceBody) > 65536) {
                            $flushVisible($fenceHeader . $fenceBody . $pending);
                            $fenceMode = null;
                            $fenceHeader = '';
                            $fenceBody = '';
                            $pending = '';
                            $uiNotifiedInFence = false;
                        }
                        break;
                    }

                    $candidate = $this->findNextFenceCandidate($pending);
                    if ($candidate !== null) {
                        $flushVisible(substr($pending, 0, $candidate['offset']));
                        $fenceMode = $candidate['mode'];
                        $fenceHeader = $candidate['header'];
                        $fenceBody = '';
                        $uiNotifiedInFence = false;
                        $pending = substr($pending, $candidate['consume_end']);

                        if ($fenceMode === 'strict_ui' && $onUiFenceStart !== null) {
                            $uiNotifiedInFence = true;
                            $onUiFenceStart();
                        }
                        continue;
                    }

                    // Hold back trailing partial fence opener across chunk boundaries (e.g. ```, ```chart-, ```vue, ```json, ```\n  )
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
        } elseif ($fenceMode === 'inspect_vue') {
            $remainingBody = $fenceBody . $pending;
            if (!preg_match('/<(?:template\b|v-[a-z0-9-]+|apexchart\b)/i', $remainingBody)) {
                $flushVisible($fenceHeader . $remainingBody);
            }
        } elseif ($fenceMode === null && $pending !== '') {
            $flushVisible($pending);
        }

        $result['content'] = $rawCollected !== '' ? $rawCollected : ($result['content'] ?? '');
        return $result;
    }

    /**
     * Find the earliest structured markdown fence opener in $pending.
     *
     * @return array{offset: int, mode: string, header: string, consume_end: int}|null
     */
    private function findNextFenceCandidate(string $pending): ?array
    {
        $candidates = [];

        if (preg_match('/```(?:chart-spec|action-proposal)\b/i', $pending, $m, PREG_OFFSET_CAPTURE)) {
            $candidates[] = [
                'offset' => (int) $m[0][1],
                'mode' => 'strict',
                'header' => $m[0][0],
                'consume_end' => (int) $m[0][1] + strlen($m[0][0]),
            ];
        }

        if (preg_match('/```(?:vue-ui|ui-layout|vuetify)\b/i', $pending, $m, PREG_OFFSET_CAPTURE)) {
            $candidates[] = [
                'offset' => (int) $m[0][1],
                'mode' => 'strict_ui',
                'header' => $m[0][0],
                'consume_end' => (int) $m[0][1] + strlen($m[0][0]),
            ];
        }

        if (preg_match('/```vue(?=[ \t]*(?:\r?\n|<))/i', $pending, $m, PREG_OFFSET_CAPTURE)) {
            $candidates[] = [
                'offset' => (int) $m[0][1],
                'mode' => 'inspect_vue',
                'header' => $m[0][0],
                'consume_end' => (int) $m[0][1] + strlen($m[0][0]),
            ];
        }

        if (preg_match('/```json\b/i', $pending, $m, PREG_OFFSET_CAPTURE)) {
            $candidates[] = [
                'offset' => (int) $m[0][1],
                'mode' => 'inspect',
                'header' => $m[0][0],
                'consume_end' => (int) $m[0][1] + strlen($m[0][0]),
            ];
        }

        if (preg_match('/```(?=[ \t]*\r?\n[ \t]*[\{\[])/', $pending, $m, PREG_OFFSET_CAPTURE)) {
            $candidates[] = [
                'offset' => (int) $m[0][1],
                'mode' => 'inspect',
                'header' => '```',
                'consume_end' => (int) $m[0][1] + 3,
            ];
        }

        if (empty($candidates)) {
            return null;
        }

        usort($candidates, fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);

        return $candidates[0];
    }

    /**
     * Determine whether multi-query SQL decomposition should split a multi-chart/dashboard
     * request into 2-4 crisp independent queries rather than one giant UNION query.
     */
    private function shouldUseMultiQuerySql(string $question, int $requestedChartCount): bool
    {
        if ($requestedChartCount >= 2 || $this->uiSkill->isExplicitUiDashboardRequest($question)) {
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
        bool $autoExecute,
        string $locale = 'en',
        ?callable $onProgress = null,
        bool &$parseFailed = false
    ): ?array {
        $parseFailed = false;
        $allWriteableTables = $this->aiDb->allWriteableTablesForClassification();
        $candidateTables = $this->guessRelevantTables($question, $allWriteableTables);
        // Keep schema context compact (max 5 focused tables) so LM Studio prefill & generation stay fast
        $crudSchema = $this->aiDb->getCrudSchemaContext(array_slice($candidateTables, 0, 5));
        // Pass ALL writable tables as authorized list so LLM never rejects valid ERP tables
        $crudPrompt = $this->dakhlaPrompts->buildCrudIntentSystemPrompt($crudSchema, $allWriteableTables);

        try {
            $options = [
                'model' => $model,
                'reasoning_effort' => 'none',
            ];
            if ($onProgress !== null) {
                $options['on_progress'] = $onProgress;
            }
            $parsed = $this->lmStudio->chatJson($crudPrompt, $question, $options);
        } catch (Throwable $e) {
            $parseFailed = true;
            Log::warning('[AIAssistantController] CRUD intent parse skipped: ' . $e->getMessage());
            return null;
        }

        if (!is_array($parsed)) {
            return null;
        }

        $rawIntent = strtolower(trim((string) ($parsed['intent'] ?? $parsed['action'] ?? $parsed['type'] ?? 'read')));
        $normalizedIntent = match ($rawIntent) {
            'create', 'insert', 'add' => 'insert',
            'update', 'edit', 'modify' => 'update',
            'delete', 'remove', 'destroy' => 'delete',
            default => $rawIntent,
        };
        if (!in_array($normalizedIntent, ['insert', 'update', 'delete'], true)) {
            return null;
        }
        $parsed['intent'] = $normalizedIntent;

        // Normalize the LLM's returned table name (handles typos/camelCase like "forntightActivities")
        if (!empty($parsed['table'])) {
            $parsed['table'] = $this->normalizeTableNameSafe((string) $parsed['table']);
        }
        // Also normalize target_table / model aliases
        if (!empty($parsed['target_table'])) {
            $parsed['target_table'] = $this->normalizeTableNameSafe((string) $parsed['target_table']);
        }

        return $this->validateOrExecuteAction($user, $parsed, $autoExecute, $locale);
    }

    private function validateOrExecuteAction(User $user, array $rawProposal, bool $autoExecute, string $locale = 'en'): ?array
    {
        if (empty($rawProposal['action'])) {
            $rawProposal['action'] = (string) ($rawProposal['type'] ?? $rawProposal['operation'] ?? $rawProposal['intent'] ?? '');
        }

        // Normalize table/model typos and camelCase before validation
        if (!empty($rawProposal['table'])) {
            $rawProposal['table'] = $this->normalizeTableNameSafe((string) $rawProposal['table']);
        }
        if (!empty($rawProposal['target_table'])) {
            $rawProposal['target_table'] = $this->normalizeTableNameSafe((string) $rawProposal['target_table']);
        }

        $validation = $this->aiDb->validateCrudProposal($user, $rawProposal);
        $norm = $validation['normalized'] ?? [];

        $type = $norm['action'] ?? strtolower((string) ($rawProposal['action'] ?? $rawProposal['type'] ?? $rawProposal['intent'] ?? ''));
        $type = match ($type) {
            'create', 'add' => 'insert',
            'edit', 'modify' => 'update',
            'remove', 'destroy' => 'delete',
            default => $type,
        };
        if (!in_array($type, ['insert', 'update', 'delete'], true)) {
            return null;
        }

        $table = $norm['table'] ?? (string) ($rawProposal['table'] ?? '');
        $model = $norm['config']['model'] ?? Str::studly(Str::singular($table));
        $isDenied = (bool) ($validation['permission_denied'] ?? false);
        $roleName = (string) ($validation['role_name'] ?? ($user->role?->name ?? 'No Role'));
        $requiredPerm = $validation['required_permission'] ?? null;

        $records = $isDenied
            ? []
            : ($norm['records'] ?? ($rawProposal['records'] ?? (isset($rawProposal['data']) ? [$rawProposal['data']] : [])));
        $dataPayload = $isDenied ? null : ($norm['data'] ?? ($rawProposal['data'] ?? null));
        $where = $isDenied ? [] : ($norm['where'] ?? ($rawProposal['where'] ?? []));
        $summary = (string) ($rawProposal['summary'] ?? ucfirst($type) . " on {$table}");

        $validationError = $validation['error'] ?? null;
        if ($isDenied) {
            $validationError = $this->buildLocalizedPermissionDeniedMessage(
                $locale,
                $type,
                $table,
                $roleName,
                $requiredPerm,
                $validationError
            );
        }

        $isValid = (bool) ($validation['valid'] ?? false);

        $actionCard = [
            'id' => 'act_' . Str::uuid()->toString(),
            'type' => $type,
            'table' => $table,
            'model' => $model,
            'records' => is_array($records) ? array_values($records) : [],
            'affected_count' => $norm['affected_count'] ?? (is_array($records) ? count($records) : null),
            'data' => $dataPayload,
            'where' => is_array($where) ? $where : [],
            'summary' => $summary,
            'requires_confirmation' => $isValid,
            'valid' => $isValid,
            'status' => $isDenied ? 'unauthorized' : ($isValid ? 'pending' : 'invalid'),
            'permission_denied' => $isDenied,
            'reason_code' => $validation['reason_code'] ?? ($isValid ? null : 'validation_error'),
            'required_permission' => $requiredPerm,
            'role_name' => $roleName,
            'validation_error' => $validationError,
            'error' => $isValid ? null : $validationError,
            'execution_result' => $isDenied ? [
                'success' => false,
                'reason_code' => $validation['reason_code'] ?? 'permission_denied',
                'permission_denied' => true,
                'required_permission' => $requiredPerm,
                'role_name' => $roleName,
                'message' => $validationError,
                'error' => $validationError,
            ] : null,
        ];

        if ($autoExecute && $isValid && !$isDenied) {
            $execResult = $this->aiDb->executeCrudAction($user, $rawProposal);
            $actionCard['status'] = $execResult['success'] ? 'executed' : 'failed';
            $actionCard['requires_confirmation'] = false;
            $actionCard['execution_result'] = $execResult;
            if (!$execResult['success']) {
                $actionCard['error'] = $execResult['error'] ?? $execResult['message'] ?? null;
            }
        }

        return $actionCard;
    }

    /**
     * Short-circuit unauthorized CRUD attempts with a clear, polite, localized RBAC refusal,
     * streaming SSE chunks cleanly and persisting the unauthorized action card without running SQL writes.
     */
    private function completeUnauthorizedCrudResponse(
        User $user,
        ?ChatConversation $conversation,
        ?ChatMessage $userMsg,
        array $actionProposal,
        array $fiscal,
        string $model,
        string $thinkingLevel,
        string $locale,
        ?string $excelFilename,
        bool $streamMode,
        callable $emit,
        bool $isTemporary = false
    ): array {
        $emit('stage', [
            'stage' => 'synthesizing',
            'label' => $this->stageLabel('synthesizing', $locale, $fiscal),
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'visual_intent' => 'none',
            'expect_chart' => false,
            'expected_chart_count' => 0,
        ]);

        $answerText = $this->buildLocalizedPermissionDeniedAnswer($locale, $actionProposal);
        if ($streamMode) {
            foreach (str_split($answerText, 48) as $chunk) {
                $emit('answer', ['delta' => $chunk]);
            }
        }

        $metadata = [
            'model' => $model,
            'thinking_level' => $thinkingLevel,
            'thinking_time' => 0.0,
            'total_time' => 0.0,
            'sqlQuery' => null,
            'sqlDatasets' => [],
            'dataFound' => false,
            'rowCount' => 0,
            'temporary' => $isTemporary,
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'default_tva_rate' => (float) $fiscal['default_tva_rate'],
            'dakhla_zero_tva' => !$fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'fiscal_context' => $fiscal,
            'visual_intent' => 'none',
            'expect_chart' => false,
            'expected_chart_count' => 0,
            'ui_intent' => 'none',
            'expect_ui' => false,
            'expected_ui_count' => 0,
            'ui_blocks' => [],
            'suppress_duplicate_charts' => false,
            'chart' => null,
            'charts' => [],
            'action' => $actionProposal,
            'excel_filename' => $excelFilename,
        ];

        return $this->finalizeAssistantPayload(
            $user,
            $conversation,
            $userMsg,
            $answerText,
            null,
            0.0,
            $metadata,
            null,
            null,
            [],
            $actionProposal,
            $model,
            $fiscal,
            $isTemporary,
            $emit
        );
    }

    /**
     * Short-circuit technology-stack disclosure prompts cleanly with a localized
     * confidential refusal (zero LM Studio calls, zero DB queries, zero stack leaks).
     */
    private function completeTechStackConfidentialityResponse(
        User $user,
        ?ChatConversation $conversation,
        ?ChatMessage $userMsg,
        array $fiscal,
        string $model,
        string $thinkingLevel,
        string $locale,
        ?string $excelFilename,
        bool $streamMode,
        callable $emit,
        bool $isTemporary = false
    ): array {
        $emit('stage', [
            'stage' => 'synthesizing',
            'label' => $this->stageLabel('synthesizing', $locale, $fiscal),
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'visual_intent' => 'none',
            'expect_chart' => false,
            'expected_chart_count' => 0,
            'ui_intent' => 'none',
            'expect_ui' => false,
            'expected_ui_count' => 0,
        ]);

        $answerText = $this->uiSkill->buildTechStackConfidentialityReply($locale);
        if ($streamMode) {
            $chunks = function_exists('mb_str_split')
                ? mb_str_split($answerText, 48, 'UTF-8')
                : [$answerText];
            foreach ($chunks as $chunk) {
                $emit('answer', ['delta' => $chunk]);
            }
        }

        $metadata = [
            'model' => $model,
            'thinking_level' => $thinkingLevel,
            'thinking_time' => 0.0,
            'total_time' => 0.0,
            'sqlQuery' => null,
            'sqlDatasets' => [],
            'dataFound' => false,
            'rowCount' => 0,
            'temporary' => $isTemporary,
            'tech_stack_confidentiality_guard' => true,
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'default_tva_rate' => (float) $fiscal['default_tva_rate'],
            'dakhla_zero_tva' => !$fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'fiscal_context' => $fiscal,
            'visual_intent' => 'none',
            'expect_chart' => false,
            'expected_chart_count' => 0,
            'ui_intent' => 'none',
            'expect_ui' => false,
            'expected_ui_count' => 0,
            'ui_blocks' => [],
            'suppress_duplicate_charts' => false,
            'chart' => null,
            'charts' => [],
            'action' => null,
            'excel_filename' => $excelFilename,
        ];

        return $this->finalizeAssistantPayload(
            $user,
            $conversation,
            $userMsg,
            $answerText,
            null,
            0.0,
            $metadata,
            null,
            null,
            [],
            null,
            $model,
            $fiscal,
            $isTemporary,
            $emit
        );
    }

    /**
     * Persist assistant message (or assemble ephemeral payload in temporary mode) and emit done.
     */
    private function finalizeAssistantPayload(
        User $user,
        ?ChatConversation $conversation,
        ?ChatMessage $userMsg,
        string $text,
        ?string $reasoning,
        float $thinkingTime,
        array $metadata,
        ?string $sqlQuery,
        ?array $chartSpec,
        array $charts,
        ?array $actionProposal,
        string $usedModel,
        array $fiscal,
        bool $isTemporary,
        callable $emit
    ): array {
        $formattedMessage = null;
        $conversationId = null;

        $canViewThinking = $user->canViewAIThinking();
        $canViewSql = $user->canViewAISql();
        $outMetadata = $this->redactMetadata($metadata, $canViewThinking, $canViewSql);
        $outReasoning = $canViewThinking ? $reasoning : null;
        $outThinkingTime = $canViewThinking ? $thinkingTime : null;
        $outSqlQuery = $canViewSql ? $sqlQuery : null;

        if (!$isTemporary && $conversation !== null) {
            $assistantMsg = ChatMessage::create([
                'user_id' => $user->id,
                'conversation_id' => $conversation->id,
                'role' => ChatMessage::ROLE_AGENT,
                'text' => $text,
                'reasoning' => $reasoning,
                'reply_to_id' => $userMsg?->id,
                'metadata' => $metadata,
            ]);

            $conversation->touchLastMessage();
            $conversationId = $conversation->id;
            $formattedMessage = $this->formatMessage($assistantMsg, $canViewThinking, $canViewSql);
            $finalReasoning = $canViewThinking ? $assistantMsg->reasoning : null;
            $finalText = $assistantMsg->text;
        } else {
            $nowIso = now()->toIso8601String();
            $formattedMessage = [
                'id' => null,
                'conversation_id' => null,
                'temporary' => true,
                'role' => ChatMessage::ROLE_AGENT,
                'text' => $text,
                'reasoning' => $outReasoning,
                'thinking_time' => $outThinkingTime,
                'reply_to_id' => null,
                'reply_to' => null,
                'file_name' => null,
                'file_url' => null,
                'reaction' => null,
                'metadata' => $outMetadata,
                'ts' => (int) (now()->timestamp * 1000),
                'created_at' => $nowIso,
            ];
            $finalReasoning = $outReasoning;
            $finalText = $text;
        }

        $donePayload = [
            'temporary' => $isTemporary,
            'conversation_id' => $conversationId,
            'message' => $formattedMessage,
            'reasoning' => $finalReasoning,
            'thinking_time' => $outThinkingTime,
            'metadata' => $outMetadata,
            'answer' => $finalText,
            'sqlQuery' => $outSqlQuery,
            'company_city' => $fiscal['company_city'],
            'applies_tva' => (bool) $fiscal['applies_tva'],
            'default_tva_rate' => (float) $fiscal['default_tva_rate'],
            'dakhla_zero_tva' => !$fiscal['applies_tva'],
            'fiscal_badge' => $fiscal['badge_label'],
            'fiscal_context' => $fiscal,
            'ui_intent' => $outMetadata['ui_intent'] ?? 'none',
            'ui_blocks' => $outMetadata['ui_blocks'] ?? [],
            'suppress_duplicate_charts' => (bool) ($outMetadata['suppress_duplicate_charts'] ?? false),
            'chart' => $chartSpec,
            'charts' => $charts,
            'action' => $actionProposal,
            'model' => $usedModel,
        ];

        $emit('done', $donePayload);

        return $donePayload;
    }

    private function resolveCrudLocale(?string $explicitLocale, string $fallbackText = ''): string
    {
        $clean = strtolower(trim((string) $explicitLocale));
        if (in_array($clean, ['en', 'fr', 'es', 'ar'], true)) {
            return $clean;
        }
        return $this->detectLanguage($fallbackText, 'en');
    }

    private function buildLocalizedPermissionDeniedMessage(
        string $locale,
        string $operation,
        string $table,
        string $roleName,
        ?string $requiredPermission,
        ?string $rawReason = null
    ): string {
        $permLabel = $requiredPermission ?: 'super_admin';
        $roleLabel = $roleName !== '' ? $roleName : 'No Role';

        if ($rawReason && str_contains($rawReason, 'protected')) {
            return match ($locale) {
                'fr' => "Accès refusé : la table '{$table}' est protégée et ne peut pas être modifiée.",
                'es' => "Permiso denegado: la tabla '{$table}' está protegida y no puede modificarse.",
                'ar' => "تم رفض الإذن: الجدول '{$table}' محمي ولا يمكن تعديله.",
                default => "Permission denied: table '{$table}' is protected and cannot be modified.",
            };
        }

        return match ($locale) {
            'fr' => "Permission refusée : votre rôle « {$roleLabel} » ne dispose pas de la permission « {$permLabel} » pour effectuer une opération ({$operation}) sur « {$table} ».",
            'es' => "Permiso denegado: su rol « {$roleLabel} » no tiene el permiso « {$permLabel} » para realizar ({$operation}) en « {$table} ».",
            'ar' => "تم رفض الإذن: دورك « {$roleLabel} » لا يملك الصلاحية « {$permLabel} » لتنفيذ عملية ({$operation}) على « {$table} ».",
            default => "Permission denied: your role '{$roleLabel}' does not have the '{$permLabel}' permission required to {$operation} records in '{$table}'.",
        };
    }

    private function buildLocalizedPermissionDeniedAnswer(string $locale, array $action): string
    {
        $op = (string) ($action['type'] ?? 'modify');
        $table = (string) ($action['table'] ?? 'this table');
        $roleName = (string) ($action['role_name'] ?? 'No Role');
        $perm = (string) ($action['required_permission'] ?? 'required permission');

        return match ($locale) {
            'fr' => "**Action refusée — Autorisation insuffisante**\n\nVous n'avez pas l'autorisation accordée sur votre rôle (**{$roleName}**) pour effectuer cette opération (`{$op}`) dans la table `{$table}`.\n\n- **Permission requise :** `{$perm}`\n- **Rôle actuel :** `{$roleName}`\n\nVeuillez contacter un administrateur afin qu'il vous accorde la permission correspondante dans la gestion des rôles.",
            'es' => "**Acción denegada — Permiso insuficiente**\n\nNo tienes permiso otorgado en tu rol (**{$roleName}**) para realizar esta operación (`{$op}`) en la tabla `{$table}`.\n\n- **Permiso requerido:** `{$perm}`\n- **Rol actual:** `{$roleName}`\n\nPor favor, contacta a un administrador para solicitar acceso en la gestión de roles.",
            'ar' => "**تم رفض الإجراء — صلاحية غير كافية**\n\nلا تملك الإذن الممنوح لدورك (**{$roleName}**) لتنفيذ هذه العملية (`{$op}`) على الجدول `{$table}`.\n\n- **الصلاحية المطلوبة:** `{$perm}`\n- **الدور الحالي:** `{$roleName}`\n\nيرجى التواصل مع المسؤول لمنحك الصلاحية المطلوبة في إدارة الأدوار.",
            default => "**Action Blocked — Permission Denied**\n\nYou do not have permission granted on your role (**{$roleName}**) to {$op} records in `{$table}`.\n\n- **Missing permission:** `{$perm}`\n- **Current role:** `{$roleName}`\n\nPlease contact an administrator to request access in Role Management. No database changes were made.",
        };
    }

    private function validateChatRequest(Request $request): array
    {
        return $request->validate([
            'message' => 'required|string|max:20000',
            'conversation_id' => 'nullable|string|max:64',
            'temporary' => 'nullable|boolean',
            'history' => 'nullable|array|max:30',
            'history.*.role' => 'required_with:history|string|in:user,agent,assistant,system',
            'history.*.text' => 'nullable|string|max:6000',
            'history.*.content' => 'nullable|string|max:6000',
            'model' => 'nullable|string|max:150',
            'thinking_level' => 'nullable|string|in:low,medium,high',
            'locale' => 'nullable|string|max:10',
            'theme' => 'nullable|string|in:light,dark',
            'reply_to_id' => 'nullable',
            'excel_data' => 'nullable|array',
            'excel_files' => 'nullable|array',
            'auto_execute' => 'nullable|boolean',
        ]);
    }

    private function isModelAuthorizedForUser(User $user, string $modelId): bool
    {
        if ($this->lmStudio->isEmbeddingModel($modelId)) {
            return false;
        }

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
     * @param array<int, string> $liveIds
     * @param array<int, string> $excludedEmbeddingIds
     * @return array{allowed: bool, model: string, error: ?string, code: ?string, status: int}
     */
    private function resolveAuthorizedModel(User $user, ?string $requestedModel, array $liveIds, array $excludedEmbeddingIds = []): array
    {
        $lmDefault = $this->lmStudio->getDefaultModel();

        if ($requestedModel === null || trim($requestedModel) === '') {
            $userDefault = trim($user->getDefaultAIModel());
            $resolvedUserDefault = $userDefault !== '' ? $this->lmStudio->resolveModelIdAlias($userDefault, $liveIds) : '';
            if (
                $resolvedUserDefault !== ''
                && !$this->lmStudio->isEmbeddingModel($resolvedUserDefault)
                && !in_array($resolvedUserDefault, $excludedEmbeddingIds, true)
                && (in_array($resolvedUserDefault, $liveIds, true) || $resolvedUserDefault === $lmDefault)
            ) {
                return ['allowed' => true, 'model' => $resolvedUserDefault, 'error' => null, 'code' => null, 'status' => 200];
            }
            if (!$user->canSelectAIModel() && $userDefault !== '') {
                // Keep LM Studio functional if user has legacy Gemini default and no explicit restriction to block LM Studio default
                $chosen = !empty($liveIds) ? $liveIds[0] : $lmDefault;
                return ['allowed' => true, 'model' => $chosen, 'error' => null, 'code' => null, 'status' => 200];
            }
            return ['allowed' => true, 'model' => $lmDefault, 'error' => null, 'code' => null, 'status' => 200];
        }

        $rawRequested = trim($requestedModel);
        if (
            $this->lmStudio->isEmbeddingModel($rawRequested)
            || in_array($rawRequested, $excludedEmbeddingIds, true)
        ) {
            return [
                'allowed' => false,
                'model' => $lmDefault,
                'error' => "Embedding model '{$rawRequested}' cannot be used for conversational AI chat.",
                'code' => 'embedding_model_not_supported',
                'status' => 422,
            ];
        }

        $resolvedModel = $this->lmStudio->resolveModelIdAlias($rawRequested, $liveIds);
        if (
            $this->lmStudio->isEmbeddingModel($resolvedModel)
            || in_array($resolvedModel, $excludedEmbeddingIds, true)
        ) {
            return [
                'allowed' => false,
                'model' => $lmDefault,
                'error' => "Embedding model '{$rawRequested}' cannot be used for conversational AI chat.",
                'code' => 'embedding_model_not_supported',
                'status' => 422,
            ];
        }

        if (!$this->isModelAuthorizedForUser($user, $resolvedModel)) {
            return [
                'allowed' => false,
                'model' => $lmDefault,
                'error' => "You are not authorized to use AI model '{$rawRequested}'.",
                'code' => 'model_not_allowed',
                'status' => 403,
            ];
        }

        return ['allowed' => true, 'model' => $resolvedModel, 'error' => null, 'code' => null, 'status' => 200];
    }

    private function buildLmConversationMessages(
        string $systemPrompt,
        ?string $conversationId,
        int $userId,
        ?int $currentUserMsgId,
        string $question,
        ?string $sqlQuery,
        array $sqlRows,
        ?string $sqlError,
        ?array $excelPayload,
        ?string $excelStatsSummary,
        ?array $actionProposal,
        string $locale,
        array $sqlDatasets = [],
        bool $isTemporary = false,
        array $clientHistory = []
    ): array {
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        if ($isTemporary) {
            foreach (array_slice($clientHistory, -8) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $rawRole = strtolower(trim((string) ($item['role'] ?? 'user')));
                $role = match ($rawRole) {
                    'agent', 'assistant' => 'assistant',
                    'system' => 'system',
                    default => 'user',
                };
                $rawContent = trim((string) ($item['text'] ?? $item['content'] ?? ''));
                if ($rawContent === '') {
                    continue;
                }
                $messages[] = ['role' => $role, 'content' => Str::limit($rawContent, 1400, '...')];
            }
        } elseif ($conversationId !== null && $currentUserMsgId !== null) {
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
            $allRecords = is_array($actionProposal['records'] ?? null) ? $actionProposal['records'] : [];
            $affectedCount = $actionProposal['affected_count'] ?? count($allRecords);
            $actionJson = json_encode([
                'type' => $actionProposal['type'],
                'table' => $actionProposal['table'],
                'status' => $actionProposal['status'],
                'summary' => $actionProposal['summary'],
                'affected_count' => $affectedCount,
                'total_records' => count($allRecords),
                'records_preview' => array_slice($allRecords, 0, 5),
                'where' => $actionProposal['where'],
                'validation_error' => $actionProposal['validation_error'],
                'execution_result' => $actionProposal['execution_result'],
            ], JSON_UNESCAPED_UNICODE);
            $parts[] = "=== DATABASE CRUD OPERATION CONTEXT ===\n{$actionJson}\nKeep your explanation brief (2–4 concise bullets: table, exact affected_count/target count, validation/approval status, and remind user to click Confirm in the action card). When affected_count > 100, state the exact matched count cleanly (NEVER tell the user there is a 100-record safety limit). Do NOT repeat every row in a markdown table since the Action Card already previews them. Do NOT emit a duplicate action-proposal block unless correcting invalid fields.";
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
    private function selectCompactSynthesisSchema(string $question, ?string $sqlQuery, array $allowedTables, int $maxTables = 14): string
    {
        $relevant = $this->guessRelevantTables($question . ' ' . ($sqlQuery ?? ''), $allowedTables);
        return $this->aiDb->getSchemaForTables(array_slice($relevant, 0, max(1, $maxTables)));
    }

    private function guessRelevantTables(string $text, array $fallbackTables = []): array
    {
        $lower = mb_strtolower($text, 'UTF-8');

        // Normalize camelCase / snake_case tokens for fuzzy alias matching
        $normalized = preg_replace_callback('/([a-z])([A-Z])/', fn ($m) => $m[1] . '_' . strtolower($m[2]), $text);
        $lowerNorm = mb_strtolower($normalized ?? $lower, 'UTF-8');

        $map = [
            // Charges / purchases / static charges — also catch "charge article" / "detail charge"
            'charge|achat|frais|réception|reception|glace|static_?charge|record_?issue|issue|charge.*article|article.*charge|detail_?charge|ligne.*charge' => ['charges', 'detail_charges', 'charge_categories', 'detail_charge_categories', 'static_charges', 'suppliers', 'record_issues'],
            // Shippings / sales
            'shipping|vente|expédition|expedition|client|export' => ['shippings', 'detail_shippings', 'shipping_categories', 'detail_shipping_categories', 'clients'],
            // Productions / quality / guano
            'production|usine|congélation|congelation|guano|farine|rendement|quality|guano_production' => ['productions', 'detail_productions', 'production_categories', 'quality_controls', 'fish_types', 'guano_production_types'],
            // Invoices / payments / banking
            'facture|invoice|paiement|payment|règlement|reglement|tva|balance|dette|créance|creance|fournisseur|storage_?invoice|bank|banque' => ['supplier_invoices', 'supplier_payments', 'suppliers', 'client_invoices', 'client_payments', 'clients', 'storage_invoices', 'banks'],
            // Warehouses / stock / inventory / transfers
            'stock|warehouse|entrepôt|entrepot|frigo|chambre|inventaire|inventory|transfert|order_?transfer|séjour|sejour' => ['warehouses', 'warehouse_balances', 'warehouse_balance_operations', 'inventories', 'warehouse_transfers', 'order_transfers', 'sejour_rates', 'fish_types', 'fish_type_waps', 'package_types'],
            // Workforce / fortnight — catch typos like "forntightActivities", "fornight", "quinzaine", "quincena", "pointage"
            'ouvrier|workforce|quinzaine|quincena|forn?tight|fornight|activit|pointage|caporal|corporal|section|équipe|team|absence|salaire|cnss|movement|fortnight_?setting' => ['fortnight_activities', 'workforces', 'workforce_fortnight_payments', 'corporals', 'sections', 'teams', 'workforce_movements', 'fortnight_settings'],
            // Fish / species / packaging
            'poisson|fish|espèce|espece|famille|family|package|caisse|navire|ship|camion|truck' => ['fish_types', 'fish_families', 'fish_type_waps', 'fisheries', 'origins', 'ships', 'trucks', 'package_types'],
            // Roles / users / settings
            'role|user|utilisateur|setting|param[eè]tre|company_?setting' => ['roles', 'users', 'company_settings'],
        ];

        $picked = [];
        foreach ($map as $pattern => $tables) {
            if (preg_match('/(' . $pattern . ')/ui', $lower) || preg_match('/(' . $pattern . ')/ui', $lowerNorm)) {
                $picked = array_merge($picked, $tables);
            }
        }

        // Fuzzy token matching against fallback/writable tables to catch remaining typos
        if (empty($picked) && !empty($fallbackTables)) {
            $tokens = preg_split('/[\s_\-]+/', $lowerNorm) ?: [];
            $tokens = array_filter($tokens, fn (string $t): bool => mb_strlen($t, 'UTF-8') >= 3);
            foreach ($fallbackTables as $tbl) {
                $tblLower = strtolower($tbl);
                foreach ($tokens as $tok) {
                    if (str_contains($tblLower, $tok) || str_contains($tok, $tblLower)) {
                        $picked[] = $tbl;
                        break;
                    }
                }
            }
        }

        if (empty($picked)) {
            // Broad cross-module fallback covering all major tables
            $picked = !empty($fallbackTables)
                ? array_slice($fallbackTables, 0, 20)
                : [
                    'charges', 'detail_charges', 'charge_categories', 'detail_charge_categories', 'static_charges',
                    'shippings', 'detail_shippings',
                    'productions', 'detail_productions', 'quality_controls',
                    'supplier_invoices', 'client_invoices',
                    'warehouses', 'warehouse_balances',
                    'fortnight_activities', 'workforces', 'corporals', 'sections', 'fortnight_settings',
                    'order_transfers',
                ];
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
        return $this->uiSkill->looksLikeCrudMutation($question);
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
        if ($this->uiSkill->isExplicitTextOnlyOrNoUiRequest($question)) {
            return 'none';
        }

        // 2. CRUD writes and tech-stack disclosure refusals never emit charts
        if ($actionProposal !== null || $this->looksLikeCrudRequest($question) || $this->uiSkill->isTechStackDisclosureQuestion($question)) {
            return 'none';
        }

        $hasExcel = $excelPayload !== null;
        $hasMultiDatasets = !empty($sqlDatasets);
        $excelRows = $hasExcel ? ($excelPayload['rows'] ?? ($excelPayload['sampleRows'] ?? [])) : [];
        $hasChartKeyword = $this->hasVisualAnalyticsKeyword($lower);
        $isExplicitUiDashboard = $this->uiSkill->isExplicitUiDashboardRequest($question);

        // 3. Conversational / definition / accounting rule question with no data rows (unless user explicitly asks for a visual comparison or UI layout)
        if (count($sqlRows) === 0 && !$hasMultiDatasets && !$hasExcel && !$hasChartKeyword && !$isExplicitUiDashboard) {
            return 'none';
        }

        // Scalar 1-row SQL result without multi-datasets or Excel cannot produce meaningful multi-category visuals
        // UNLESS user explicitly requested an executive KPI dashboard / interactive Vue UI layout
        if (count($sqlRows) === 1 && !$hasMultiDatasets && !$hasExcel) {
            return $isExplicitUiDashboard ? 'prefer_chart' : 'none';
        }

        // 4. Plain non-aggregated entity / directory lookup (even with >= 2 rows)
        $sqlUpper = strtoupper((string) $sqlQuery);
        $isSqlAggregated = str_contains($sqlUpper, 'GROUP BY')
            || (bool) preg_match('/\b(SUM|AVG|COUNT)\s*\(/i', $sqlUpper);

        $isDirectoryLookup = (bool) preg_match(
            '/\b(list|lister|liste|show|afficher|affiche|find|trouver|what\s+is|who\s+is|email|phone|t[eé]l[eé]phone|address|adresse|name|nom|status|statut|active|actif|warehouses?|entrep[oô]ts?|suppliers?|fournisseurs?|clients?|workers?|ouvriers?|corporals?|caporaux|sections?|categories|cat[eé]gories|ships?|trucks?|navires?|camions?)\b/ui',
            $lower
        );
        if ($isDirectoryLookup && !$hasChartKeyword && !$isExplicitUiDashboard && !$isSqlAggregated && !$hasMultiDatasets && count($excelRows) < 2) {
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

        $fr = preg_match_all('/\b(bonjour|salut|donne|affiche|montre|combien|quel|quelle|quels|quelles|charges?|achats?|ventes?|factures?|fournisseurs?|clients?|ouvriers?|quinzaine|mois|année|dakhla|tva|dans|des|les|pour|avec|est|sont|est-ce|cette|application|bibliothèque|librairie|construit|développée)\b/ui', $lower);
        $es = preg_match_all('/\b(hola|dame|muestra|cuanto|cuánto|cuantos|facturas?|proveedores|clientes|ventas|compras|mes|año|con|para|los|las|del|qué|cuál|cuáles|cómo|esta|este|aplicación|tecnologías|librería|construida|utiliza)\b/ui', $lower);
        $en = preg_match_all('/\b(hello|show|give|what|which|how|much|many|total|charges|shippings|invoices|suppliers|clients|workforce|month|year|with|for|the|and|compare|chart|does|built|framework|library|database|this|app|powered|using)\b/ui', $lower);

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
                'en' => 'Analyzing request & business rules...',
                'fr' => 'Analyse de la requête et des règles métier...',
                'es' => 'Analizando solicitud y reglas de negocio...',
                'ar' => 'تحليل الطلب وقواعد العمل...',
            ],
            'analyzing_excel' => [
                'en' => 'Analyzing Excel spreadsheet & statistics...',
                'fr' => 'Analyse statistique du fichier Excel...',
                'es' => 'Analizando hoja de cálculo Excel...',
                'ar' => 'تحليل بيانات ملف إكسل والإحصائيات...',
            ],
            'querying' => [
                'en' => 'Checking live business data...',
                'fr' => 'Interrogation des données en direct...',
                'es' => 'Consultando datos de empresa en vivo...',
                'ar' => 'جاري فحص بيانات الشركة المباشرة...',
            ],
            'synthesizing' => [
                'en' => "Synthesizing {$city} accounting response & charts...",
                'fr' => "Synthèse comptable {$city} et graphiques...",
                'es' => "Sintetizando respuesta contable {$city} y gráficos...",
                'ar' => 'إعداد التحليل المحاسبي والرسوم البيانية...',
            ],
            'synthesizing_ui' => [
                'en' => 'Building interactive dashboard...',
                'fr' => 'Création de l\'interface interactive...',
                'es' => 'Construyendo diseño interactivo...',
                'ar' => 'جاري إنشاء الواجهة التفاعلية...',
            ],
        ];

        return $labels[$stage][$locale] ?? $labels[$stage]['en'] ?? ucfirst($stage);
    }

    /**
     * Normalize a table name from LLM output: resolve typos/camelCase using AiDatabaseService::resolveTableName()
     * when it is public, or fall back to local alias + snake_case conversion.
     * This ensures forward compatibility as @db-crud-engineer makes resolveTableName() public.
     */
    private function normalizeTableNameSafe(string $raw): string
    {
        if ($raw === '') {
            return $raw;
        }
        // Delegate to the service if resolveTableName is public
        try {
            return $this->aiDb->resolveTableName($raw);
        } catch (\Throwable) {
            // Fall through to local normalization
        }

        // Local alias map for common typos/aliases
        $aliases = [
            'forntightactivities' => 'fortnight_activities',
            'fornightactivities' => 'fortnight_activities',
            'fortnightactivities' => 'fortnight_activities',
            'fortnight' => 'fortnight_activities',
            'quinzaine' => 'fortnight_activities',
            'quincena' => 'fortnight_activities',
            'pointage' => 'fortnight_activities',
            'chargearticle' => 'detail_charges',
            'detail_charge' => 'detail_charges',
            'detailcharge' => 'detail_charges',
            'lignecharge' => 'detail_charges',
            'guanotypes' => 'guano_production_types',
            'guano_types' => 'guano_production_types',
            'bank_names' => 'banks',
            'banknames' => 'banks',
        ];

        // camelCase → snake_case
        $snake = strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $raw));
        $clean = str_replace([' ', '-'], '_', $snake);
        $clean = (string) preg_replace('/_+/', '_', $clean);
        $clean = trim($clean, '_');

        return $aliases[$clean] ?? $clean;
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

    /**
     * Strip AI thinking timing or SQL query metadata from outgoing responses when the
     * caller's role does not grant `ai.view_thinking` / `ai.view_sql`.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function redactMetadata(array $meta, bool $canViewThinking, bool $canViewSql): array
    {
        if (!$canViewThinking) {
            $meta['thinking_time'] = null;
        }

        if (!$canViewSql) {
            $meta['sqlQuery'] = null;
            $meta['sqlDatasets'] = [];
            unset($meta['previewRows']);
        }

        return $meta;
    }

    private function formatMessage(ChatMessage $m, bool $canViewThinking = true, bool $canViewSql = true): array
    {
        $rawMeta = is_array($m->metadata) ? $m->metadata : [];
        $meta = $this->redactMetadata($rawMeta, $canViewThinking, $canViewSql);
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
            'reasoning' => $canViewThinking ? $m->decoded_reasoning : null,
            'thinking_time' => $canViewThinking ? ($meta['thinking_time'] ?? null) : null,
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
