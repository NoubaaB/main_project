<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\AiAttachment;
use App\Models\AiConversation;
use App\Models\AiExport;
use App\Models\AiMessage;
use App\Models\AiMutationProposal;
use App\Models\AiToolCall;
use App\Models\User;
use App\Services\Ai\Agent\AiAgentOrchestrator;
use App\Services\Ai\Agent\AiPermissionGuard;
use App\Services\Ai\Agent\AiSegmentPermissionGuard;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\AiContentSanitizer;
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\AiTriggerEvaluatorService;
use App\Services\Ai\AiUiBlueprintService;
use App\Services\Ai\AppRouteCatalogService;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\UnslothClient;
use App\Services\Ai\ImageExtraction\AiImageExtractionService;
use App\Services\Ai\ImageExtraction\ImageExtractionPermissionGuard;
use App\Services\Ai\Multimodal\AiFileIngestService;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Charges\ChargeReminderIntentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AiAssistantController extends Controller
{
    private AiAgentOrchestrator $orchestrator;
    private AiToolRegistry $toolRegistry;
    private AiProposalToolRegistry $proposalToolRegistry;
    private AiPermissionGuard $permissionGuard;
    private AiSegmentPermissionGuard $segmentGuard;
    private AiToolExecutionLogger $toolLogger;
    private AiFileIngestService $fileIngest;
    private AiMutationAuditService $mutationAudit;
    private ChargeReminderIntentService $chargeReminderIntent;
    private AiImageExtractionService $imageExtraction;
    private ImageExtractionPermissionGuard $imageExtractionGuard;

    public function __construct(
        private UnslothClient $lm,
        private ErpSchemaInspector $schemaInspector,
        private AppRouteCatalogService $routeCatalog,
        private DakhlaFiscalPromptBuilder $promptBuilder,
        private AiUiBlueprintService $uiBlueprint,
        private AiCrudExecutorService $crudExecutor,
        private AiTriggerEvaluatorService $triggerEvaluator,
        ?AiAgentOrchestrator $orchestrator = null,
        ?AiToolRegistry $toolRegistry = null,
        ?AiPermissionGuard $permissionGuard = null,
        ?AiToolExecutionLogger $toolLogger = null,
        ?AiFileIngestService $fileIngest = null,
        ?AiProposalToolRegistry $proposalToolRegistry = null,
        ?AiMutationAuditService $mutationAudit = null,
        ?ChargeReminderIntentService $chargeReminderIntent = null,
        ?AiImageExtractionService $imageExtraction = null,
        ?ImageExtractionPermissionGuard $imageExtractionGuard = null,
        ?AiSegmentPermissionGuard $segmentGuard = null
    ) {
        $this->orchestrator = $orchestrator ?? app(AiAgentOrchestrator::class);
        $this->toolRegistry = $toolRegistry ?? app(AiToolRegistry::class);
        $this->permissionGuard = $permissionGuard ?? app(AiPermissionGuard::class);
        $this->segmentGuard = $segmentGuard ?? app(AiSegmentPermissionGuard::class);
        $this->toolLogger = $toolLogger ?? app(AiToolExecutionLogger::class);
        $this->fileIngest = $fileIngest ?? app(AiFileIngestService::class);
        $this->proposalToolRegistry = $proposalToolRegistry ?? app(AiProposalToolRegistry::class);
        $this->mutationAudit = $mutationAudit ?? app(AiMutationAuditService::class);
        $this->chargeReminderIntent = $chargeReminderIntent ?? app(ChargeReminderIntentService::class);
        $this->imageExtraction = $imageExtraction ?? app(AiImageExtractionService::class);
        $this->imageExtractionGuard = $imageExtractionGuard ?? app(ImageExtractionPermissionGuard::class);
    }

    /**
     * Return live fresh-DB per-segment AI capabilities and explicit permission flags
     * for the authenticated caller (zero Super Admin / Admin bypass).
     */
    public function segmentCapabilities(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'ok' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        return response()->json(array_merge(
            ['ok' => true],
            $this->segmentGuard->capabilitiesFor($user)
        ));
    }

    /**
     * Discover all non-embedding LLMs/VLMs from the AI Engine filtered by user RBAC authorization.
     */
    public function models(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $refresh = $request->boolean('refresh');

        $online = false;
        $error = null;
        $discovered = [];

        try {
            $discovered = $this->lm->listLlmModels($refresh);
            $online = !empty($discovered);
        } catch (Throwable $e) {
            $rawError = $e->getMessage();
            $error = $this->lm->sanitizeClientError($rawError);
            Log::warning('[AiAssistantController] Model discovery failed: ' . $rawError);
        }

        $authorized = [];
        foreach ($discovered as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = trim((string) ($entry['id'] ?? $entry['key'] ?? ''));
            if ($id === '' || $this->lm->isEmbeddingModel($id, $entry)) {
                continue;
            }
            if (!$user->isModelAllowed($id)) {
                continue;
            }
            $label = (string) ($entry['display_name'] ?? $entry['name'] ?? $entry['slug'] ?? $id);
            $authorized[] = array_merge($entry, [
                'id' => $id,
                'key' => $id,
                'label' => $label,
                'display_label' => $label,
                'display_name' => $label,
                'name' => $label,
                'is_embedding' => false,
            ]);
        }

        $userDefaultRaw = $user->getDefaultAIModel();
        $availableIds = array_column($authorized, 'id');
        $resolvedDefault = !empty($availableIds)
            ? $this->lm->resolveModelIdAlias($userDefaultRaw, $availableIds)
            : $userDefaultRaw;

        if (!empty($availableIds) && !in_array($resolvedDefault, $availableIds, true)) {
            $loadedFirst = collect($authorized)->first(fn (array $m) => !empty($m['is_loaded']));
            $resolvedDefault = (string) ($loadedFirst['id'] ?? $authorized[0]['id']);
        }

        if (empty($authorized) && !$this->lm->isEmbeddingModel($userDefaultRaw)) {
            $fallbackMeta = collect(User::allAiModelsCatalog())
                ->first(fn (array $m) => strcasecmp((string) ($m['id'] ?? ''), $userDefaultRaw) === 0);
            $slug = str_contains($userDefaultRaw, '/')
                ? substr($userDefaultRaw, strrpos($userDefaultRaw, '/') + 1)
                : $userDefaultRaw;
            $label = (string) ($fallbackMeta['name'] ?? $slug);
            $fallbackModes = is_array($fallbackMeta['thinking_modes'] ?? null) && !empty($fallbackMeta['thinking_modes'])
                ? array_values($fallbackMeta['thinking_modes'])
                : ['off', 'low', 'medium', 'high'];
            $fallbackEfforts = is_array($fallbackMeta['reasoning_effort_options'] ?? null)
                ? array_values($fallbackMeta['reasoning_effort_options'])
                : array_values(array_filter(
                    $fallbackModes,
                    static fn (string $m): bool => in_array($m, UnslothClient::THINKING_EFFORT_ORDER, true)
                ));
            $fallbackDefaultMode = is_string($fallbackMeta['default_thinking_mode'] ?? null) && in_array($fallbackMeta['default_thinking_mode'], $fallbackModes, true)
                ? $fallbackMeta['default_thinking_mode']
                : (in_array('medium', $fallbackModes, true) ? 'medium' : $fallbackModes[0]);

            $authorized[] = [
                'id' => $userDefaultRaw,
                'key' => $userDefaultRaw,
                'slug' => $slug,
                'name' => $label,
                'label' => $label,
                'display_label' => $label,
                'display_name' => $label,
                'publisher' => null,
                'type' => 'llm',
                'is_loaded' => false,
                'state' => 'not-loaded',
                'is_default' => true,
                'is_embedding' => false,
                'supports_reasoning' => count(array_filter($fallbackModes, static fn (string $m): bool => !in_array($m, UnslothClient::THINKING_OFF_MODES, true))) > 0,
                'reasoning_style' => null,
                'reasoning_always_on' => false,
                'reasoning_effort_options' => $fallbackEfforts,
                'thinking_modes' => $fallbackModes,
                'default_thinking_mode' => $fallbackDefaultMode,
                'thinking_mode_options' => UnslothClient::buildThinkingModeOptions($fallbackModes, $fallbackDefaultMode, $fallbackEfforts),
                'supports_vision' => false,
                'supports_tools' => false,
                'capabilities_detected' => false,
                'capabilities_source' => null,
                'tag' => $online ? UnslothClient::TAG_AVAILABLE : 'Fallback',
            ];
            $resolvedDefault = $userDefaultRaw;
        }

        return response()->json([
            'ok' => true,
            'online' => $online,
            'models' => array_values($authorized),
            'default_model' => $resolvedDefault,
            'can_select_model' => $user->canSelectAIModel(),
            'can_view_thinking' => $user->canViewAIThinking(),
            'can_view_sql' => $user->canViewAISql(),
            'error' => $error,
        ]);
    }

    /**
     * Load the selected LLM model into AI Engine memory on demand.
     */
    public function loadModel(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'model' => 'required|string|max:200',
            'context_length' => 'nullable|integer|min:512|max:1048576',
        ]);

        $requested = trim((string) $validated['model']);
        if ($this->lm->isEmbeddingModel($requested)) {
            return response()->json([
                'ok' => false,
                'message' => 'Embedding models cannot be loaded for AI chat.',
            ], 422);
        }

        if (!$user->canSelectAIModel()) {
            return response()->json([
                'ok' => false,
                'message' => 'You do not have permission to switch or load AI models.',
                'required_permission' => 'ai.select_model',
            ], 403);
        }

        $resolved = $this->lm->resolveModelIdAlias($requested);
        if ($this->lm->isEmbeddingModel($resolved)) {
            return response()->json([
                'ok' => false,
                'message' => 'Embedding models cannot be loaded for AI chat.',
            ], 422);
        }

        if (!$user->isModelAllowed($resolved) && !$user->isModelAllowed($requested)) {
            return response()->json([
                'ok' => false,
                'message' => 'Selected AI model is not authorized for your role.',
                'required_permission' => 'ai.select_model',
            ], 403);
        }

        try {
            $result = $this->lm->loadModel(
                $resolved,
                isset($validated['context_length']) ? (int) $validated['context_length'] : null
            );

            return response()->json(array_merge(['ok' => true], $result));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::warning('[AiAssistantController] loadModel failed: ' . $e->getMessage());

            return response()->json([
                'ok' => false,
                'message' => $this->lm->sanitizeClientError($e->getMessage()),
            ], 502);
        }
    }

    /**
     * Unload an active LLM model from AI Engine memory.
     */
    public function unloadModel(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'model' => 'required|string|max:200',
        ]);

        if (!$user->canSelectAIModel()) {
            return response()->json([
                'ok' => false,
                'message' => 'You do not have permission to switch or unload AI models.',
                'required_permission' => 'ai.select_model',
            ], 403);
        }

        $requested = trim((string) $validated['model']);
        if ($this->lm->isEmbeddingModel($requested)) {
            return response()->json([
                'ok' => false,
                'message' => 'Embedding models cannot be unloaded via AI chat.',
            ], 422);
        }

        $resolved = $this->lm->resolveModelIdAlias($requested);
        if ($this->lm->isEmbeddingModel($resolved)) {
            return response()->json([
                'ok' => false,
                'message' => 'Embedding models cannot be unloaded via AI chat.',
            ], 422);
        }

        if (!$user->isModelAllowed($resolved) && !$user->isModelAllowed($requested)) {
            return response()->json([
                'ok' => false,
                'message' => 'Selected AI model is not authorized for your role.',
                'required_permission' => 'ai.select_model',
            ], 403);
        }

        try {
            $result = $this->lm->unloadModel($resolved);

            return response()->json(array_merge(['ok' => true], $result));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::warning('[AiAssistantController] unloadModel failed: ' . $e->getMessage());

            return response()->json([
                'ok' => false,
                'message' => $this->lm->sanitizeClientError($e->getMessage()),
            ], 502);
        }
    }

    /**
     * Inspect application routes authorized for the current user (used for route chips & diagnostics).
     */
    public function routes(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $routes = $this->routeCatalog->getRoutesForUser($user, $request->boolean('refresh'));

        return response()->json([
            'ok' => true,
            'routes' => $routes,
            'count' => count($routes),
        ]);
    }

    /**
     * List native AI agent tools currently authorized for the authenticated user.
     */
    public function tools(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $authorized = $this->toolRegistry->getAuthorizedTools($user);

        $tools = [];
        foreach ($authorized as $tool) {
            $tools[] = [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'read_only' => $tool->isReadOnly(),
                'timeout_seconds' => $tool->timeoutSeconds(),
                'required_permissions' => $tool->requiredPermissions(),
                'parameters' => $tool->parametersSchema(),
            ];
        }

        $proposalTools = [];
        foreach ($this->proposalToolRegistry->getAuthorizedTools($user) as $pTool) {
            $proposalTools[] = [
                'name' => $pTool->name(),
                'description' => $pTool->description(),
                'read_only' => $pTool->isReadOnly(),
                'timeout_seconds' => $pTool->timeoutSeconds(),
                'required_permissions' => $pTool->requiredPermissions(),
                'parameters' => $pTool->parametersSchema(),
            ];
        }

        return response()->json([
            'ok' => true,
            'tools' => $tools,
            'proposal_tools' => $proposalTools,
            'count' => count($tools),
        ]);
    }

    /**
     * Query paginated native AI tool execution audit logs scoped to the user (or filterable by admins).
     */
    public function toolCalls(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('role');

        $canInspectAllUsers = $user->isSuperAdmin() || $user->hasPermission('users.manage');
        $query = AiToolCall::query();

        if (!$canInspectAllUsers) {
            $query->forUser($user);
        } elseif ($request->filled('user_id') && is_numeric($request->input('user_id'))) {
            $query->forUser((int) $request->input('user_id'));
        }

        if ($request->filled('agent_run_id')) {
            $runId = trim((string) $request->input('agent_run_id'));
            if ($runId !== '') {
                $query->forRun($runId);
            }
        }

        if ($request->filled('conversation_id') && is_numeric($request->input('conversation_id'))) {
            $query->where('conversation_id', (int) $request->input('conversation_id'));
        }

        if ($request->filled('tool_name')) {
            $toolName = trim((string) $request->input('tool_name'));
            if ($toolName !== '') {
                $query->where('tool_name', $toolName);
            }
        }

        if ($request->filled('status')) {
            $status = trim((string) $request->input('status'));
            if ($status !== '') {
                $query->where('status', $status);
            }
        }

        if ($request->boolean('incomplete_only')) {
            $query->incomplete();
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 25)));
        $paginator = $query->orderByDesc('id')->paginate($perPage);
        $canViewSql = $user->canViewAISql();

        return response()->json([
            'ok' => true,
            'tool_calls' => $paginator->getCollection()
                ->map(fn (AiToolCall $row): array => $row->toClientSummary($canViewSql))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Upload a multimodal attachment (image, spreadsheet, PDF, document) strictly owned by the authenticated user.
     */
    public function uploadAttachment(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'file' => 'required|file|max:20480',
            'conversation_id' => 'nullable|integer|min:1',
            'incognito' => 'nullable|boolean',
        ]);

        $incognito = (bool) ($validated['incognito'] ?? false);
        $conversationId = null;
        if (!$incognito && !empty($validated['conversation_id'])) {
            $conv = AiConversation::forUser($user)->find((int) $validated['conversation_id']);
            if (!$conv) {
                return response()->json(['ok' => false, 'message' => 'Conversation not found.'], 404);
            }
            $conversationId = $conv->id;
        }

        try {
            $attachment = $this->fileIngest->ingestUploadedFile($user, $request->file('file'), [
                'conversation_id' => $conversationId,
                'incognito' => $incognito,
            ]);

            return response()->json([
                'ok' => true,
                'attachment' => $attachment->toClientPayload(),
                'snackbar' => [
                    'show' => true,
                    'title' => 'File Uploaded',
                    'subtitle' => $attachment->original_name,
                    'actor_name' => $user->name,
                    'color' => '#42A5F5',
                    'icon' => 'mdi-paperclip-check',
                    'timestamp' => now()->toIso8601String(),
                ],
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            Log::warning('[AiAssistantController] Attachment upload failed: ' . $e->getMessage(), [
                'user_id' => $user->id,
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Failed to process uploaded file.',
            ], 422);
        }
    }

    /**
     * Return safe attachment metadata for the owning user only.
     */
    public function showAttachment(Request $request, string $uuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $attachment = AiAttachment::forUser($user)->notExpired()->where('uuid', trim($uuid))->first();
        if (!$attachment) {
            return response()->json(['ok' => false, 'message' => 'Attachment not found.'], 404);
        }

        return response()->json([
            'ok' => true,
            'attachment' => $attachment->toClientPayload(),
        ]);
    }

    /**
     * Stream an authenticated image preview strictly to its owning user.
     */
    public function previewAttachment(Request $request, string $uuid)
    {
        /** @var User $user */
        $user = $request->user();
        $attachment = AiAttachment::forUser($user)->notExpired()->where('uuid', trim($uuid))->first();
        if (!$attachment || $attachment->kind !== AiAttachment::KIND_IMAGE) {
            return response()->json(['ok' => false, 'message' => 'Image attachment not found.'], 404);
        }

        $disk = $attachment->storage_disk ?: 'local';
        if (!$attachment->storage_path || !Storage::disk($disk)->exists($attachment->storage_path)) {
            return response()->json(['ok' => false, 'message' => 'Stored file is missing.'], 404);
        }

        return response()->file(Storage::disk($disk)->path($attachment->storage_path), [
            'Content-Type' => $attachment->mime_type ?: 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Download a private AI attachment strictly to its owning user.
     */
    public function downloadAttachment(Request $request, string $uuid)
    {
        /** @var User $user */
        $user = $request->user();
        $attachment = AiAttachment::forUser($user)->notExpired()->where('uuid', trim($uuid))->first();
        if (!$attachment) {
            return response()->json(['ok' => false, 'message' => 'Attachment not found.'], 404);
        }

        $disk = $attachment->storage_disk ?: 'local';
        if (!$attachment->storage_path || !Storage::disk($disk)->exists($attachment->storage_path)) {
            return response()->json(['ok' => false, 'message' => 'Stored file is missing.'], 404);
        }

        return response()->download(
            Storage::disk($disk)->path($attachment->storage_path),
            $attachment->original_name,
            [
                'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }

    /**
     * Soft-delete a user-owned AI attachment and remove its private storage file.
     */
    public function deleteAttachment(Request $request, string $uuid): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $attachment = AiAttachment::forUser($user)->notExpired()->where('uuid', trim($uuid))->first();
        if (!$attachment) {
            return response()->json(['ok' => false, 'message' => 'Attachment not found.'], 404);
        }

        $name = $attachment->original_name;
        $this->fileIngest->deleteAttachment($attachment);

        return response()->json([
            'ok' => true,
            'deleted' => true,
            'uuid' => $uuid,
            'snackbar' => [
                'show' => true,
                'title' => 'Attachment Removed',
                'subtitle' => $name,
                'actor_name' => $user->name,
                'color' => '#42A5F5',
                'icon' => 'mdi-paperclip-remove',
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Real-time CoT SSE streaming chat endpoint (loading_model -> meta -> querying_db/excel -> thinking -> answer -> ui/action/trigger -> done).
     */
    public function chatStream(Request $request): StreamedResponse|JsonResponse
    {
        $prepared = $this->prepareChatContext($request);
        if ($prepared instanceof JsonResponse) {
            return $prepared;
        }

        if ($this->shouldHandleChargeReminderTurn($prepared)) {
            return $this->handleChargeReminderChat($prepared, true);
        }

        $imageExtractionTurn = $this->resolveImageExtractionTurn($prepared);
        if ($imageExtractionTurn !== null) {
            return $this->handleImageExtractionChat($prepared, $imageExtractionTurn, true);
        }

        return response()->stream(function () use ($prepared): void {
            @set_time_limit(max(360, $this->lm->getTimeout() * 2 + 60));
            @ignore_user_abort(true);

            /** @var User $user */
            $user = $prepared['user'];
            $prompt = $prepared['prompt'];
            $incognito = $prepared['incognito'];
            $targetModel = $prepared['model'];
            $thinkingMode = $prepared['thinking_mode'];
            $autoExecute = $prepared['auto_execute'];
            $excelData = $prepared['excel_data'];
            $excelMeta = $prepared['excel_meta'];
            /** @var EloquentCollection<int, AiAttachment> $attachments */
            $attachments = $prepared['attachments'];
            /** @var AiConversation|null $conversation */
            $conversation = $prepared['conversation'];
            /** @var AiMessage|null $replyTo */
            $replyTo = $prepared['reply_to'];

            $canViewThinking = $user->canViewAIThinking();
            $canViewSql = $user->canViewAISql();

            try {
                // Step 1: Ensure selected model is loaded in the AI Engine (emitting loading_model stage if needed)
                $this->ensureModelLoadedIfNeeded($targetModel, function (array $stagePayload): void {
                    $this->emitSse('stage', $stagePayload);
                });
                $thinkingMode = $this->lm->resolveThinkingModeForModel($targetModel, $thinkingMode);

                $visionCheck = $this->validateTurnVisionSupport($user, $targetModel, $attachments);
                if ($visionCheck !== null) {
                    $this->emitSse('error', $visionCheck);
                    return;
                }

                $contextLength = $this->resolveModelContextLength($targetModel);

                // Step 2: Persist user turn (only when NOT incognito), classify intent & emit meta
                $intentInfo = $this->classifyIntent($prompt, !empty($excelData));
                $userMessage = null;

                if (!$incognito) {
                    if ($conversation === null) {
                        $conversation = AiConversation::create([
                            'user_id' => $user->id,
                            'title' => $this->deriveConversationTitle($prompt, $excelMeta, $attachments),
                            'model_id' => $targetModel,
                            'thinking_mode' => $thinkingMode,
                            'last_message_at' => now(),
                        ]);
                    }

                    $userMessage = AiMessage::create([
                        'conversation_id' => $conversation->id,
                        'user_id' => $user->id,
                        'reply_to_id' => $replyTo?->id,
                        'role' => 'user',
                        'content' => $prompt,
                        'model_id' => $targetModel,
                        'thinking_mode' => $thinkingMode,
                        'excel_meta' => !empty($excelMeta) ? $excelMeta : null,
                    ]);

                    $this->attachTurnAttachments($attachments, $conversation, $userMessage);
                }

                $useNativeAgent = $this->shouldUseNativeAgent($user, $targetModel, $intentInfo, $excelData, $attachments->all());

                if ($useNativeAgent) {
                    $authorizedTools = array_merge(
                        $this->toolRegistry->getAuthorizedTools($user),
                        $this->proposalToolRegistry->getAuthorizedTools($user)
                    );

                    $this->emitSse('meta', [
                        'conversation_id' => $conversation?->id,
                        'user_message_id' => $userMessage?->id,
                        'model' => $targetModel,
                        'thinking_mode' => $thinkingMode,
                        'incognito' => $incognito,
                        'intent' => $intentInfo['intent'],
                        'agent_mode' => 'native_tools',
                        'available_tools' => array_values(array_map(
                            static fn (AiToolInterface $tool): string => $tool->name(),
                            $authorizedTools
                        )),
                        'attachments' => $attachments->map(fn (AiAttachment $a) => $a->toClientPayload())->values()->all(),
                        'permissions' => [
                            'select_model' => $user->canSelectAIModel(),
                            'view_thinking' => $canViewThinking,
                            'view_sql' => $canViewSql,
                        ],
                    ]);

                    $messages = $this->buildNativeAgentMessages(
                        $user,
                        $prompt,
                        $authorizedTools,
                        $conversation,
                        $userMessage,
                        $replyTo,
                        $contextLength,
                        $attachments->all()
                    );

                    $thinkingDeltaEmitted = false;
                    $thinkingDoneEmitted = false;
                    $streamedProposals = [];
                    $fenceProcessor = $this->createStreamFenceProcessor(
                        function (string $text) use (&$thinkingDoneEmitted): void {
                            if (!$thinkingDoneEmitted) {
                                $thinkingDoneEmitted = true;
                                $this->emitSse('thinking_done', ['elapsed_ms' => 0, 'has_reasoning' => false]);
                            }
                            $this->emitSse('answer_delta', ['delta' => $text]);
                        },
                        function (): void {
                            $this->emitSse('stage', [
                                'stage' => 'synthesizing',
                                'label' => 'Rendering structured view...',
                            ]);
                        }
                    );

                    $agentResult = $this->orchestrator->run(
                        $user,
                        $messages,
                        $targetModel,
                        [
                            'stream' => true,
                            'thinking_mode' => $thinkingMode,
                            'incognito' => $incognito,
                            'conversation_id' => $conversation?->id,
                            'can_view_sql' => $canViewSql,
                            'can_view_thinking' => $canViewThinking,
                            'attachment_uuids' => $attachments->pluck('uuid')->all(),
                        ],
                        [
                            'onStage' => fn (array $stage) => $this->emitSse('stage', $stage),
                            'onToolStart' => fn (array $payload) => $this->emitSse('tool_start', $payload),
                            'onToolResult' => fn (array $payload) => $this->emitSse('tool_result', $payload),
                            'onMutationProposal' => function (array $proposal) use (&$streamedProposals): void {
                                $streamedProposals[] = $proposal;
                                $this->emitSse('mutation_proposal', ['proposal' => $proposal]);
                            },
                            'onSql' => function (array $sqlEvent) use ($canViewSql): void {
                                if ($canViewSql) {
                                    $this->emitSse('sql', $sqlEvent);
                                }
                            },
                            'onUi' => function (array $uiItems): void {
                                $this->emitSse('ui', ['ui_components' => $uiItems]);
                            },
                            'onThinkingDelta' => function (string $delta, int $elapsedMs) use ($canViewThinking, &$thinkingDeltaEmitted): void {
                                if (!$canViewThinking) {
                                    return;
                                }
                                $thinkingDeltaEmitted = true;
                                $this->emitSse('thinking_delta', [
                                    'delta' => $delta,
                                    'elapsed_ms' => $elapsedMs,
                                ]);
                            },
                            'onThinkingDone' => function (int $elapsedMs, bool $hasReasoning) use (&$thinkingDoneEmitted, $canViewThinking): void {
                                if ($thinkingDoneEmitted) {
                                    return;
                                }
                                $thinkingDoneEmitted = true;
                                $this->emitSse('thinking_done', [
                                    'elapsed_ms' => $elapsedMs,
                                    'has_reasoning' => $canViewThinking ? $hasReasoning : false,
                                ]);
                            },
                            'onAnswerDelta' => $fenceProcessor['onDelta'],
                            'onAnswerReset' => function (array $payload) use ($fenceProcessor): void {
                                ($fenceProcessor['reset'])();
                                $this->emitSse('answer_reset', [
                                    'reason' => (string) ($payload['reason'] ?? 'tool_round'),
                                    'round' => isset($payload['round']) ? (int) $payload['round'] : null,
                                ]);
                            },
                            'shouldAbort' => fn (): bool => !app()->runningUnitTests() && connection_aborted() === 1,
                        ]
                    );

                    ($fenceProcessor['flush'])(true);
                    $visibleAnswer = ($fenceProcessor['getVisibleAnswer'])();

                    $agentUiComponents = is_array($agentResult['ui_components'] ?? null) ? $agentResult['ui_components'] : [];
                    $agentExportUuids = is_array($agentResult['export_uuids'] ?? null) ? $agentResult['export_uuids'] : [];
                    $agentProposals = !empty($streamedProposals)
                        ? $streamedProposals
                        : (is_array($agentResult['mutation_proposals'] ?? null) ? $agentResult['mutation_proposals'] : []);
                    $agentActionPayload = null;
                    if (!empty($agentProposals)) {
                        $latestProposal = end($agentProposals);
                        if (is_array($latestProposal)) {
                            $agentActionPayload = array_merge(['kind' => 'mutation_proposal'], $latestProposal);
                        }
                    }

                    $rawClean = trim((string) ($agentResult['content'] ?? ''));
                    $hasMultipleRounds = ((int) ($agentResult['rounds'] ?? 1)) > 1;
                    $cleanAnswer = AiContentSanitizer::stripLeakedToolCallXml(
                        $this->uiBlueprint->stripResidualFences(
                            $rawClean !== '' ? $rawClean : ($hasMultipleRounds ? '' : $visibleAnswer)
                        )
                    );
                    $isAbortedEmpty = !empty($agentResult['aborted']) && $cleanAnswer === '' && empty($agentUiComponents) && empty($agentActionPayload);

                    if ($cleanAnswer === '' && !$isAbortedEmpty) {
                        $cleanAnswer = $this->buildEmptyAnswerFallback($agentActionPayload, null, $agentUiComponents);
                    }

                    if (!$thinkingDeltaEmitted && $canViewThinking && !empty($agentResult['reasoning'])) {
                        $thinkingDeltaEmitted = true;
                        $this->emitSse('thinking_delta', [
                            'delta' => (string) $agentResult['reasoning'],
                            'elapsed_ms' => (int) ($agentResult['thinking_ms'] ?? 0),
                        ]);
                    }

                    if (!$thinkingDoneEmitted) {
                        $thinkingDoneEmitted = true;
                        $this->emitSse('thinking_done', [
                            'elapsed_ms' => (int) ($agentResult['thinking_ms'] ?? 0),
                            'has_reasoning' => $canViewThinking && (!empty($agentResult['reasoning']) || $thinkingDeltaEmitted),
                        ]);
                    }

                    if ($visibleAnswer === '' && $cleanAnswer !== '') {
                        $this->emitSse('answer_delta', ['delta' => $cleanAnswer]);
                    }

                    $resolvedAgentModel = (string) ($agentResult['model'] ?? $targetModel);
                    $agentRunId = (string) ($agentResult['agent_run_id'] ?? '');
                    $agentToolCalls = is_array($agentResult['tool_calls'] ?? null) ? $agentResult['tool_calls'] : [];

                    if ($isAbortedEmpty) {
                        $freshConv = $conversation
                            ? $conversation->fresh()->loadCount('messages')->load('latestMessage.toolCalls')
                            : null;
                        $persisted = [
                            'assistant_message_id' => null,
                            'message' => null,
                            'conversation' => $freshConv ? $this->formatConversationPayload($freshConv, $user) : null,
                        ];
                    } else {
                        $persisted = $this->finalizeTurnPersistence(
                            $user,
                            $conversation,
                            $incognito,
                            $resolvedAgentModel,
                            $thinkingMode,
                            $cleanAnswer,
                            $agentResult['reasoning'] ?? null,
                            $agentResult['thinking_ms'] ?? null,
                            is_array($agentResult['sql_queries'] ?? null) ? $agentResult['sql_queries'] : [],
                            $agentUiComponents,
                            $agentActionPayload,
                            null,
                            $agentRunId !== '' ? $agentRunId : null,
                            $agentToolCalls
                        );

                        if (!$incognito && $persisted['assistant_message_id'] !== null && !empty($agentProposals)) {
                            $this->linkProposalsToAssistantMessage(
                                $user,
                                $agentProposals,
                                (int) $persisted['assistant_message_id'],
                                $persisted
                            );
                        }

                        if (!$incognito && $conversation !== null && $persisted['assistant_message_id'] !== null && !empty($agentExportUuids)) {
                            AiExport::whereIn('uuid', $agentExportUuids)
                                ->where('user_id', $user->id)
                                ->update([
                                    'conversation_id' => $conversation->id,
                                    'ai_message_id' => (int) $persisted['assistant_message_id'],
                                ]);
                        }
                    }

                    $this->emitSse('done', [
                        'ok' => (bool) ($agentResult['ok'] ?? true),
                        'aborted' => (bool) ($agentResult['aborted'] ?? false),
                        'incognito' => $incognito,
                        'conversation_id' => $conversation?->id,
                        'conversation' => $persisted['conversation'],
                        'user_message_id' => $userMessage?->id,
                        'assistant_message_id' => $persisted['assistant_message_id'],
                        'message' => $persisted['message'],
                        'model' => $resolvedAgentModel,
                        'thinking_mode' => $thinkingMode,
                        'agent_mode' => 'native_tools',
                        'agent_run_id' => $agentRunId,
                        'tool_calls' => $agentToolCalls,
                        'mutation_proposals' => $agentProposals,
                        'usage' => $agentResult['usage'] ?? [],
                    ]);

                    return;
                }

                $this->emitSse('meta', [
                    'conversation_id' => $conversation?->id,
                    'user_message_id' => $userMessage?->id,
                    'model' => $targetModel,
                    'thinking_mode' => $thinkingMode,
                    'incognito' => $incognito,
                    'intent' => $intentInfo['intent'],
                    'permissions' => [
                        'select_model' => $user->canSelectAIModel(),
                        'view_thinking' => $canViewThinking,
                        'view_sql' => $canViewSql,
                    ],
                ]);

                // Step 3: Execute live SQL read query (with 1 auto-repair retry) and/or Excel preprocessing
                $context = $this->gatherAnalyticalContext(
                    $user,
                    $prompt,
                    $targetModel,
                    $intentInfo,
                    $excelData,
                    $canViewSql,
                    $contextLength,
                    fn (array $stage) => $this->emitSse('stage', $stage),
                    fn (array $sqlEvent) => $this->emitSse('sql', $sqlEvent)
                );

                // Step 4: Stream CoT + Answer with real-time Fence Holdback Buffer
                $messages = $this->buildLlmMessages(
                    $user,
                    $prompt,
                    $conversation,
                    $userMessage,
                    $replyTo,
                    $intentInfo,
                    $context,
                    $contextLength,
                    $attachments->all()
                );

                $thinkingDeltaEmitted = false;
                $thinkingDoneEmitted = false;
                $lastRestrictedStageAt = 0.0;
                $synthesizingStageSent = false;

                $uiComponents = [];
                $actionPayload = null;
                $triggerPayload = null;
                $rawStreamedAnswer = '';
                $visibleAnswer = '';

                $handleClosedFence = function (string $lang, string $body) use (
                    $user,
                    $prompt,
                    $excelData,
                    $autoExecute,
                    &$uiComponents,
                    &$actionPayload,
                    &$triggerPayload
                ): void {
                    $trimmedBody = trim($body);
                    if ($trimmedBody === '') {
                        return;
                    }

                    $parsed = $this->uiBlueprint->extractAllFences("```{$lang}\n{$trimmedBody}\n```", $user);

                    if ($lang === 'ui-json') {
                        $normalized = $parsed['ui_components'] ?? [];
                        if (empty($normalized)) {
                            $normalized = $this->uiBlueprint->parseAndValidate($trimmedBody, $user);
                        }
                        if (!empty($normalized)) {
                            array_push($uiComponents, ...$normalized);
                            $this->emitSse('ui', ['ui_components' => $normalized]);
                        }
                        return;
                    }

                    if ($lang === 'action-json' && $actionPayload === null && is_array($parsed['action_payload'] ?? null)) {
                        $actionPayload = $this->processCrudSpec($user, $parsed['action_payload'], $excelData, $autoExecute);
                        $this->emitSse('action', ['action' => $actionPayload, 'action_payload' => $actionPayload]);
                        return;
                    }

                    if ($lang === 'trigger-json' && $triggerPayload === null && is_array($parsed['trigger_payload'] ?? null)) {
                        $triggerRes = $this->processTriggerSpec($user, $parsed['trigger_payload'], $prompt);
                        if ($triggerRes['created'] !== null) {
                            $triggerPayload = $triggerRes['created'];
                            $this->emitSse('trigger', ['trigger' => $triggerPayload, 'trigger_payload' => $triggerPayload]);
                        } elseif ($triggerRes['banner'] !== null) {
                            $uiComponents[] = $triggerRes['banner'];
                            $this->emitSse('ui', ['ui_components' => [$triggerRes['banner']]]);
                        }
                    }
                };

                // Fence Holdback State Machine
                $inSpecialFence = false;
                $specialFenceLang = '';
                $specialFenceBody = '';
                $pendingBuffer = '';

                $flushPendingProse = function (bool $forceAll = false) use (
                    &$pendingBuffer,
                    &$inSpecialFence,
                    &$specialFenceLang,
                    &$specialFenceBody,
                    &$synthesizingStageSent,
                    &$visibleAnswer,
                    &$thinkingDoneEmitted,
                    $handleClosedFence
                ): void {
                    $emitProse = function (string $text) use (&$visibleAnswer, &$thinkingDoneEmitted): void {
                        if ($text === '') {
                            return;
                        }
                        if (!$thinkingDoneEmitted) {
                            $thinkingDoneEmitted = true;
                            $this->emitSse('thinking_done', ['elapsed_ms' => 0, 'has_reasoning' => false]);
                        }
                        $visibleAnswer .= $text;
                        $this->emitSse('answer_delta', ['delta' => $text]);
                    };

                    $guard = 0;
                    while ($guard++ < 40) {
                        if ($inSpecialFence) {
                            if (preg_match('/(?:^|\r?\n|(?<=[}\]]))[ \t]*```[ \t]*(?:\r?\n)?/', $specialFenceBody, $m, PREG_OFFSET_CAPTURE)) {
                                $closeOffset = (int) $m[0][1];
                                $closeLen = strlen($m[0][0]);
                                $fenceContent = trim(substr($specialFenceBody, 0, $closeOffset));
                                $remainder = substr($specialFenceBody, $closeOffset + $closeLen);

                                $inSpecialFence = false;
                                $lang = $specialFenceLang;
                                $specialFenceLang = '';
                                $specialFenceBody = '';

                                $handleClosedFence($lang, $fenceContent);

                                if ($remainder !== '') {
                                    if ($visibleAnswer !== '' && !preg_match('/\s$/', $visibleAnswer) && !preg_match('/^\s/', $remainder)) {
                                        $remainder = "\n" . $remainder;
                                    }
                                    $pendingBuffer = $remainder . $pendingBuffer;
                                    continue;
                                }
                                break;
                            }

                            if ($forceAll) {
                                // Stream truncated mid-fence: attempt lenient parse and NEVER flush raw fence prose
                                $inSpecialFence = false;
                                $lang = $specialFenceLang;
                                $body = trim((string) preg_replace('/```\s*$/', '', $specialFenceBody));
                                $specialFenceLang = '';
                                $specialFenceBody = '';
                                $handleClosedFence($lang, $body);
                            }
                            break;
                        }

                        if ($pendingBuffer === '') {
                            break;
                        }

                        $fencePos = strpos($pendingBuffer, '```');
                        if ($fencePos === false) {
                            if ($forceAll) {
                                $emitProse($pendingBuffer);
                                $pendingBuffer = '';
                                break;
                            }
                            // Hold back up to 2 trailing backticks in case "```" spans chunks
                            if (preg_match('/(`{1,2})$/', $pendingBuffer, $btMatch)) {
                                $holdLen = strlen($btMatch[1]);
                                $safeText = substr($pendingBuffer, 0, -$holdLen);
                                $emitProse($safeText);
                                $pendingBuffer = $btMatch[1];
                            } else {
                                $emitProse($pendingBuffer);
                                $pendingBuffer = '';
                            }
                            break;
                        }

                        if ($fencePos > 0) {
                            $emitProse(substr($pendingBuffer, 0, $fencePos));
                            $pendingBuffer = substr($pendingBuffer, $fencePos);
                        }

                        $afterTicks = substr($pendingBuffer, 3);

                        // Match ```ui-json / ```action-json / ```trigger-json whether newline-delimited, space-delimited, or direct `{`/`[`
                        if (preg_match('/^(ui-json|action-json|trigger-json)(?:[ \t]*\r?\n|[ \t]+|(?=[{\[]))/i', $afterTicks, $hdrMatch)) {
                            $inSpecialFence = true;
                            $specialFenceLang = strtolower($hdrMatch[1]);
                            $specialFenceBody = substr($afterTicks, strlen($hdrMatch[0]));
                            $pendingBuffer = '';

                            if (!$synthesizingStageSent) {
                                $synthesizingStageSent = true;
                                $this->emitSse('stage', [
                                    'stage' => 'synthesizing',
                                    'label' => 'Rendering structured view...',
                                ]);
                            }
                            continue;
                        }

                        $lowerAfter = strtolower($afterTicks);
                        $isPartialSpecialHeader = $afterTicks === ''
                            || str_starts_with('ui-json', $lowerAfter)
                            || str_starts_with('action-json', $lowerAfter)
                            || str_starts_with('trigger-json', $lowerAfter)
                            || preg_match('/^(?:ui-json|action-json|trigger-json)[ \t]*$/i', $afterTicks);

                        if ($isPartialSpecialHeader) {
                            if ($forceAll) {
                                // At EOF, flush plain closing backticks (```), but NEVER flush partial ui-json/action-json/trigger-json headers
                                if ($afterTicks === '') {
                                    $emitProse($pendingBuffer);
                                }
                                $pendingBuffer = '';
                                break;
                            }
                            break; // Hold until header separator arrives
                        }

                        $nlPos = strpos($pendingBuffer, "\n");
                        if ($nlPos === false) {
                            if ($forceAll) {
                                if (preg_match('/^(?:ui-json|action-json|trigger-json)\b/i', $afterTicks)) {
                                    $pendingBuffer = '';
                                } else {
                                    $emitProse($pendingBuffer);
                                    $pendingBuffer = '';
                                }
                                break;
                            }
                            // Non-special fence prefix without newline yet -> flush opening ticks + non-special header
                            $emitProse($pendingBuffer);
                            $pendingBuffer = '';
                            break;
                        }

                        // Standard markdown code fence (```sql, ```php, etc.): flush opening line as prose
                        $emitProse(substr($pendingBuffer, 0, $nlPos + 1));
                        $pendingBuffer = substr($pendingBuffer, $nlPos + 1);
                    }
                };

                $streamResult = $this->lm->streamChat(
                    $messages,
                    $targetModel,
                    ['thinking_mode' => $thinkingMode],
                    [
                        'onThinkingDelta' => function (string $delta, int $elapsedMs) use ($canViewThinking, &$thinkingDeltaEmitted, &$lastRestrictedStageAt): void {
                            if ($canViewThinking) {
                                $thinkingDeltaEmitted = true;
                                $this->emitSse('thinking_delta', [
                                    'delta' => $delta,
                                    'elapsed_ms' => $elapsedMs,
                                ]);
                                return;
                            }

                            // Restricted role: emit throttled thinking stage ONLY, NEVER reasoning text
                            $now = microtime(true);
                            if (($now - $lastRestrictedStageAt) >= 0.35) {
                                $lastRestrictedStageAt = $now;
                                $this->emitSse('stage', [
                                    'stage' => 'thinking',
                                    'elapsed_ms' => $elapsedMs,
                                ]);
                            }
                        },
                        'onThinkingDone' => function (int $elapsedMs, bool $hasReasoning) use (&$thinkingDoneEmitted, $canViewThinking): void {
                            if ($thinkingDoneEmitted) {
                                return;
                            }
                            $thinkingDoneEmitted = true;
                            $this->emitSse('thinking_done', [
                                'elapsed_ms' => $elapsedMs,
                                'has_reasoning' => $canViewThinking ? $hasReasoning : false,
                            ]);
                        },
                        'onAnswerDelta' => function (string $delta) use (
                            &$rawStreamedAnswer,
                            &$pendingBuffer,
                            &$inSpecialFence,
                            &$specialFenceBody,
                            $flushPendingProse
                        ): void {
                            $rawStreamedAnswer .= $delta;
                            if ($inSpecialFence) {
                                $specialFenceBody .= $delta;
                            } else {
                                $pendingBuffer .= $delta;
                            }
                            $flushPendingProse(false);
                        },
                    ]
                );

                // Flush any remaining buffers after stream EOF
                $flushPendingProse(true);

                $finalRawAnswer = trim((string) ($streamResult['content'] ?? $rawStreamedAnswer));
                $extractedFallback = $this->uiBlueprint->extractAllFences($finalRawAnswer, $user);

                if (empty($uiComponents) && !empty($extractedFallback['ui_components'])) {
                    $uiComponents = $extractedFallback['ui_components'];
                    $this->emitSse('ui', ['ui_components' => $uiComponents]);
                }

                if ($actionPayload === null && is_array($extractedFallback['action_payload'])) {
                    $actionPayload = $this->processCrudSpec($user, $extractedFallback['action_payload'], $excelData, $autoExecute);
                    $this->emitSse('action', ['action' => $actionPayload, 'action_payload' => $actionPayload]);
                }

                if ($triggerPayload === null && is_array($extractedFallback['trigger_payload'])) {
                    $triggerRes = $this->processTriggerSpec($user, $extractedFallback['trigger_payload'], $prompt);
                    if ($triggerRes['created'] !== null) {
                        $triggerPayload = $triggerRes['created'];
                        $this->emitSse('trigger', ['trigger' => $triggerPayload, 'trigger_payload' => $triggerPayload]);
                    } elseif ($triggerRes['banner'] !== null) {
                        $uiComponents[] = $triggerRes['banner'];
                        $this->emitSse('ui', ['ui_components' => [$triggerRes['banner']]]);
                    }
                }

                // Fallback structured extraction / synthesis if model skipped fences
                $this->runPostProcessingFallbacks(
                    $user,
                    $prompt,
                    $targetModel,
                    $intentInfo,
                    $context,
                    $excelData,
                    $autoExecute,
                    $uiComponents,
                    $actionPayload,
                    $triggerPayload,
                    function (array $newUi) use (&$uiComponents): void {
                        array_push($uiComponents, ...$newUi);
                        $this->emitSse('ui', ['ui_components' => $newUi]);
                    },
                    function (array $newAction) use (&$actionPayload): void {
                        $actionPayload = $newAction;
                        $this->emitSse('action', ['action' => $newAction, 'action_payload' => $newAction]);
                    },
                    function (array $newTrigger) use (&$triggerPayload): void {
                        $triggerPayload = $newTrigger;
                        $this->emitSse('trigger', ['trigger' => $newTrigger, 'trigger_payload' => $newTrigger]);
                    },
                    $contextLength
                );

                $sanitizedVisible = $this->uiBlueprint->stripResidualFences($visibleAnswer);
                $cleanAnswer = trim($extractedFallback['clean_text'] !== '' ? $extractedFallback['clean_text'] : $sanitizedVisible);
                $cleanAnswer = $this->uiBlueprint->stripResidualFences($cleanAnswer);
                if ($cleanAnswer === '') {
                    $cleanAnswer = $this->buildEmptyAnswerFallback($actionPayload, $triggerPayload, $uiComponents);
                }

                if (!$thinkingDeltaEmitted && $canViewThinking && !empty($streamResult['reasoning'])) {
                    $thinkingDeltaEmitted = true;
                    $this->emitSse('thinking_delta', [
                        'delta' => (string) $streamResult['reasoning'],
                        'elapsed_ms' => (int) ($streamResult['thinking_ms'] ?? 0),
                    ]);
                }

                if (!$thinkingDoneEmitted) {
                    $thinkingDoneEmitted = true;
                    $this->emitSse('thinking_done', [
                        'elapsed_ms' => (int) ($streamResult['thinking_ms'] ?? 0),
                        'has_reasoning' => $canViewThinking && (!empty($streamResult['reasoning']) || $thinkingDeltaEmitted),
                    ]);
                }

                if ($visibleAnswer === '' && $cleanAnswer !== '') {
                    $this->emitSse('answer_delta', ['delta' => $cleanAnswer]);
                }

                // Step 5: Persist assistant message (ONLY when !$incognito) and emit done
                $persisted = $this->finalizeTurnPersistence(
                    $user,
                    $conversation,
                    $incognito,
                    $targetModel,
                    $thinkingMode,
                    $cleanAnswer,
                    $streamResult['reasoning'] ?? null,
                    $streamResult['thinking_ms'] ?? null,
                    $context['sql_queries'],
                    $uiComponents,
                    $actionPayload,
                    $triggerPayload
                );

                $this->emitSse('done', [
                    'ok' => true,
                    'incognito' => $incognito,
                    'conversation_id' => $conversation?->id,
                    'conversation' => $persisted['conversation'],
                    'user_message_id' => $userMessage?->id,
                    'assistant_message_id' => $persisted['assistant_message_id'],
                    'message' => $persisted['message'],
                    'model' => $targetModel,
                    'thinking_mode' => $thinkingMode,
                    'usage' => $streamResult['usage'] ?? [],
                ]);
            } catch (Throwable $e) {
                $safeErr = $this->lm->sanitizeClientError($this->toolLogger->sanitizeError($e->getMessage()));
                Log::error('[AiAssistantController] Stream pipeline error: ' . $safeErr, [
                    'user_id' => $user->id,
                    'model' => $targetModel,
                ]);
                $this->emitSse('error', [
                    'ok' => false,
                    'message' => $safeErr !== '' ? $safeErr : 'AI streaming request failed.',
                ]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * Synchronous non-streaming AI chat endpoint returning complete structured JSON.
     */
    public function chat(Request $request): JsonResponse
    {
        $prepared = $this->prepareChatContext($request);
        if ($prepared instanceof JsonResponse) {
            return $prepared;
        }

        if ($this->shouldHandleChargeReminderTurn($prepared)) {
            return $this->handleChargeReminderChat($prepared, false);
        }

        $imageExtractionTurn = $this->resolveImageExtractionTurn($prepared);
        if ($imageExtractionTurn !== null) {
            return $this->handleImageExtractionChat($prepared, $imageExtractionTurn, false);
        }

        @set_time_limit(max(360, $this->lm->getTimeout() * 2 + 60));

        /** @var User $user */
        $user = $prepared['user'];
        $prompt = $prepared['prompt'];
        $incognito = $prepared['incognito'];
        $targetModel = $prepared['model'];
        $thinkingMode = $prepared['thinking_mode'];
        $autoExecute = $prepared['auto_execute'];
        $excelData = $prepared['excel_data'];
        $excelMeta = $prepared['excel_meta'];
        /** @var EloquentCollection<int, AiAttachment> $attachments */
        $attachments = $prepared['attachments'];
        /** @var AiConversation|null $conversation */
        $conversation = $prepared['conversation'];
        /** @var AiMessage|null $replyTo */
        $replyTo = $prepared['reply_to'];

        $canViewThinking = $user->canViewAIThinking();
        $canViewSql = $user->canViewAISql();

        try {
            $this->ensureModelLoadedIfNeeded($targetModel);
            $thinkingMode = $this->lm->resolveThinkingModeForModel($targetModel, $thinkingMode);

            $visionCheck = $this->validateTurnVisionSupport($user, $targetModel, $attachments);
            if ($visionCheck !== null) {
                return response()->json($visionCheck, 422);
            }

            $contextLength = $this->resolveModelContextLength($targetModel);

            $intentInfo = $this->classifyIntent($prompt, !empty($excelData));
            $userMessage = null;

            if (!$incognito) {
                if ($conversation === null) {
                    $conversation = AiConversation::create([
                        'user_id' => $user->id,
                        'title' => $this->deriveConversationTitle($prompt, $excelMeta, $attachments),
                        'model_id' => $targetModel,
                        'thinking_mode' => $thinkingMode,
                        'last_message_at' => now(),
                    ]);
                }

                $userMessage = AiMessage::create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $user->id,
                    'reply_to_id' => $replyTo?->id,
                    'role' => 'user',
                    'content' => $prompt,
                    'model_id' => $targetModel,
                    'thinking_mode' => $thinkingMode,
                    'excel_meta' => !empty($excelMeta) ? $excelMeta : null,
                ]);

                $this->attachTurnAttachments($attachments, $conversation, $userMessage);
            }

            if ($this->shouldUseNativeAgent($user, $targetModel, $intentInfo, $excelData, $attachments->all())) {
                $authorizedTools = array_merge(
                    $this->toolRegistry->getAuthorizedTools($user),
                    $this->proposalToolRegistry->getAuthorizedTools($user)
                );
                $messages = $this->buildNativeAgentMessages(
                    $user,
                    $prompt,
                    $authorizedTools,
                    $conversation,
                    $userMessage,
                    $replyTo,
                    $contextLength,
                    $attachments->all()
                );

                $agentResult = $this->orchestrator->run(
                    $user,
                    $messages,
                    $targetModel,
                    [
                        'stream' => false,
                        'thinking_mode' => $thinkingMode,
                        'incognito' => $incognito,
                        'conversation_id' => $conversation?->id,
                        'can_view_sql' => $canViewSql,
                        'can_view_thinking' => $canViewThinking,
                        'attachment_uuids' => $attachments->pluck('uuid')->all(),
                    ]
                );

                $agentUiComponents = is_array($agentResult['ui_components'] ?? null) ? $agentResult['ui_components'] : [];
                $agentExportUuids = is_array($agentResult['export_uuids'] ?? null) ? $agentResult['export_uuids'] : [];
                $agentProposals = is_array($agentResult['mutation_proposals'] ?? null) ? $agentResult['mutation_proposals'] : [];
                $agentActionPayload = null;
                if (!empty($agentProposals)) {
                    $latestProposal = end($agentProposals);
                    if (is_array($latestProposal)) {
                        $agentActionPayload = array_merge(['kind' => 'mutation_proposal'], $latestProposal);
                    }
                }

                $cleanAnswer = AiContentSanitizer::stripLeakedToolCallXml(
                    $this->uiBlueprint->stripResidualFences(trim((string) ($agentResult['content'] ?? '')))
                );
                if ($cleanAnswer === '') {
                    $cleanAnswer = $this->buildEmptyAnswerFallback($agentActionPayload, null, $agentUiComponents);
                }

                $resolvedAgentModel = (string) ($agentResult['model'] ?? $targetModel);
                $agentRunId = (string) ($agentResult['agent_run_id'] ?? '');
                $agentToolCalls = is_array($agentResult['tool_calls'] ?? null) ? $agentResult['tool_calls'] : [];

                $persisted = $this->finalizeTurnPersistence(
                    $user,
                    $conversation,
                    $incognito,
                    $resolvedAgentModel,
                    $thinkingMode,
                    $cleanAnswer,
                    $agentResult['reasoning'] ?? null,
                    $agentResult['thinking_ms'] ?? null,
                    is_array($agentResult['sql_queries'] ?? null) ? $agentResult['sql_queries'] : [],
                    $agentUiComponents,
                    $agentActionPayload,
                    null,
                    $agentRunId !== '' ? $agentRunId : null,
                    $agentToolCalls
                );

                if (!$incognito && $persisted['assistant_message_id'] !== null && !empty($agentProposals)) {
                    $this->linkProposalsToAssistantMessage(
                        $user,
                        $agentProposals,
                        (int) $persisted['assistant_message_id'],
                        $persisted
                    );
                }

                if (!$incognito && $conversation !== null && $persisted['assistant_message_id'] !== null && !empty($agentExportUuids)) {
                    AiExport::whereIn('uuid', $agentExportUuids)
                        ->where('user_id', $user->id)
                        ->update([
                            'conversation_id' => $conversation->id,
                            'ai_message_id' => (int) $persisted['assistant_message_id'],
                        ]);
                }

                $formattedMsg = $persisted['message'];

                return response()->json([
                    'ok' => (bool) ($agentResult['ok'] ?? true),
                    'aborted' => (bool) ($agentResult['aborted'] ?? false),
                    'incognito' => $incognito,
                    'conversation_id' => $conversation?->id,
                    'conversation' => $persisted['conversation'],
                    'user_message_id' => $userMessage?->id,
                    'assistant_message_id' => $persisted['assistant_message_id'],
                    'message' => $formattedMsg,
                    'answer' => $formattedMsg['content'],
                    'reasoning' => $canViewThinking ? $formattedMsg['reasoning'] : null,
                    'thinking_ms' => $formattedMsg['thinking_ms'],
                    'model' => $resolvedAgentModel,
                    'thinking_mode' => $thinkingMode,
                    'agent_mode' => 'native_tools',
                    'agent_run_id' => $agentRunId,
                    'tool_calls' => $agentToolCalls,
                    'mutation_proposals' => $agentProposals,
                    'sql_queries' => $canViewSql ? $formattedMsg['sql_queries'] : [],
                    'ui_components' => $formattedMsg['ui_components'],
                    'action_payload' => $formattedMsg['action_payload'],
                    'trigger_payload' => $formattedMsg['trigger_payload'],
                    'usage' => $agentResult['usage'] ?? [],
                ]);
            }

            $context = $this->gatherAnalyticalContext(
                $user,
                $prompt,
                $targetModel,
                $intentInfo,
                $excelData,
                $canViewSql,
                $contextLength
            );

            $messages = $this->buildLlmMessages(
                $user,
                $prompt,
                $conversation,
                $userMessage,
                $replyTo,
                $intentInfo,
                $context,
                $contextLength,
                $attachments->all()
            );

            $chatResult = $this->lm->chat($messages, $targetModel, ['thinking_mode' => $thinkingMode]);

            $extracted = $this->uiBlueprint->extractAllFences((string) ($chatResult['content'] ?? ''), $user);
            $uiComponents = $extracted['ui_components'];
            $actionPayload = is_array($extracted['action_payload'])
                ? $this->processCrudSpec($user, $extracted['action_payload'], $excelData, $autoExecute)
                : null;
            $triggerPayload = null;

            if (is_array($extracted['trigger_payload'])) {
                $triggerRes = $this->processTriggerSpec($user, $extracted['trigger_payload'], $prompt);
                if ($triggerRes['created'] !== null) {
                    $triggerPayload = $triggerRes['created'];
                } elseif ($triggerRes['banner'] !== null) {
                    $uiComponents[] = $triggerRes['banner'];
                }
            }

            $this->runPostProcessingFallbacks(
                $user,
                $prompt,
                $targetModel,
                $intentInfo,
                $context,
                $excelData,
                $autoExecute,
                $uiComponents,
                $actionPayload,
                $triggerPayload,
                function (array $newUi) use (&$uiComponents): void {
                    array_push($uiComponents, ...$newUi);
                },
                function (array $newAction) use (&$actionPayload): void {
                    $actionPayload = $newAction;
                },
                function (array $newTrigger) use (&$triggerPayload): void {
                    $triggerPayload = $newTrigger;
                },
                $contextLength
            );

            $cleanAnswer = $this->uiBlueprint->stripResidualFences(trim($extracted['clean_text']));
            if ($cleanAnswer === '') {
                $cleanAnswer = $this->buildEmptyAnswerFallback($actionPayload, $triggerPayload, $uiComponents);
            }

            $persisted = $this->finalizeTurnPersistence(
                $user,
                $conversation,
                $incognito,
                $targetModel,
                $thinkingMode,
                $cleanAnswer,
                $chatResult['reasoning'] ?? null,
                $chatResult['thinking_ms'] ?? null,
                $context['sql_queries'],
                $uiComponents,
                $actionPayload,
                $triggerPayload
            );

            $formattedMsg = $persisted['message'];

            return response()->json([
                'ok' => true,
                'incognito' => $incognito,
                'conversation_id' => $conversation?->id,
                'conversation' => $persisted['conversation'],
                'user_message_id' => $userMessage?->id,
                'assistant_message_id' => $persisted['assistant_message_id'],
                'message' => $formattedMsg,
                'answer' => $formattedMsg['content'],
                'reasoning' => $canViewThinking ? $formattedMsg['reasoning'] : null,
                'thinking_ms' => $formattedMsg['thinking_ms'],
                'model' => $targetModel,
                'thinking_mode' => $thinkingMode,
                'sql_queries' => $canViewSql ? $formattedMsg['sql_queries'] : [],
                'ui_components' => $formattedMsg['ui_components'],
                'action_payload' => $formattedMsg['action_payload'],
                'trigger_payload' => $formattedMsg['trigger_payload'],
                'usage' => $chatResult['usage'] ?? [],
            ]);
        } catch (Throwable $e) {
            $safeErr = $this->lm->sanitizeClientError($this->toolLogger->sanitizeError($e->getMessage()));
            Log::error('[AiAssistantController] Chat failed: ' . $safeErr, [
                'user_id' => $user->id,
                'model' => $targetModel,
            ]);

            return response()->json([
                'ok' => false,
                'message' => $safeErr !== '' ? $safeErr : 'AI chat request failed.',
            ], 502);
        }
    }

    /**
     * Permanently retired in Stage 4B (D2): legacy generic CRUD execution always records a
     * `legacy_crud_blocked` audit entry and returns HTTP 410 (`legacy_crud_retired`).
     */
    public function executeAction(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $spec = $request->input('action') ?? $request->input('spec');
        if (!is_array($spec)) {
            $spec = $request->only([
                'operation', 'action', 'table', 'where', 'set', 'data', 'record',
                'records', 'repeat_count', 'from_excel', 'excel_rows', 'column_mapping',
                'defaults', 'ids', 'allow_all', 'force', 'summary',
            ]);
        }

        $table = strtolower(trim((string) ($spec['table'] ?? '')));
        $operation = strtolower(trim((string) ($spec['operation'] ?? $spec['action'] ?? '')));

        $audit = $this->mutationAudit->record('legacy_crud_blocked', $user, [
            'permission_granted' => false,
            'module_key' => $table !== '' ? $table : 'legacy_crud',
            'action_name' => $operation !== '' ? $operation : 'execute_action',
            'domain_service' => AiCrudExecutorService::class,
            'result_status' => 'retired',
            'result_summary' => [
                'ok' => false,
                'code' => 'legacy_crud_retired',
                'legacy_retired' => true,
                'table' => $table,
                'operation' => $operation,
            ],
            'error_message' => 'Legacy /api/ai/actions/execute endpoint is permanently retired (HTTP 410).',
            'request' => $request,
        ]);

        return response()->json([
            'ok' => false,
            'executed' => false,
            'status' => 410,
            'http_status' => 410,
            'code' => 'legacy_crud_retired',
            'legacy_retired' => true,
            'permission_denied' => true,
            'table' => $table,
            'operation' => $operation,
            'audit_ref' => $audit->audit_ref,
            'message' => 'Legacy /api/ai/actions/execute is permanently retired. Use Stage 4B domain-service mutation proposals under /api/ai/mutations/*.',
        ], 410);
    }

    /**
     * List all conversations owned by the authenticated user.
     */
    public function conversations(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $conversations = AiConversation::query()
            ->forUser($user)
            ->withCount('messages')
            ->with('latestMessage.toolCalls')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (AiConversation $c) => $this->formatConversationPayload($c, $user))
            ->values();

        return response()->json([
            'ok' => true,
            'conversations' => $conversations,
        ]);
    }

    /**
     * Create an explicit new AI conversation thread.
     */
    public function createConversation(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'model_id' => 'nullable|string|max:200',
            'thinking_mode' => 'nullable|string|in:off,none,on,minimal,low,medium,high,xhigh,max',
        ]);

        $requestedModel = trim((string) ($validated['model_id'] ?? ''));
        if ($requestedModel !== '') {
            if ($this->lm->isEmbeddingModel($requestedModel)) {
                return response()->json(['ok' => false, 'message' => 'Embedding models cannot be assigned to conversations.'], 422);
            }
            $resolved = $this->lm->resolveModelIdAlias($requestedModel);
            if (!$user->isModelAllowed($resolved) && !$user->isModelAllowed($requestedModel)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Selected AI model is not permitted for your role.',
                    'required_permission' => 'ai.select_model',
                ], 403);
            }
            $modelId = $resolved;
        } else {
            $modelId = $this->lm->resolveModelIdAlias($user->getDefaultAIModel());
        }

        $conversation = AiConversation::create([
            'user_id' => $user->id,
            'title' => trim((string) ($validated['title'] ?? '')) ?: 'New Conversation',
            'model_id' => $modelId,
            'thinking_mode' => $this->lm->resolveThinkingModeForModel($modelId, $validated['thinking_mode'] ?? 'medium'),
            'last_message_at' => now(),
        ]);

        return response()->json([
            'ok' => true,
            'conversation' => $this->formatConversationPayload($conversation, $user),
        ], 201);
    }

    /**
     * Soft-delete a single conversation and its messages.
     */
    public function deleteConversation(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $conversation = AiConversation::forUser($user)->find($id);
        if (!$conversation) {
            return response()->json(['ok' => false, 'message' => 'Conversation not found.'], 404);
        }

        $convAttachments = AiAttachment::forUser($user)
            ->where('conversation_id', $conversation->id)
            ->get();

        DB::transaction(function () use ($conversation): void {
            $conversation->messages()->delete();
            $conversation->delete();
        });

        foreach ($convAttachments as $att) {
            $this->fileIngest->deleteAttachment($att);
        }

        return response()->json([
            'ok' => true,
            'deleted' => true,
            'id' => $id,
            'snackbar' => [
                'show' => true,
                'title' => 'Conversation Deleted',
                'conversation_id' => $id,
                'actor_name' => $user->name,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Soft-delete all conversations and messages owned by the authenticated user.
     */
    public function clearConversations(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $deletedConvs = 0;
        $deletedMsgs = 0;
        $convAttachments = new EloquentCollection();

        $convIds = AiConversation::forUser($user)->pluck('id')->all();
        if (!empty($convIds)) {
            $convAttachments = AiAttachment::forUser($user)
                ->whereIn('conversation_id', $convIds)
                ->get();
        }

        DB::transaction(function () use ($user, $convIds, &$deletedConvs, &$deletedMsgs): void {
            if (!empty($convIds)) {
                $deletedMsgs = AiMessage::whereIn('conversation_id', $convIds)->delete();
                $deletedConvs = AiConversation::forUser($user)->delete();
            }
        });

        foreach ($convAttachments as $att) {
            $this->fileIngest->deleteAttachment($att);
        }

        return response()->json([
            'ok' => true,
            'deleted_count' => $deletedConvs,
            'deleted_messages_count' => $deletedMsgs,
            'snackbar' => [
                'show' => true,
                'title' => 'All Conversations Cleared',
                'deleted_count' => $deletedConvs,
                'actor_name' => $user->name,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Retrieve full message history of a conversation with timestamps, reply quotes, feedback & rich metadata.
     */
    public function conversationMessages(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $conversation = AiConversation::forUser($user)->find($id);
        if (!$conversation) {
            return response()->json(['ok' => false, 'message' => 'Conversation not found.'], 404);
        }

        $messages = $conversation->messages()
            ->with([
                'replyTo:id,role,content,sql_queries,ui_components,action_payload,trigger_payload,created_at',
                'replyTo.toolCalls',
                'toolCalls',
                'attachments',
            ])
            ->orderBy('id')
            ->get()
            ->map(fn (AiMessage $m) => $this->formatMessagePayload($m, $user))
            ->values();

        return response()->json([
            'ok' => true,
            'conversation' => $this->formatConversationPayload($conversation, $user),
            'messages' => $messages,
        ]);
    }

    /**
     * Save or clear user feedback (`like`, `dislike`, or `null`) on an AI message.
     */
    public function messageFeedback(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'feedback' => 'nullable|in:like,dislike',
        ]);

        $message = AiMessage::forUser($user)->find($id);
        if (!$message) {
            return response()->json(['ok' => false, 'message' => 'Message not found.'], 404);
        }

        $message->feedback = $validated['feedback'] ?? null;
        $message->save();

        return response()->json([
            'ok' => true,
            'feedback' => $message->feedback,
            'message' => $this->formatMessagePayload($message->load([
                'replyTo:id,role,content,sql_queries,ui_components,action_payload,trigger_payload,created_at',
                'replyTo.toolCalls',
                'toolCalls',
                'attachments',
            ]), $user),
        ]);
    }

    /**
     * Delete a single AI conversation message with Rule 5 Summary Snackbar metadata.
     */
    public function deleteMessage(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $message = AiMessage::forUser($user)->find($id);
        if (!$message) {
            return response()->json(['ok' => false, 'message' => 'Message not found.'], 404);
        }

        $conversationId = (int) $message->conversation_id;
        $msgAttachments = AiAttachment::forUser($user)
            ->where('ai_message_id', $message->id)
            ->get();

        DB::transaction(function () use ($message, $conversationId): void {
            $message->delete();
            $this->refreshConversationLastMessageAt($conversationId);
        });

        foreach ($msgAttachments as $att) {
            $this->fileIngest->deleteAttachment($att);
        }

        return response()->json([
            'ok' => true,
            'deleted' => true,
            'deleted_count' => 1,
            'id' => $id,
            'conversation_id' => $conversationId,
            'snackbar' => [
                'show' => true,
                'title' => 'Message Deleted',
                'deleted_count' => 1,
                'conversation_id' => $conversationId,
                'actor_name' => $user->name,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Multi-select bulk delete messages belonging to the authenticated user (Rule 5 Summary Snackbar).
     */
    public function bulkDeleteMessages(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|min:1',
            'conversation_id' => 'nullable|integer|min:1',
        ]);

        $requestedIds = array_values(array_unique(array_map('intval', $validated['ids'])));
        $requestedConvId = isset($validated['conversation_id']) ? (int) $validated['conversation_id'] : null;

        $query = AiMessage::forUser($user)->whereIn('id', $requestedIds);
        if ($requestedConvId !== null) {
            $query->where('conversation_id', $requestedConvId);
        }

        $matching = $query->get(['id', 'conversation_id']);
        $matchingIds = $matching->pluck('id')->map(fn ($v) => (int) $v)->all();
        $convIds = $matching->pluck('conversation_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $resolvedConvId = $requestedConvId ?? ($convIds[0] ?? null);

        $deletedCount = 0;
        $msgAttachments = !empty($matchingIds)
            ? AiAttachment::forUser($user)->whereIn('ai_message_id', $matchingIds)->get()
            : new EloquentCollection();

        if (!empty($matchingIds)) {
            DB::transaction(function () use ($user, $matchingIds, $convIds, &$deletedCount): void {
                $deletedCount = (int) AiMessage::forUser($user)->whereIn('id', $matchingIds)->delete();
                foreach ($convIds as $cid) {
                    $this->refreshConversationLastMessageAt($cid);
                }
            });
        }

        foreach ($msgAttachments as $att) {
            $this->fileIngest->deleteAttachment($att);
        }

        return response()->json([
            'ok' => true,
            'deleted_count' => $deletedCount,
            'deleted_ids' => $matchingIds,
            'conversation_id' => $resolvedConvId,
            'message' => "{$deletedCount} message(s) deleted.",
            'snackbar' => [
                'show' => true,
                'title' => 'Messages Deleted',
                'subtitle' => "{$deletedCount} message(s) removed from conversation.",
                'deleted_count' => $deletedCount,
                'conversation_id' => $resolvedConvId,
                'actor_name' => $user->name,
                'color' => '#42A5F5',
                'icon' => 'mdi-delete-sweep-outline',
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Determine whether the prepared turn should be routed deterministically to Stage 8A Charge Reminders.
     *
     * @param array<string, mixed> $prepared
     */
    private function shouldHandleChargeReminderTurn(array $prepared): bool
    {
        if (!empty($prepared['excel_data'])) {
            return false;
        }

        /** @var User $user */
        $user = $prepared['user'];
        $prompt = (string) ($prepared['prompt'] ?? '');
        /** @var AiConversation|null $conversation */
        $conversation = $prepared['conversation'] ?? null;
        /** @var AiMessage|null $replyTo */
        $replyTo = $prepared['reply_to'] ?? null;

        return $this->chargeReminderIntent->looksLikeChargeReminderIntent($prompt, $conversation, $replyTo, $user);
    }

    /**
     * Execute a deterministic, zero-LLM Stage 8A Charge Reminder chat turn (streamed SSE or JSON).
     *
     * @param array<string, mixed> $prepared
     */
    private function handleChargeReminderChat(array $prepared, bool $stream): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $prepared['user'];
        $prompt = (string) $prepared['prompt'];
        $incognito = (bool) $prepared['incognito'];
        $targetModel = (string) $prepared['model'];
        $thinkingMode = (string) $prepared['thinking_mode'];
        $excelMeta = is_array($prepared['excel_meta'] ?? null) ? $prepared['excel_meta'] : [];
        /** @var EloquentCollection<int, AiAttachment> $attachments */
        $attachments = $prepared['attachments'];
        /** @var AiConversation|null $conversation */
        $conversation = $prepared['conversation'] ?? null;
        /** @var AiMessage|null $replyTo */
        $replyTo = $prepared['reply_to'] ?? null;

        try {
            $result = $this->chargeReminderIntent->handleChatTurn($user, $prompt, $conversation, $replyTo);
        } catch (AuthorizationException $e) {
            return response()->json([
                'ok' => false,
                'permission_denied' => true,
                'required_permission' => 'charges.view',
                'message' => $e->getMessage(),
            ], 403);
        }

        $userMessage = null;
        if (!$incognito) {
            if ($conversation === null) {
                $conversation = AiConversation::create([
                    'user_id' => $user->id,
                    'title' => $this->deriveConversationTitle($prompt, $excelMeta, $attachments),
                    'model_id' => $targetModel,
                    'thinking_mode' => $thinkingMode,
                    'last_message_at' => now(),
                ]);
            }

            $userMessage = AiMessage::create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'reply_to_id' => $replyTo?->id,
                'role' => 'user',
                'content' => $prompt,
                'model_id' => $targetModel,
                'thinking_mode' => $thinkingMode,
                'excel_meta' => !empty($excelMeta) ? $excelMeta : null,
            ]);

            $this->attachTurnAttachments($attachments, $conversation, $userMessage);
        }

        $uiComponents = is_array($result['ui_components'] ?? null) ? $result['ui_components'] : [];
        $actionPayload = is_array($result['action_payload'] ?? null) ? $result['action_payload'] : null;

        $persisted = $this->finalizeTurnPersistence(
            $user,
            $conversation,
            $incognito,
            $targetModel,
            $thinkingMode,
            (string) ($result['content'] ?? ''),
            null,
            null,
            [],
            $uiComponents,
            $actionPayload,
            null
        );

        $formattedMsg = $persisted['message'];

        if (!$stream) {
            return response()->json([
                'ok' => true,
                'incognito' => $incognito,
                'conversation_id' => $conversation?->id,
                'conversation' => $persisted['conversation'],
                'user_message_id' => $userMessage?->id,
                'assistant_message_id' => $persisted['assistant_message_id'],
                'message' => $formattedMsg,
                'answer' => $formattedMsg['content'],
                'intent' => $result['intent'],
                'reasoning' => null,
                'thinking_ms' => null,
                'model' => $targetModel,
                'thinking_mode' => $thinkingMode,
                'sql_queries' => [],
                'ui_components' => $formattedMsg['ui_components'],
                'action_payload' => $formattedMsg['action_payload'],
                'trigger_payload' => null,
                'charge_reminder_proposal' => $result['charge_reminder_proposal'],
                'charge_reminder_event' => $result['charge_reminder_event'],
                'usage' => [],
            ]);
        }

        $canViewThinking = $user->canViewAIThinking();
        $canViewSql = $user->canViewAISql();

        return response()->stream(function () use (
            $user,
            $conversation,
            $userMessage,
            $persisted,
            $formattedMsg,
            $result,
            $uiComponents,
            $incognito,
            $targetModel,
            $thinkingMode,
            $canViewThinking,
            $canViewSql
        ): void {
            $this->emitSse('meta', [
                'conversation_id' => $conversation?->id,
                'user_message_id' => $userMessage?->id,
                'model' => $targetModel,
                'thinking_mode' => $thinkingMode,
                'incognito' => $incognito,
                'intent' => $result['intent'],
                'permissions' => [
                    'select_model' => $user->canSelectAIModel(),
                    'view_thinking' => $canViewThinking,
                    'view_sql' => $canViewSql,
                ],
            ]);

            $this->emitSse('thinking_done', [
                'elapsed_ms' => 0,
                'has_reasoning' => false,
            ]);

            $answerText = (string) ($formattedMsg['content'] ?? '');
            if ($answerText !== '') {
                $this->emitSse('answer_delta', ['delta' => $answerText]);
            }

            if (!empty($result['sse_event']) && is_array($result['sse_payload'] ?? null)) {
                $this->emitSse((string) $result['sse_event'], $result['sse_payload']);
            }

            if (!empty($uiComponents)) {
                $this->emitSse('ui', ['ui_components' => $uiComponents]);
            }

            $this->emitSse('done', [
                'ok' => true,
                'incognito' => $incognito,
                'conversation_id' => $conversation?->id,
                'conversation' => $persisted['conversation'],
                'user_message_id' => $userMessage?->id,
                'assistant_message_id' => $persisted['assistant_message_id'],
                'message' => $formattedMsg,
                'model' => $targetModel,
                'thinking_mode' => $thinkingMode,
                'charge_reminder_proposal' => $result['charge_reminder_proposal'],
                'charge_reminder_event' => $result['charge_reminder_event'],
                'usage' => [],
            ]);
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * Determine whether an incoming turn with current or recent conversation images
     * requests interactive ERP form extraction (rather than pure read-only image analysis).
     *
     * @param array<string, mixed> $prepared
     * @return array{images: EloquentCollection<int, AiAttachment>, target_module: ?string}|null
     */
    private function resolveImageExtractionTurn(array $prepared): ?array
    {
        if (!empty($prepared['excel_data'])) {
            return null;
        }

        /** @var User $user */
        $user = $prepared['user'];
        $prompt = (string) ($prepared['prompt'] ?? '');
        /** @var EloquentCollection<int, AiAttachment> $attachments */
        $attachments = $prepared['attachments'];
        /** @var AiConversation|null $conversation */
        $conversation = $prepared['conversation'] ?? null;
        /** @var AiMessage|null $replyTo */
        $replyTo = $prepared['reply_to'] ?? null;

        $turnImages = $attachments->where('kind', AiAttachment::KIND_IMAGE)->values();
        $recentImages = $turnImages->isEmpty()
            ? $this->imageExtraction->resolveRecentConversationImages($user, $conversation, $replyTo)
            : collect();

        $candidateImages = $turnImages->isNotEmpty() ? $turnImages : $recentImages;
        if ($candidateImages->isEmpty()) {
            return null;
        }

        $intent = $this->imageExtraction->detectExtractionIntent(
            $prompt,
            $turnImages->isNotEmpty(),
            $recentImages->isNotEmpty()
        );

        if (empty($intent['is_extraction'])) {
            return null;
        }

        return [
            'images' => new EloquentCollection($candidateImages->all()),
            'target_module' => $intent['target_module'] ?? null,
        ];
    }

    /**
     * Execute an AI Image Analysis & Interactive Form-Extraction-to-Save turn (SSE or JSON),
     * persisting the `image_extraction_draft` in `AiMessage.action_payload` for conversation reload hydration.
     *
     * @param array<string, mixed> $prepared
     * @param array{images: EloquentCollection<int, AiAttachment>, target_module: ?string} $extractionTurn
     */
    private function handleImageExtractionChat(array $prepared, array $extractionTurn, bool $stream): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $prepared['user'];
        $prompt = (string) $prepared['prompt'];
        $incognito = (bool) $prepared['incognito'];
        $targetModel = (string) $prepared['model'];
        $thinkingMode = (string) $prepared['thinking_mode'];
        $excelMeta = is_array($prepared['excel_meta'] ?? null) ? $prepared['excel_meta'] : [];
        /** @var EloquentCollection<int, AiAttachment> $attachments */
        $attachments = $prepared['attachments'];
        /** @var AiConversation|null $conversation */
        $conversation = $prepared['conversation'] ?? null;
        /** @var AiMessage|null $replyTo */
        $replyTo = $prepared['reply_to'] ?? null;
        /** @var EloquentCollection<int, AiAttachment> $candidateImages */
        $candidateImages = $extractionTurn['images'];
        $requestedModule = $extractionTurn['target_module'];

        try {
            $freshUser = $this->imageExtractionGuard->assertAiAccess($user);
        } catch (AuthorizationException $e) {
            return response()->json([
                'ok' => false,
                'permission_denied' => true,
                'required_permission' => ImageExtractionPermissionGuard::PERM_AI_VIEW,
                'message' => $e->getMessage(),
            ], 403);
        }

        $canViewThinking = $freshUser->canViewAIThinking();
        $canViewSql = $freshUser->canViewAISql();

        if (!$stream) {
            @set_time_limit(max(360, $this->lm->getTimeout() * 2 + 60));

            try {
                $this->ensureModelLoadedIfNeeded($targetModel);
                $thinkingMode = $this->lm->resolveThinkingModeForModel($targetModel, $thinkingMode);

                $visionCheck = $this->validateTurnVisionSupport($freshUser, $targetModel, $candidateImages);
                if ($visionCheck !== null) {
                    return response()->json($visionCheck, 422);
                }

                $userMessage = null;
                if (!$incognito) {
                    if ($conversation === null) {
                        $conversation = AiConversation::create([
                            'user_id' => $freshUser->id,
                            'title' => $this->deriveConversationTitle($prompt, $excelMeta, $attachments),
                            'model_id' => $targetModel,
                            'thinking_mode' => $thinkingMode,
                            'last_message_at' => now(),
                        ]);
                    }

                    $userMessage = AiMessage::create([
                        'conversation_id' => $conversation->id,
                        'user_id' => $freshUser->id,
                        'reply_to_id' => $replyTo?->id,
                        'role' => 'user',
                        'content' => $prompt,
                        'model_id' => $targetModel,
                        'thinking_mode' => $thinkingMode,
                        'excel_meta' => !empty($excelMeta) ? $excelMeta : null,
                    ]);

                    $this->attachTurnAttachments($attachments, $conversation, $userMessage);
                }

                $draft = $this->imageExtraction->extractFromAttachments(
                    $freshUser,
                    $candidateImages,
                    $requestedModule,
                    $prompt,
                    $targetModel
                );

                $answerText = $this->buildImageExtractionAssistantSummary($draft, $prompt);

                $persisted = $this->finalizeTurnPersistence(
                    $freshUser,
                    $conversation,
                    $incognito,
                    $targetModel,
                    $thinkingMode,
                    $answerText,
                    null,
                    null,
                    [],
                    [],
                    $draft,
                    null
                );

                $formattedMsg = $persisted['message'];

                return response()->json([
                    'ok' => true,
                    'incognito' => $incognito,
                    'conversation_id' => $conversation?->id,
                    'conversation' => $persisted['conversation'],
                    'user_message_id' => $userMessage?->id,
                    'assistant_message_id' => $persisted['assistant_message_id'],
                    'message' => $formattedMsg,
                    'answer' => $formattedMsg['content'],
                    'intent' => 'image_form_extraction',
                    'reasoning' => null,
                    'thinking_ms' => null,
                    'model' => $targetModel,
                    'thinking_mode' => $thinkingMode,
                    'sql_queries' => [],
                    'ui_components' => $formattedMsg['ui_components'],
                    'action_payload' => $formattedMsg['action_payload'],
                    'image_extraction' => $draft,
                    'trigger_payload' => null,
                    'usage' => [],
                ]);
            } catch (AuthorizationException $e) {
                return response()->json([
                    'ok' => false,
                    'permission_denied' => true,
                    'message' => $e->getMessage(),
                ], 403);
            } catch (Throwable $e) {
                $safeErr = $this->lm->sanitizeClientError($this->toolLogger->sanitizeError($e->getMessage()));
                Log::error('[AiAssistantController] Image extraction chat failed: ' . $safeErr, [
                    'user_id' => $freshUser->id,
                    'model' => $targetModel,
                ]);

                return response()->json([
                    'ok' => false,
                    'message' => $safeErr !== '' ? $safeErr : 'AI image extraction request failed.',
                ], 502);
            }
        }

        return response()->stream(function () use (
            $freshUser,
            $prompt,
            $incognito,
            $targetModel,
            $thinkingMode,
            $excelMeta,
            $attachments,
            $conversation,
            $replyTo,
            $candidateImages,
            $requestedModule,
            $canViewThinking,
            $canViewSql
        ): void {
            @set_time_limit(max(360, $this->lm->getTimeout() * 2 + 60));
            @ignore_user_abort(true);

            try {
                $this->ensureModelLoadedIfNeeded($targetModel, function (array $stagePayload): void {
                    $this->emitSse('stage', $stagePayload);
                });
                $thinkingMode = $this->lm->resolveThinkingModeForModel($targetModel, $thinkingMode);

                $visionCheck = $this->validateTurnVisionSupport($freshUser, $targetModel, $candidateImages);
                if ($visionCheck !== null) {
                    $this->emitSse('error', $visionCheck);

                    return;
                }

                $userMessage = null;
                if (!$incognito) {
                    if ($conversation === null) {
                        $conversation = AiConversation::create([
                            'user_id' => $freshUser->id,
                            'title' => $this->deriveConversationTitle($prompt, $excelMeta, $attachments),
                            'model_id' => $targetModel,
                            'thinking_mode' => $thinkingMode,
                            'last_message_at' => now(),
                        ]);
                    }

                    $userMessage = AiMessage::create([
                        'conversation_id' => $conversation->id,
                        'user_id' => $freshUser->id,
                        'reply_to_id' => $replyTo?->id,
                        'role' => 'user',
                        'content' => $prompt,
                        'model_id' => $targetModel,
                        'thinking_mode' => $thinkingMode,
                        'excel_meta' => !empty($excelMeta) ? $excelMeta : null,
                    ]);

                    $this->attachTurnAttachments($attachments, $conversation, $userMessage);
                }

                $this->emitSse('meta', [
                    'conversation_id' => $conversation?->id,
                    'user_message_id' => $userMessage?->id,
                    'model' => $targetModel,
                    'thinking_mode' => $thinkingMode,
                    'incognito' => $incognito,
                    'intent' => 'image_form_extraction',
                    'attachments' => $attachments->map(fn (AiAttachment $a) => $a->toClientPayload())->values()->all(),
                    'permissions' => [
                        'select_model' => $freshUser->canSelectAIModel(),
                        'view_thinking' => $canViewThinking,
                        'view_sql' => $canViewSql,
                    ],
                ]);

                $this->emitSse('stage', [
                    'stage' => 'extracting_image_form',
                    'label' => 'Extracting structured ERP form from image...',
                    'target_module' => $requestedModule,
                ]);

                $draft = $this->imageExtraction->extractFromAttachments(
                    $freshUser,
                    $candidateImages,
                    $requestedModule,
                    $prompt,
                    $targetModel
                );

                $answerText = $this->buildImageExtractionAssistantSummary($draft, $prompt);

                $persisted = $this->finalizeTurnPersistence(
                    $freshUser,
                    $conversation,
                    $incognito,
                    $targetModel,
                    $thinkingMode,
                    $answerText,
                    null,
                    null,
                    [],
                    [],
                    $draft,
                    null
                );

                $this->emitSse('thinking_done', [
                    'elapsed_ms' => 0,
                    'has_reasoning' => false,
                ]);

                if ($answerText !== '') {
                    $this->emitSse('answer_delta', ['delta' => $answerText]);
                }

                $this->emitSse('image_extraction', ['draft' => $draft]);
                $this->emitSse('action_payload', ['action_payload' => $draft]);

                $this->emitSse('done', [
                    'ok' => true,
                    'incognito' => $incognito,
                    'conversation_id' => $conversation?->id,
                    'conversation' => $persisted['conversation'],
                    'user_message_id' => $userMessage?->id,
                    'assistant_message_id' => $persisted['assistant_message_id'],
                    'message' => $persisted['message'],
                    'model' => $targetModel,
                    'thinking_mode' => $thinkingMode,
                    'image_extraction' => $draft,
                    'action_payload' => $draft,
                    'usage' => [],
                ]);
            } catch (Throwable $e) {
                $safeErr = $this->lm->sanitizeClientError($this->toolLogger->sanitizeError($e->getMessage()));
                Log::error('[AiAssistantController] Image extraction stream error: ' . $safeErr, [
                    'user_id' => $freshUser->id,
                    'model' => $targetModel,
                ]);
                $this->emitSse('error', [
                    'ok' => false,
                    'message' => $safeErr !== '' ? $safeErr : 'AI image extraction streaming failed.',
                ]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * Build a clear multilingual assistant summary message accompanying an `image_extraction_draft` card.
     *
     * @param array<string, mixed> $draft
     */
    private function buildImageExtractionAssistantSummary(array $draft, string $prompt): string
    {
        $lang = $this->detectShortPromptLanguage($prompt, is_string($draft['document_language'] ?? null) ? $draft['document_language'] : null);
        $moduleKey = (string) ($draft['module'] ?? 'charges');
        $confidencePct = (int) round(((float) ($draft['confidence'] ?? 0)) * 100);
        $summary = trim((string) ($draft['summary'] ?? ''));
        $warnings = is_array($draft['warnings'] ?? null) ? array_values(array_filter(array_map('strval', $draft['warnings']))) : [];
        $missing = is_array($draft['missing_required_fields'] ?? null) ? array_values(array_filter(array_map('strval', $draft['missing_required_fields']))) : [];
        $canSave = !empty($draft['can_save']);
        $permMsg = trim((string) ($draft['missing_permission_message'] ?? ''));

        $formData = is_array($draft['form_data'] ?? null) ? $draft['form_data'] : [];
        $itemCount = 0;
        if (is_array($formData['details'] ?? null)) {
            $itemCount = count($formData['details']);
        } elseif (is_array($formData['rows'] ?? null)) {
            $itemCount = count($formData['rows']);
        } elseif (is_array($formData['spare_part_items'] ?? null)) {
            $itemCount = count($formData['spare_part_items']);
        }

        $lines = [];
        if ($lang === 'fr') {
            $lines[] = "J'ai analysé l'image et préparé un brouillon de formulaire **{$moduleKey}** (confiance : **{$confidencePct}%**).";
            if ($summary !== '') {
                $lines[] = $summary;
            }
            if ($itemCount > 0) {
                $lines[] = "- **Lignes extraites :** {$itemCount}";
            }
            if (!empty($missing)) {
                $lines[] = '- **Champs requis à compléter :** `' . implode('`, `', array_slice($missing, 0, 8)) . '`';
            }
            if (!empty($warnings)) {
                $lines[] = '- **Avertissements :** ' . implode(' ; ', array_slice($warnings, 0, 4));
            }
            $lines[] = $canSave
                ? "Veuillez vérifier et modifier les champs pré-remplis dans le formulaire ci-dessous avant de cliquer sur **Enregistrer** (aucune donnée n'a encore été enregistrée)."
                : ($permMsg !== '' ? $permMsg : "Vous pouvez consulter les données extraites ci-dessous, mais votre rôle ne dispose pas de la permission d'enregistrement.");
        } elseif ($lang === 'es') {
            $lines[] = "He analizado la imagen y preparado un borrador de formulario **{$moduleKey}** (confianza: **{$confidencePct}%**).";
            if ($summary !== '') {
                $lines[] = $summary;
            }
            if ($itemCount > 0) {
                $lines[] = "- **Líneas extraídas:** {$itemCount}";
            }
            if (!empty($missing)) {
                $lines[] = '- **Campos obligatorios por completar:** `' . implode('`, `', array_slice($missing, 0, 8)) . '`';
            }
            if (!empty($warnings)) {
                $lines[] = '- **Advertencias:** ' . implode('; ', array_slice($warnings, 0, 4));
            }
            $lines[] = $canSave
                ? 'Por favor, revise y ajuste los campos rellenados en el formulario antes de hacer clic en **Guardar** (aún no se ha guardado ningún registro).'
                : ($permMsg !== '' ? $permMsg : 'Puede revisar los datos extraídos, pero su rol no tiene permiso para guardar registros en este módulo.');
        } else {
            $lines[] = "I analyzed the image and prepared a pre-filled **{$moduleKey}** form draft (confidence: **{$confidencePct}%**).";
            if ($summary !== '') {
                $lines[] = $summary;
            }
            if ($itemCount > 0) {
                $lines[] = "- **Extracted lines/rows:** {$itemCount}";
            }
            if (!empty($missing)) {
                $lines[] = '- **Required fields to verify/complete:** `' . implode('`, `', array_slice($missing, 0, 8)) . '`';
            }
            if (!empty($warnings)) {
                $lines[] = '- **Warnings:** ' . implode('; ', array_slice($warnings, 0, 4));
            }
            $lines[] = $canSave
                ? 'Please review and edit the pre-filled form card below before clicking **Save** (nothing has been written to the database yet).'
                : ($permMsg !== '' ? $permMsg : 'You can review the extracted values below, but your role lacks permission to save records in this module.');
        }

        return implode("\n\n", $lines);
    }

    private function detectShortPromptLanguage(string $prompt, ?string $fallbackDocLang = null): string
    {
        $lower = mb_strtolower($prompt, 'UTF-8');
        if (preg_match('/\b(enregistrer|enregistre|ins[eé]rer|cr[eé]er|ajouter|facture|livraison|quinzaine|r[eè]glement|fournisseur|formulaire|veuillez|extraire)\b/iu', $lower)) {
            return 'fr';
        }
        if (preg_match('/\b(guardar|insertar|crear|registrar|factura|env[ií]o|proveedor|formulario|extraer|pago)\b/iu', $lower)) {
            return 'es';
        }
        if ($fallbackDocLang !== null && in_array(strtolower($fallbackDocLang), ['fr', 'es', 'en'], true)) {
            return strtolower($fallbackDocLang);
        }

        return 'en';
    }

    /**
     * Validate request inputs, conversation ownership, reply target, and authorized model selection.
     *
     * @return array<string, mixed>|JsonResponse
     */
    private function prepareChatContext(Request $request): array|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'message' => 'nullable|string|max:20000',
            'conversation_id' => 'nullable|integer|min:1',
            'model' => 'nullable|string|max:200',
            'thinking_mode' => 'nullable|string|in:off,none,on,minimal,low,medium,high,xhigh,max',
            'incognito' => 'nullable|boolean',
            'reply_to_id' => 'nullable|integer|min:1',
            'auto_execute' => 'nullable|boolean',
            'lang' => 'nullable|string|max:16',
            'excel_data' => 'nullable|array',
            'excel_meta' => 'nullable|array',
            'attachment_uuids' => 'nullable|array|max:5',
            'attachment_uuids.*' => 'string|uuid',
        ]);

        $prompt = trim((string) ($validated['message'] ?? ''));
        $excelData = is_array($validated['excel_data'] ?? null) ? $validated['excel_data'] : [];
        $excelMeta = is_array($validated['excel_meta'] ?? null) ? $validated['excel_meta'] : [];
        $attachmentUuids = array_values(array_unique(array_filter(array_map('strval', $validated['attachment_uuids'] ?? []))));

        $attachments = new EloquentCollection();
        if (!empty($attachmentUuids)) {
            $foundByUuid = AiAttachment::forUser($user)
                ->ready()
                ->byUuids($attachmentUuids)
                ->get()
                ->keyBy('uuid');

            foreach ($attachmentUuids as $reqUuid) {
                if (!$foundByUuid->has($reqUuid)) {
                    return response()->json([
                        'ok' => false,
                        'message' => 'Requested attachment was not found or is not accessible.',
                    ], 404);
                }
                $attachments->push($foundByUuid->get($reqUuid));
            }

            $imageCount = $attachments->where('kind', AiAttachment::KIND_IMAGE)->count();
            if ($imageCount > 3) {
                return response()->json([
                    'ok' => false,
                    'message' => 'You can attach at most 3 images per message.',
                ], 422);
            }
        }

        if ($prompt === '' && empty($excelData) && $attachments->isEmpty()) {
            return response()->json([
                'ok' => false,
                'message' => 'Please enter a message or attach a file.',
            ], 422);
        }

        if ($prompt === '') {
            $hasImages = $attachments->contains('kind', AiAttachment::KIND_IMAGE);
            $hasSheets = !empty($excelData) || $attachments->contains('kind', AiAttachment::KIND_SPREADSHEET);
            if ($hasImages && !$hasSheets) {
                $prompt = 'Analyze the attached image(s), extract any key figures/tables/text cleanly, and summarize.';
            } elseif ($hasSheets) {
                $prompt = 'Analyze the attached spreadsheet and provide KPI summary cards, insights, and charts.';
            } else {
                $prompt = 'Inspect and summarize the attached document.';
            }
        }

        $incognito = (bool) ($validated['incognito'] ?? false);
        // D2: Legacy auto-execution is permanently disabled regardless of client flag.
        $autoExecute = false;

        // Model permission & embedding check
        $requestedModel = trim((string) ($validated['model'] ?? ''));
        if ($requestedModel !== '') {
            if ($this->lm->isEmbeddingModel($requestedModel)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Embedding models cannot be used for AI chat.',
                ], 422);
            }

            $resolvedModel = $this->lm->resolveModelIdAlias($requestedModel);
            if ($this->lm->isEmbeddingModel($resolvedModel)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Embedding models cannot be used for AI chat.',
                ], 422);
            }

            if (!$user->isModelAllowed($resolvedModel) && !$user->isModelAllowed($requestedModel)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'You do not have permission to use the selected AI model.',
                    'required_permission' => 'ai.select_model',
                ], 403);
            }
        } else {
            $resolvedModel = $this->lm->resolveModelIdAlias($user->getDefaultAIModel());
        }

        $conversation = null;
        if (!$incognito && !empty($validated['conversation_id'])) {
            $conversation = AiConversation::forUser($user)->find((int) $validated['conversation_id']);
            if (!$conversation) {
                return response()->json(['ok' => false, 'message' => 'Conversation not found.'], 404);
            }
        }

        // Prevent cross-conversation or cross-mode replay of already-bound attachments
        foreach ($attachments as $att) {
            if ($att->conversation_id !== null) {
                if ($incognito || $conversation === null || (int) $att->conversation_id !== (int) $conversation->id) {
                    return response()->json([
                        'ok' => false,
                        'message' => 'Requested attachment is bound to a different conversation.',
                    ], 404);
                }
            }
        }

        $replyTo = null;
        if (!empty($validated['reply_to_id'])) {
            $replyTo = AiMessage::forUser($user)->with('toolCalls')->find((int) $validated['reply_to_id']);
        }

        $thinkingMode = $this->lm->resolveThinkingModeForModel(
            $resolvedModel,
            $validated['thinking_mode'] ?? ($conversation?->thinking_mode ?? 'medium')
        );

        return [
            'user' => $user,
            'prompt' => $prompt,
            'incognito' => $incognito,
            'auto_execute' => $autoExecute,
            'model' => $resolvedModel,
            'thinking_mode' => $thinkingMode,
            'conversation' => $conversation,
            'reply_to' => $replyTo,
            'excel_data' => $excelData,
            'excel_meta' => $excelMeta,
            'attachments' => $attachments,
        ];
    }

    /**
     * Check whether the target LLM is already loaded in the AI Engine and auto-load it on demand.
     */
    private function ensureModelLoadedIfNeeded(string $targetModel, ?callable $onStage = null): void
    {
        try {
            $models = $this->lm->listLlmModels(false);
        } catch (Throwable) {
            return;
        }

        if (empty($models)) {
            return;
        }

        $needle = strtolower($targetModel);
        $needleSlug = str_contains($needle, '/') ? substr($needle, strrpos($needle, '/') + 1) : $needle;

        $matched = null;
        foreach ($models as $m) {
            $id = strtolower((string) ($m['id'] ?? ''));
            $slug = strtolower((string) ($m['slug'] ?? ''));
            $inst = strtolower((string) ($m['instance_id'] ?? ''));
            if ($id === $needle || $slug === $needleSlug || ($inst !== '' && $inst === $needle)) {
                $matched = $m;
                break;
            }
        }

        if ($matched === null || !empty($matched['is_loaded'])) {
            return;
        }

        $label = (string) ($matched['display_name'] ?? $matched['name'] ?? $targetModel);
        if ($onStage !== null) {
            $onStage([
                'stage' => 'loading_model',
                'model' => $targetModel,
                'model_label' => $label,
                'label' => "Loading {$label}...",
            ]);
        }

        try {
            $this->lm->loadModel($targetModel);
            $this->lm->detectModelCapabilities($targetModel, true);
        } catch (Throwable $e) {
            Log::warning("[AiAssistantController] Auto-load failed for {$targetModel}: " . $e->getMessage());
        }
    }

    /**
     * Dynamically verify that any attached images are routed only to a vision-capable model.
     *
     * @param EloquentCollection<int, AiAttachment> $attachments
     * @return array<string, mixed>|null
     */
    private function validateTurnVisionSupport(User $user, string $targetModel, EloquentCollection $attachments): ?array
    {
        $hasImages = $attachments->contains('kind', AiAttachment::KIND_IMAGE);
        if (!$hasImages) {
            return null;
        }

        $caps = $this->lm->detectModelCapabilities($targetModel);
        if (!empty($caps['supports_vision'])) {
            return null;
        }

        $visionModels = [];
        try {
            foreach ($this->lm->listLlmModels(false) as $m) {
                if (!is_array($m) || empty($m['supports_vision'])) {
                    continue;
                }
                $mid = (string) ($m['id'] ?? '');
                if ($mid !== '' && $user->isModelAllowed($mid)) {
                    $visionModels[] = [
                        'id' => $mid,
                        'label' => (string) ($m['display_name'] ?? $m['name'] ?? $mid),
                    ];
                }
            }
        } catch (Throwable) {
            $visionModels = [];
        }

        return [
            'ok' => false,
            'vision_not_supported' => true,
            'model' => $targetModel,
            'available_vision_models' => $visionModels,
            'message' => !empty($visionModels)
                ? "The selected model ({$targetModel}) does not support image vision inputs. Switch to a vision-capable model (e.g. {$visionModels[0]['label']})."
                : "The selected model ({$targetModel}) does not support image vision inputs.",
        ];
    }

    /**
     * Link ready draft attachments permanently to the saved conversation & user message.
     *
     * @param EloquentCollection<int, AiAttachment> $attachments
     */
    private function attachTurnAttachments(EloquentCollection $attachments, AiConversation $conversation, AiMessage $userMessage): void
    {
        if ($attachments->isEmpty()) {
            return;
        }

        AiAttachment::query()
            ->where('user_id', $userMessage->user_id)
            ->whereIn('id', $attachments->pluck('id')->all())
            ->update([
                'conversation_id' => $conversation->id,
                'ai_message_id' => $userMessage->id,
                'incognito' => false,
                'expires_at' => null,
            ]);
    }

    /**
     * Deterministic multilingual intent router & priority-table extractor.
     *
     * @return array{
     *   intent: string,
     *   needs_sql: bool,
     *   wants_ui: bool,
     *   wants_crud: bool,
     *   wants_trigger: bool,
     *   priority_tables: array<int, string>
     * }
     */
    private function classifyIntent(string $prompt, bool $hasExcel): array
    {
        $lower = mb_strtolower($prompt, 'UTF-8');

        $priorityTables = $this->detectPriorityTables($lower);

        $wantsUi = (bool) preg_match(
            '/\b(chart|charts|graph|graphique|diagram|histogram|plot|pie|donut|doughnut|bar|line|area|radar|heatmap|scatter|table|tableau|tabla|dashboard|kpi|metrics|indicateurs|compar|reconcil|button|buttons|bouton|boutons|bot[oó]n|navigate|open|go to|camembert|gr[aá]fico)\b/iu',
            $lower
        );

        $isTriggerListQuery = (bool) preg_match('/\b(list|show|get|view|display|afficher|lister|voir|mostrar)\s+(?:all\s+|my\s+)?triggers?\b/iu', $lower);
        $wantsTrigger = !$isTriggerListQuery && (bool) preg_match(
            '/\b(create|add|set|setup|make|watch|monitor|alert|notify|trigger|watcher|déclencheur|alerte|surveill|préviens|notifie|avísame|alerta|umbral|seuil|threshold|reaches|exceeds)\b/iu',
            $lower
        ) && (bool) preg_match(
            '/\b(trigger|watcher|alert\s+me|notify\s+me|when\s+.*(?:reaches|exceeds|drops|below|above|>=|<=|>|<)|if\s+daily|if\s+monthly|surveill|alerte|préviens|avísame|umbral|seuil|threshold)\b/iu',
            $lower
        );

        $isReadQuestion = (bool) preg_match(
            '/^(?:what|how\s+many|how\s+much|which|who|when|where|show|list|get|display|find|calculate|compute|summarize|analyse|analyze|explain|combien|quel|quelle|quels|quelles|afficher|montre|liste|calcule|explique|cu[aá]ntos|cu[aá]l|mostrar|lista|calcula)\b/iu',
            ltrim($lower)
        );
        $mentionsButton = (bool) preg_match('/\b(button|buttons|bouton|boutons|bot[oó]n|link|route)\b/iu', $lower);

        $hasCrudVerb = (bool) preg_match(
            '/\b(insert|create|add|new|update|modify|edit|change|set|delete|remove|destroy|purge|bulk[-_\s]?delete|bulk[-_\s]?insert|bulk[-_\s]?update|import\s+(?:into|to)\s+(?:db|database|table|charges|productions|shippings)|ins[eé]rer|cr[eé]er|ajouter|modifier|mettre\s+[aà]\s+jour|supprimer|effacer|importer|insertar|crear|agregar|actualizar|eliminar|borrar|importar)\b/iu',
            $lower
        );
        $hasCrudTarget = (bool) preg_match(
            '/\b(charge|charges|production|productions|shipping|shippings|supplier|suppliers|client|clients|warehouse|warehouses|inventory|inventories|transfer|transfers|workforce|fortnight|static\s+charge|fish\s+type|row|rows|record|records|entry|entries|ligne|lignes|enregistrement|registro|registros|from\s+this\s+month|of\s+this\s+month|for\s+this\s+month)\b/iu',
            $lower
        );

        $wantsCrud = !$wantsTrigger && !$mentionsButton && $hasCrudVerb && $hasCrudTarget
            && (!$isReadQuestion || (bool) preg_match('/\b(delete|remove|destroy|purge|insert|update|import\s+into|supprimer|modifier|ins[eé]rer|eliminar)\b/iu', $lower));

        if ($wantsTrigger) {
            return [
                'intent' => 'create_trigger',
                'needs_sql' => false,
                'wants_ui' => false,
                'wants_crud' => false,
                'wants_trigger' => true,
                'priority_tables' => $priorityTables,
            ];
        }

        if ($wantsCrud) {
            return [
                'intent' => 'crud_mutation',
                'needs_sql' => false,
                'wants_ui' => false,
                'wants_crud' => true,
                'wants_trigger' => false,
                'priority_tables' => $priorityTables,
            ];
        }

        if ($hasExcel) {
            $mentionsDb = (bool) preg_match(
                '/\b(db|database|erp|reconcil|match|compar|existing|base de donn[eé]es|rapprochement|base de datos)\b/iu',
                $lower
            ) || !empty($priorityTables);

            return [
                'intent' => 'excel_analysis',
                'needs_sql' => $mentionsDb,
                'wants_ui' => true,
                'wants_crud' => false,
                'wants_trigger' => false,
                'priority_tables' => $priorityTables,
            ];
        }

        $isAnalytics = (bool) preg_match(
            '/\b(how\s+many|how\s+much|total|sum|count|avg|average|min|max|top\s+\d+|list|show|report|chart|graph|diagram|pie|donut|bar|line|area|dashboard|kpi|compare|vs\.?|versus|trend|breakdown|balance|stock|revenue|expense|tva|weight|kg|mad|dh|this\s+year|this\s+month|today|yesterday|combien|somme|moyenne|classement|graphique|tableau|rapport|cu[aá]ntos|suma|promedio|gr[aá]fico|tabla)\b/iu',
            $lower
        ) || !empty($priorityTables);

        $isNavOnly = (bool) preg_match(
            '/\b(where\s+is|how\s+(?:do\s+i\s+)?(?:get|go|navigate)|open\s+the|button|buttons|navigation|route|page|o[uù]\s+trouver|aller\s+[aà]|ouvrir\s+la\s+page|d[oó]nde\s+est[aá]|ir\s+a)\b/iu',
            $lower
        ) && !preg_match('/\b(total|sum|how\s+many|count|average|chart|graph|revenue|weight|stock|balance|invoice|tva|report)\b/iu', $lower);

        if ($isNavOnly) {
            return [
                'intent' => 'navigation_help',
                'needs_sql' => false,
                'wants_ui' => true,
                'wants_crud' => false,
                'wants_trigger' => false,
                'priority_tables' => $priorityTables,
            ];
        }

        if ($isAnalytics) {
            return [
                'intent' => 'analytics_db',
                'needs_sql' => true,
                'wants_ui' => $wantsUi || (bool) preg_match('/\b(top\s+\d+|breakdown|monthly|yearly|by\s+\w+|compare|distribution|ranking|list|report)\b/iu', $lower),
                'wants_crud' => false,
                'wants_trigger' => false,
                'priority_tables' => $priorityTables,
            ];
        }

        return [
            'intent' => 'general_chat',
            'needs_sql' => false,
            'wants_ui' => $wantsUi,
            'wants_crud' => false,
            'wants_trigger' => false,
            'priority_tables' => $priorityTables,
        ];
    }

    /**
     * Infer priority ERP tables from prompt keywords so schema prompt prioritizes relevant tables.
     *
     * @return array<int, string>
     */
    private function detectPriorityTables(string $lowerPrompt): array
    {
        $map = [
            '/(?:charge|achat|purchase|reception|frais|depense)/iu' => ['charges', 'detail_charges', 'suppliers', 'charge_categories'],
            '/(?:production|freez|congel|traitement|transform|quality|qualit)/iu' => ['productions', 'detail_productions', 'quality_controls', 'fish_types'],
            '/(?:shipping|vente|sale|export|livraison|expedition)/iu' => ['shippings', 'detail_shippings', 'clients', 'shipping_categories'],
            '/(?:warehouse|entrepot|chambre|stock|fifo|lot|sejour|storage|almacen)/iu' => ['warehouses', 'warehouse_balances', 'warehouse_balance_operations', 'sejour_rates', 'storage_invoices'],
            '/(?:supplier.*invoice|facture.*fournisseur|payment.*order|ordre.*paiement)/iu' => ['supplier_invoices', 'supplier_payments', 'supplier_payment_orders', 'suppliers'],
            '/(?:client.*invoice|facture.*client|order.*transfer)/iu' => ['client_invoices', 'client_payments', 'order_transfers', 'clients'],
            '/(?:invoice|facture|payment|reglement|settlement|rapport.*nouveau)/iu' => ['supplier_invoices', 'client_invoices', 'supplier_payments', 'client_payments', 'rapport_a_nouveaus'],
            '/(?:workforce|worker|ouvrier|quinzaine|fortnight|absence|corporal|section|team)/iu' => ['workforces', 'fortnight_activities', 'corporals', 'sections', 'teams'],
            '/(?:inventory|inventaire|reset)/iu' => ['inventories', 'detail_inventories'],
            '/(?:transfer|transfert)/iu' => ['warehouse_transfers', 'detail_warehouse_transfers'],
            '/(?:fish|poisson|especes|wap|guano|package|emballage)/iu' => ['fish_types', 'fish_type_waps', 'guano_types', 'package_types'],
        ];

        $tables = [];
        foreach ($map as $pattern => $group) {
            if (preg_match($pattern, $lowerPrompt)) {
                array_push($tables, ...$group);
            }
        }

        return array_values(array_unique($tables));
    }

    /**
     * Step 3: Execute live read-only SQL (with 1 auto-repair retry on SQL syntax error) & preprocess Excel context.
     *
     * @param array<string, mixed> $intentInfo
     * @param array<string, mixed> $excelData
     * @return array{
     *   sql_queries: array<int, array<string, mixed>>,
     *   sql_results: array<int, array<string, mixed>>,
     *   all_rows: array<int, array<string, mixed>>,
     *   sql_errors: array<int, string>,
     *   excel_summary: array<string, mixed>
     * }
     */
    private function gatherAnalyticalContext(
        User $user,
        string $prompt,
        string $model,
        array $intentInfo,
        array $excelData,
        bool $canViewSql,
        ?int $contextLength = null,
        ?callable $onStage = null,
        ?callable $onSql = null
    ): array {
        $sqlQueries = [];
        $sqlResults = [];
        $allRows = [];
        $sqlErrors = [];

        $excelSummary = !empty($excelData) ? $this->compactExcelForPrompt($excelData, $contextLength) : [];
        if (!empty($excelSummary) && $onStage !== null) {
            $onStage([
                'stage' => 'analyzing_excel',
                'label' => 'Analyzing Excel workbook...',
            ]);
        }

        if (!empty($intentInfo['needs_sql'])) {
            if ($onStage !== null) {
                $onStage([
                    'stage' => 'querying_db',
                    'label' => 'Querying live ERP database...',
                ]);
            }

            try {
                $priorityTables = $intentInfo['priority_tables'] ?? [];
                $usedSchemaMaxChars = null;
                $sqlChat = $this->requestSqlFromLlm(
                    $user,
                    $prompt,
                    $model,
                    $priorityTables,
                    $contextLength,
                    null,
                    null,
                    $usedSchemaMaxChars
                );

                $rawSql = $this->stripSqlCodeFences((string) ($sqlChat['content'] ?? ''));

                if ($rawSql !== '') {
                    $exec = $this->schemaInspector->executeSafeReadQuery($user, $rawSql);

                    // 1 automatic SQL self-correction retry on SQL syntax / column errors (never retry RBAC blocks)
                    if (empty($exec['ok']) && empty($exec['permission_denied']) && !empty($exec['error'])) {
                        $repairChat = $this->requestSqlFromLlm(
                            $user,
                            $prompt,
                            $model,
                            $priorityTables,
                            $contextLength,
                            (string) $exec['error'],
                            (string) ($exec['sql'] ?? $rawSql),
                            $usedSchemaMaxChars
                        );

                        $repairedSql = $this->stripSqlCodeFences((string) ($repairChat['content'] ?? ''));
                        if ($repairedSql !== '') {
                            $exec = $this->schemaInspector->executeSafeReadQuery($user, $repairedSql);
                        }
                    }

                    if (!empty($exec['ok'])) {
                        $sqlEntry = [
                            'sql' => $exec['sql'],
                            'row_count' => $exec['row_count'],
                            'duration_ms' => $exec['duration_ms'],
                            'tables' => $exec['tables_referenced'] ?? [],
                        ];
                        $sqlQueries[] = $sqlEntry;
                        $sqlResults[] = [
                            'sql' => $exec['sql'],
                            'columns' => $exec['columns'] ?? [],
                            'rows' => $exec['rows'] ?? [],
                            'row_count' => $exec['row_count'] ?? 0,
                            'truncated' => $exec['truncated'] ?? false,
                        ];
                        if (!empty($exec['rows']) && is_array($exec['rows'])) {
                            $allRows = $exec['rows'];
                        }

                        if ($canViewSql && $onSql !== null) {
                            $onSql(array_merge(['query' => $sqlEntry], $sqlEntry));
                        }
                    } elseif (!empty($exec['error'])) {
                        $sqlErrors[] = (string) $exec['error'];
                    }
                }
            } catch (Throwable $e) {
                $sqlErrors[] = 'SQL generation error: ' . $this->lm->sanitizeClientError($e->getMessage());
                Log::warning('[AiAssistantController] SQL generation step failed: ' . $e->getMessage());
            }
        }

        return [
            'sql_queries' => $sqlQueries,
            'sql_results' => $sqlResults,
            'all_rows' => $allRows,
            'sql_errors' => $sqlErrors,
            'excel_summary' => $excelSummary,
        ];
    }

    /**
     * Request a read-only SQL query from the AI Engine, automatically retrying once with a 3,500-char
     * priority-table schema if the model rejects the prompt for context overflow.
     *
     * @param array<int, string> $priorityTables
     * @return array<string, mixed>
     */
    private function requestSqlFromLlm(
        User $user,
        string $prompt,
        string $model,
        array $priorityTables,
        ?int $contextLength,
        ?string $previousError = null,
        ?string $previousSql = null,
        ?int &$usedSchemaMaxChars = null
    ): array {
        $temperature = $previousError === null ? 0.1 : 0.05;

        try {
            $sqlPrompts = $this->promptBuilder->buildSqlGenerationPrompt(
                $user,
                $prompt,
                $previousError,
                $previousSql,
                $priorityTables,
                $contextLength,
                $usedSchemaMaxChars
            );

            return $this->lm->chat([
                ['role' => 'system', 'content' => $sqlPrompts['system']],
                ['role' => 'user', 'content' => $sqlPrompts['user']],
            ], $model, ['thinking_mode' => 'off', 'temperature' => $temperature, 'max_tokens' => 700]);
        } catch (Throwable $e) {
            if ($this->isContextOverflowError($e) && ($usedSchemaMaxChars === null || $usedSchemaMaxChars > 3500)) {
                $usedSchemaMaxChars = 3500;
                $compactTables = !empty($priorityTables)
                    ? $priorityTables
                    : ['charges', 'productions', 'shippings', 'warehouse_balances', 'supplier_invoices', 'client_invoices'];

                $compactPrompts = $this->promptBuilder->buildSqlGenerationPrompt(
                    $user,
                    $prompt,
                    $previousError,
                    $previousSql,
                    $compactTables,
                    $contextLength ?? 8192,
                    3500
                );

                return $this->lm->chat([
                    ['role' => 'system', 'content' => $compactPrompts['system']],
                    ['role' => 'user', 'content' => $compactPrompts['user']],
                ], $model, ['thinking_mode' => 'off', 'temperature' => $temperature, 'max_tokens' => 700]);
            }

            throw $e;
        }
    }

    /**
     * Build messages array with live schema/route/SQL/Excel context plus recent conversation turns.
     *
     * @param array<string, mixed> $intentInfo
     * @param array<string, mixed> $context
     * @param array<int, AiAttachment> $attachments
     * @return array<int, array<string, mixed>>
     */
    private function buildLlmMessages(
        User $user,
        string $prompt,
        ?AiConversation $conversation,
        ?AiMessage $currentUserMsg,
        ?AiMessage $replyTo,
        array $intentInfo,
        array $context,
        ?int $contextLength = null,
        array $attachments = []
    ): array {
        $isTightCtx = $contextLength !== null && $contextLength <= 9000;

        $visionDataUrls = [];
        foreach ($attachments as $att) {
            if (!$att instanceof AiAttachment || $att->kind !== AiAttachment::KIND_IMAGE) {
                continue;
            }
            $dataUrl = $this->fileIngest->buildVisionDataUrl($att);
            if ($dataUrl !== null) {
                $visionDataUrls[] = $dataUrl;
            }
        }

        $systemPrompt = $this->promptBuilder->buildResponseSynthesisPrompt($user, [
            'sql_results' => $context['sql_results'],
            'excel_data' => $context['excel_summary'],
            'wants_ui' => $intentInfo['wants_ui'],
            'wants_crud' => $intentInfo['wants_crud'],
            'wants_trigger' => !empty($intentInfo['wants_trigger']) && $this->segmentGuard->canCreateTriggers($user),
            'context_length' => $contextLength,
        ]);

        if (!empty($context['sql_errors'])) {
            $systemPrompt .= "\n\n=== DATABASE ACCESS / SQL NOTICE ===\n"
                . implode("\n", $context['sql_errors'])
                . "\nClearly inform the user if access was denied due to role permissions; do not fabricate data.";
        }

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        $historyLimit = $isTightCtx ? 4 : 8;
        $historyCharCap = $isTightCtx ? 900 : 2000;

        if ($conversation !== null) {
            $historyRows = $conversation->messages()
                ->with('toolCalls')
                ->when($currentUserMsg !== null, fn ($q) => $q->where('id', '<', $currentUserMsg->id))
                ->orderByDesc('id')
                ->limit($historyLimit)
                ->get()
                ->reverse()
                ->values()
                ->all();

            $sanitizedHistory = $this->permissionGuard->sanitizeConversationHistory($user, $historyRows);

            foreach ($sanitizedHistory as $histMsg) {
                $role = (string) ($histMsg['role'] ?? '');
                if (!in_array($role, ['user', 'assistant'], true)) {
                    continue;
                }
                $content = trim((string) ($histMsg['content'] ?? ''));
                if ($content === '') {
                    continue;
                }
                $messages[] = [
                    'role' => $role,
                    'content' => Str::limit($content, $historyCharCap),
                ];
            }
        }

        $userTurnContent = $prompt;
        if ($replyTo !== null) {
            $replyAuthorized = $replyTo->role !== 'assistant'
                || $this->permissionGuard->isMessageAuthorized($user, $replyTo);
            $rawSnippet = $replyAuthorized
                ? trim((string) $replyTo->content)
                : AiPermissionGuard::REDACTED_HISTORY_NOTICE;
            $snippet = Str::limit($rawSnippet, $isTightCtx ? 160 : 240);
            $userTurnContent = "[Replying to earlier {$replyTo->role} message: \"{$snippet}\"]\n\n{$prompt}";
        }

        $messages[] = UnslothClient::buildMultimodalUserMessage($userTurnContent, $visionDataUrls);

        return $messages;
    }

    /**
     * Determine whether the request should run through the Phase 2/3 native tool-calling orchestrator.
     *
     * @param array<string, mixed> $intentInfo
     * @param array<string, mixed> $excelData
     * @param array<int, AiAttachment> $attachments
     */
    protected function shouldUseNativeAgent(User $user, string $targetModel, array $intentInfo, array $excelData, array $attachments = []): bool
    {
        if (!empty($excelData) && empty($attachments)) {
            return false;
        }

        if (($intentInfo['intent'] ?? '') === 'create_trigger' && $this->segmentGuard->canCreateTriggers($user)) {
            return false;
        }

        try {
            $caps = $this->lm->detectModelCapabilities($targetModel);

            return !empty($caps['detected']) && !empty($caps['supports_tools']);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Build messages array for the native tool-calling agent with RBAC-sanitized history & multimodal parts.
     *
     * @param array<string, AiToolInterface> $authorizedTools
     * @param array<int, AiAttachment> $attachments
     * @return array<int, array<string, mixed>>
     */
    private function buildNativeAgentMessages(
        User $user,
        string $prompt,
        array $authorizedTools,
        ?AiConversation $conversation,
        ?AiMessage $currentUserMsg,
        ?AiMessage $replyTo,
        ?int $contextLength = null,
        array $attachments = []
    ): array {
        $isTightCtx = $contextLength !== null && $contextLength <= 9000;
        $attachmentManifest = [];
        $visionDataUrls = [];

        foreach ($attachments as $att) {
            if (!$att instanceof AiAttachment) {
                continue;
            }
            $attachmentManifest[] = $att->toClientPayload();
            if ($att->kind === AiAttachment::KIND_IMAGE) {
                $dataUrl = $this->fileIngest->buildVisionDataUrl($att);
                if ($dataUrl !== null) {
                    $visionDataUrls[] = $dataUrl;
                }
            }
        }

        $systemPrompt = $this->promptBuilder->buildNativeAgentSystemPrompt(
            $user,
            $authorizedTools,
            $contextLength,
            $attachmentManifest
        );

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        $historyCharCap = $isTightCtx ? 1200 : 2500;
        if ($conversation !== null) {
            $historyRows = $conversation->messages()
                ->with('toolCalls')
                ->when($currentUserMsg !== null, fn ($q) => $q->where('id', '<', $currentUserMsg->id))
                ->orderByDesc('id')
                ->limit(12)
                ->get()
                ->reverse()
                ->values()
                ->all();

            $sanitizedHistory = $this->permissionGuard->sanitizeConversationHistory($user, $historyRows);

            foreach ($sanitizedHistory as $histMsg) {
                $role = (string) ($histMsg['role'] ?? '');
                if (!in_array($role, ['user', 'assistant'], true)) {
                    continue;
                }
                $content = trim((string) ($histMsg['content'] ?? ''));
                if ($content === '') {
                    continue;
                }
                $messages[] = [
                    'role' => $role,
                    'content' => Str::limit($content, $historyCharCap),
                ];
            }
        }

        $userTurnContent = $prompt;
        if ($replyTo !== null) {
            $replyAuthorized = $replyTo->role !== 'assistant'
                || $this->permissionGuard->isMessageAuthorized($user, $replyTo);
            $rawSnippet = $replyAuthorized
                ? trim((string) $replyTo->content)
                : AiPermissionGuard::REDACTED_HISTORY_NOTICE;
            $snippet = Str::limit($rawSnippet, $isTightCtx ? 160 : 240);
            $userTurnContent = "[Replying to earlier {$replyTo->role} message: \"{$snippet}\"]\n\n{$prompt}";
        }

        $messages[] = UnslothClient::buildMultimodalUserMessage($userTurnContent, $visionDataUrls);

        return $messages;
    }

    /**
     * Create a streaming Fence Holdback Processor that strips special JSON fences and
     * leaked `<tool_call>` / `<function=` / `<parameter=` XML from live answer deltas.
     *
     * @return array{
     *   onDelta: callable(string): void,
     *   flush: callable(bool=): void,
     *   reset: callable(): void,
     *   getVisibleAnswer: callable(): string
     * }
     */
    private function createStreamFenceProcessor(
        callable $onProse,
        ?callable $onSynthesizingStage = null,
        ?callable $onClosedFence = null
    ): array {
        $inSpecialFence = false;
        $specialFenceLang = '';
        $specialFenceBody = '';
        $pendingBuffer = '';
        $visibleAnswer = '';
        $synthesizingStageSent = false;

        $xmlFilter = AiContentSanitizer::createStreamXmlFilter(
            static function (string $safeText) use (&$visibleAnswer, $onProse): void {
                if ($safeText === '') {
                    return;
                }
                $visibleAnswer .= $safeText;
                $onProse($safeText);
            }
        );

        $emitProse = static function (string $text) use ($xmlFilter): void {
            if ($text === '') {
                return;
            }
            ($xmlFilter['push'])($text);
        };

        $flush = static function (bool $forceAll = false) use (
            &$pendingBuffer,
            &$inSpecialFence,
            &$specialFenceLang,
            &$specialFenceBody,
            &$visibleAnswer,
            &$synthesizingStageSent,
            $emitProse,
            $onSynthesizingStage,
            $onClosedFence
        ): void {
            $guard = 0;
            while ($guard++ < 40) {
                if ($inSpecialFence) {
                    if (preg_match('/(?:^|\r?\n|(?<=[}\]]))[ \t]*```[ \t]*(?:\r?\n)?/', $specialFenceBody, $m, PREG_OFFSET_CAPTURE)) {
                        $closeOffset = (int) $m[0][1];
                        $closeLen = strlen($m[0][0]);
                        $fenceContent = trim(substr($specialFenceBody, 0, $closeOffset));
                        $remainder = substr($specialFenceBody, $closeOffset + $closeLen);

                        $inSpecialFence = false;
                        $lang = $specialFenceLang;
                        $specialFenceLang = '';
                        $specialFenceBody = '';

                        if ($onClosedFence !== null) {
                            $onClosedFence($lang, $fenceContent);
                        }

                        if ($remainder !== '') {
                            if ($visibleAnswer !== '' && !preg_match('/\s$/', $visibleAnswer) && !preg_match('/^\s/', $remainder)) {
                                $remainder = "\n" . $remainder;
                            }
                            $pendingBuffer = $remainder . $pendingBuffer;
                            continue;
                        }
                        break;
                    }

                    if ($forceAll) {
                        $inSpecialFence = false;
                        $lang = $specialFenceLang;
                        $body = trim((string) preg_replace('/```\s*$/', '', $specialFenceBody));
                        $specialFenceLang = '';
                        $specialFenceBody = '';
                        if ($onClosedFence !== null) {
                            $onClosedFence($lang, $body);
                        }
                    }
                    break;
                }

                if ($pendingBuffer === '') {
                    break;
                }

                $fencePos = strpos($pendingBuffer, '```');
                if ($fencePos === false) {
                    if ($forceAll) {
                        $emitProse($pendingBuffer);
                        $pendingBuffer = '';
                        break;
                    }
                    if (preg_match('/(`{1,2})$/', $pendingBuffer, $btMatch)) {
                        $holdLen = strlen($btMatch[1]);
                        $emitProse(substr($pendingBuffer, 0, -$holdLen));
                        $pendingBuffer = $btMatch[1];
                    } else {
                        $emitProse($pendingBuffer);
                        $pendingBuffer = '';
                    }
                    break;
                }

                if ($fencePos > 0) {
                    $emitProse(substr($pendingBuffer, 0, $fencePos));
                    $pendingBuffer = substr($pendingBuffer, $fencePos);
                }

                $afterTicks = substr($pendingBuffer, 3);
                if (preg_match('/^(ui-json|action-json|trigger-json)(?:[ \t]*\r?\n|[ \t]+|(?=[{\[]))/i', $afterTicks, $hdrMatch)) {
                    $inSpecialFence = true;
                    $specialFenceLang = strtolower($hdrMatch[1]);
                    $specialFenceBody = substr($afterTicks, strlen($hdrMatch[0]));
                    $pendingBuffer = '';

                    if (!$synthesizingStageSent) {
                        $synthesizingStageSent = true;
                        if ($onSynthesizingStage !== null) {
                            $onSynthesizingStage();
                        }
                    }
                    continue;
                }

                $lowerAfter = strtolower($afterTicks);
                $isPartialSpecialHeader = $afterTicks === ''
                    || str_starts_with('ui-json', $lowerAfter)
                    || str_starts_with('action-json', $lowerAfter)
                    || str_starts_with('trigger-json', $lowerAfter)
                    || preg_match('/^(?:ui-json|action-json|trigger-json)[ \t]*$/i', $afterTicks);

                if ($isPartialSpecialHeader) {
                    if ($forceAll) {
                        if ($afterTicks === '') {
                            $emitProse($pendingBuffer);
                        }
                        $pendingBuffer = '';
                        break;
                    }
                    break;
                }

                $nlPos = strpos($pendingBuffer, "\n");
                if ($nlPos === false) {
                    if ($forceAll) {
                        if (preg_match('/^(?:ui-json|action-json|trigger-json)\b/i', $afterTicks)) {
                            $pendingBuffer = '';
                        } else {
                            $emitProse($pendingBuffer);
                            $pendingBuffer = '';
                        }
                        break;
                    }
                    $emitProse($pendingBuffer);
                    $pendingBuffer = '';
                    break;
                }

                $emitProse(substr($pendingBuffer, 0, $nlPos + 1));
                $pendingBuffer = substr($pendingBuffer, $nlPos + 1);
            }
        };

        $flushOuter = static function (bool $forceAll = false) use ($flush, $xmlFilter): void {
            $flush($forceAll);
            if ($forceAll) {
                ($xmlFilter['flush'])();
            }
        };

        $reset = static function () use (
            &$inSpecialFence,
            &$specialFenceLang,
            &$specialFenceBody,
            &$pendingBuffer,
            &$visibleAnswer,
            &$synthesizingStageSent,
            $xmlFilter
        ): void {
            $inSpecialFence = false;
            $specialFenceLang = '';
            $specialFenceBody = '';
            $pendingBuffer = '';
            $visibleAnswer = '';
            $synthesizingStageSent = false;
            ($xmlFilter['reset'])();
        };

        $onDelta = static function (string $delta) use (&$inSpecialFence, &$specialFenceBody, &$pendingBuffer, $flush): void {
            if ($inSpecialFence) {
                $specialFenceBody .= $delta;
            } else {
                $pendingBuffer .= $delta;
            }
            $flush(false);
        };

        return [
            'onDelta' => $onDelta,
            'flush' => $flushOuter,
            'reset' => $reset,
            'getVisibleAnswer' => static function () use (&$visibleAnswer): string {
                return $visibleAnswer;
            },
        ];
    }

    /**
     * Fallback UI synthesis + CRUD/Trigger extraction when LLM skipped fenced JSON blocks.
     *
     * @param array<string, mixed> $intentInfo
     * @param array<string, mixed> $context
     * @param array<string, mixed> $excelData
     * @param array<int, array<string, mixed>> $uiComponents
     */
    private function runPostProcessingFallbacks(
        User $user,
        string $prompt,
        string $model,
        array $intentInfo,
        array $context,
        array $excelData,
        bool $autoExecute,
        array &$uiComponents,
        ?array &$actionPayload,
        ?array &$triggerPayload,
        callable $onUi,
        callable $onAction,
        callable $onTrigger,
        ?int $contextLength = null
    ): array {
        if ($triggerPayload === null && !empty($intentInfo['wants_trigger']) && $this->segmentGuard->canCreateTriggers($user)) {
            try {
                $trigPrompts = $this->promptBuilder->buildTriggerExtractionPrompt($user, $prompt, $contextLength);
                $trigJson = $this->lm->chatJson([
                    ['role' => 'system', 'content' => $trigPrompts['system']],
                    ['role' => 'user', 'content' => $trigPrompts['user']],
                ], $model, ['thinking_mode' => 'off', 'temperature' => 0.1]);

                if (!empty($trigJson['ok']) && is_array($trigJson['data'])) {
                    $trigRes = $this->processTriggerSpec($user, $trigJson['data'], $prompt);
                    if ($trigRes['created'] !== null) {
                        $onTrigger($trigRes['created']);
                    } elseif ($trigRes['banner'] !== null) {
                        $onUi([$trigRes['banner']]);
                    }
                }
            } catch (Throwable $e) {
                Log::warning('[AiAssistantController] Trigger fallback extraction failed: ' . $e->getMessage());
            }
        }

        $shouldSynthesizeUi = empty($uiComponents)
            && empty($actionPayload)
            && empty($triggerPayload)
            && (
                !empty($context['all_rows'])
                || !empty($excelData)
                || !empty($intentInfo['wants_ui'])
                || in_array($intentInfo['intent'], ['analytics_db', 'excel_analysis', 'navigation_help'], true)
            );

        if ($shouldSynthesizeUi) {
            $synthesized = $this->uiBlueprint->synthesizeFromData(
                $prompt,
                $context['all_rows'],
                $excelData,
                $user
            );
            if (!empty($synthesized)) {
                $onUi($synthesized);
            }
        }

        return $uiComponents;
    }

    /**
     * Permanently retired in Stage 4B (D2): legacy `action-json` specifications are never executed
     * and record a `legacy_crud_blocked` audit event.
     *
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $excelData
     * @return array<string, mixed>
     */
    private function processCrudSpec(User $user, array $spec, array $excelData, bool $autoExecute): array
    {
        $table = strtolower(trim((string) ($spec['table'] ?? '')));
        $operation = strtolower(trim((string) ($spec['operation'] ?? $spec['action'] ?? '')));

        $audit = $this->mutationAudit->record('legacy_crud_blocked', $user, [
            'permission_granted' => false,
            'module_key' => $table !== '' ? $table : 'legacy_crud',
            'action_name' => $operation !== '' ? $operation : 'action_json',
            'domain_service' => AiCrudExecutorService::class,
            'result_status' => 'retired',
            'result_summary' => [
                'ok' => false,
                'code' => 'legacy_crud_retired',
                'legacy_retired' => true,
                'table' => $table,
                'operation' => $operation,
            ],
            'error_message' => 'Legacy action-json CRUD specification retired in Stage 4B (HTTP 410).',
        ]);

        return [
            'ok' => false,
            'status' => 'retired',
            'http_status' => 410,
            'code' => 'legacy_crud_retired',
            'legacy_retired' => true,
            'executed' => false,
            'permission_denied' => true,
            'table' => $table,
            'operation' => $operation,
            'audit_ref' => $audit->audit_ref,
            'summary' => (string) ($spec['summary'] ?? ''),
            'message' => 'Legacy action-json CRUD execution is permanently retired. Use Stage 4B mutation proposals.',
        ];
    }

    /**
     * Attach persisted assistant message ID to any mutation proposals staged during this run.
     *
     * @param array<int, array<string, mixed>> $proposals
     * @param array<string, mixed> $persisted
     */
    private function linkProposalsToAssistantMessage(
        User $user,
        array $proposals,
        int $assistantMessageId,
        array &$persisted
    ): void {
        $uuids = array_values(array_unique(array_filter(array_map(
            static fn (array $p): string => trim((string) ($p['uuid'] ?? '')),
            $proposals
        ))));

        if (!empty($uuids)) {
            AiMutationProposal::query()
                ->where('user_id', $user->id)
                ->whereIn('uuid', $uuids)
                ->whereNull('ai_message_id')
                ->update(['ai_message_id' => $assistantMessageId]);
        }

        if (is_array($persisted['message']['action_payload'] ?? null)) {
            $persisted['message']['action_payload']['ai_message_id'] = $assistantMessageId;
            AiMessage::query()
                ->whereKey($assistantMessageId)
                ->update(['action_payload' => $persisted['message']['action_payload']]);
        }
    }

    /**
     * Create an AI Trigger from extracted ```trigger-json spec or return a clean error alert banner if unauthorized/invalid.
     *
     * @param array<string, mixed> $spec
     * @return array{created: ?array<string, mixed>, banner: ?array<string, mixed>}
     */
    private function processTriggerSpec(User $user, array $spec, string $prompt): array
    {
        // Strict zero-bypass Triggers creation gate: skip silently if caller lacks explicit ai.triggers.create
        if (!$this->segmentGuard->canCreateTriggers($user)) {
            return ['created' => null, 'banner' => null];
        }

        if (empty($spec['natural_prompt'])) {
            $spec['natural_prompt'] = $prompt;
        }

        $res = $this->triggerEvaluator->parseAndCreateTrigger($user, $spec, false);
        if (!empty($res['ok']) && is_array($res['trigger'] ?? null)) {
            $trigger = $res['trigger'];
            try {
                broadcast(new \App\Events\ModelChanged(
                    'AiTrigger',
                    'created',
                    (int) $trigger['id'],
                    $user->name,
                    $trigger,
                    $user->id,
                    AiSegmentPermissionGuard::PERM_TRIGGERS_VIEW,
                    ['App.Models.User.' . $user->id]
                ))->toOthers();
            } catch (Throwable) {
                // Non-fatal if reverb/pusher offline
            }

            return ['created' => $trigger, 'banner' => null];
        }

        return [
            'created' => null,
            'banner' => [
                'type' => 'alert_banner',
                'variant' => !empty($res['permission_denied']) ? 'error' : 'warning',
                'title' => !empty($res['permission_denied']) ? 'Trigger Permission Denied' : 'Trigger Not Created',
                'message' => (string) ($res['message'] ?? 'Unable to create trigger from specification.'),
                'icon' => 'mdi-shield-alert-outline',
            ],
        ];
    }

    /**
     * Persist assistant AiMessage when !$incognito and return formatted payload with strict RBAC redaction.
     *
     * @param array<int, array<string, mixed>> $sqlQueries
     * @param array<int, array<string, mixed>> $uiComponents
     * @param array<int, array<string, mixed>> $agentToolCalls
     * @return array{assistant_message_id: ?int, message: array<string, mixed>, conversation: ?array<string, mixed>}
     */
    private function finalizeTurnPersistence(
        User $user,
        ?AiConversation $conversation,
        bool $incognito,
        string $model,
        string $thinkingMode,
        string $content,
        ?string $reasoning,
        ?int $thinkingMs,
        array $sqlQueries,
        array $uiComponents,
        ?array $actionPayload,
        ?array $triggerPayload,
        ?string $agentRunId = null,
        array $agentToolCalls = []
    ): array {
        $canViewThinking = $user->canViewAIThinking();
        $canViewSql = $user->canViewAISql();

        if (!$incognito && $conversation !== null) {
            $assistantMessage = AiMessage::create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'role' => 'assistant',
                'content' => $content,
                'reasoning' => $reasoning !== null && trim($reasoning) !== '' ? $reasoning : null,
                'thinking_ms' => $thinkingMs,
                'model_id' => $model,
                'thinking_mode' => $thinkingMode,
                'sql_queries' => !empty($sqlQueries) ? $sqlQueries : null,
                'ui_components' => !empty($uiComponents) ? $uiComponents : null,
                'action_payload' => $actionPayload,
                'trigger_payload' => $triggerPayload,
            ]);

            if ($agentRunId !== null && trim($agentRunId) !== '') {
                $this->toolLogger->attachAssistantMessage(trim($agentRunId), (int) $assistantMessage->id);
            }

            $assistantMessage->load([
                'replyTo:id,role,content,sql_queries,ui_components,action_payload,trigger_payload,created_at',
                'replyTo.toolCalls',
                'toolCalls',
                'attachments',
            ]);

            $conversation->update([
                'model_id' => $model,
                'thinking_mode' => $thinkingMode,
                'last_message_at' => now(),
            ]);

            $freshConv = $conversation->fresh()->loadCount('messages')->load('latestMessage.toolCalls');

            return [
                'assistant_message_id' => $assistantMessage->id,
                'message' => $this->formatMessagePayload($assistantMessage, $user),
                'conversation' => $this->formatConversationPayload($freshConv, $user),
            ];
        }

        return [
            'assistant_message_id' => null,
            'conversation' => null,
            'message' => [
                'id' => null,
                'conversation_id' => null,
                'user_id' => $user->id,
                'reply_to_id' => null,
                'reply_to' => null,
                'role' => 'assistant',
                'content' => $content,
                'reasoning' => $canViewThinking ? $reasoning : null,
                'thinking_ms' => $thinkingMs,
                'model_id' => $model,
                'thinking_mode' => $thinkingMode,
                'feedback' => null,
                'sql_queries' => $canViewSql ? $sqlQueries : [],
                'ui_components' => $uiComponents,
                'action_payload' => $actionPayload,
                'trigger_payload' => $triggerPayload,
                'excel_meta' => null,
                'attachments' => [],
                'agent_run_id' => $agentRunId,
                'tool_calls' => $agentToolCalls,
                'created_at' => now()->toIso8601String(),
                'created_at_formatted' => now()->format('Y-m-d H:i:s'),
                'updated_at' => now()->toIso8601String(),
            ],
        ];
    }

    /**
     * Format an AiConversation row consistently for sidebar & metadata payloads.
     *
     * @return array<string, mixed>
     */
    private function formatConversationPayload(AiConversation $conv, ?User $user = null): array
    {
        $latest = $conv->relationLoaded('latestMessage') ? $conv->latestMessage : null;
        $preview = null;
        if ($latest) {
            $isLatestAuthorized = $user === null
                || $latest->role !== 'assistant'
                || $this->permissionGuard->isMessageAuthorized($user, $latest);
            $preview = $isLatestAuthorized
                ? Str::limit(trim((string) $latest->content), 120)
                : AiPermissionGuard::REDACTED_HISTORY_NOTICE;
        }

        return [
            'id' => $conv->id,
            'user_id' => $conv->user_id,
            'title' => $conv->title,
            'model_id' => $conv->model_id,
            'thinking_mode' => $conv->thinking_mode,
            'messages_count' => $conv->messages_count ?? null,
            'last_message_preview' => $preview,
            'last_message_at' => $conv->last_message_at?->toIso8601String(),
            'created_at' => $conv->created_at?->toIso8601String(),
            'updated_at' => $conv->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Format an AiMessage row with timestamps, reply metadata, feedback, UI/Action/Trigger payloads & RBAC redaction.
     *
     * @return array<string, mixed>
     */
    private function formatMessagePayload(AiMessage $msg, User $user): array
    {
        $canViewThinking = $user->canViewAIThinking();
        $canViewSql = $user->canViewAISql();
        $isMessageAuthorized = $msg->role !== 'assistant'
            || $this->permissionGuard->isMessageAuthorized($user, $msg);

        $replyTo = $msg->relationLoaded('replyTo') ? $msg->replyTo : null;
        $replyToPayload = null;
        if ($replyTo) {
            $replyToAuthorized = $replyTo->role !== 'assistant'
                || $this->permissionGuard->isMessageAuthorized($user, $replyTo);
            $replyToPayload = [
                'id' => $replyTo->id,
                'role' => $replyTo->role,
                'content' => $replyToAuthorized
                    ? Str::limit(trim((string) $replyTo->content), 200)
                    : AiPermissionGuard::REDACTED_HISTORY_NOTICE,
                'created_at' => $replyTo->created_at?->toIso8601String(),
            ];
        }

        $toolCallsCollection = $msg->relationLoaded('toolCalls') ? $msg->toolCalls : collect();
        $toolCalls = $isMessageAuthorized
            ? $toolCallsCollection
                ->map(fn (AiToolCall $tc): array => $tc->toClientSummary($canViewSql))
                ->values()
                ->all()
            : [];

        $attachmentsCollection = $msg->relationLoaded('attachments') ? $msg->attachments : collect();
        $attachmentsPayload = $isMessageAuthorized
            ? $attachmentsCollection
                ->map(fn (AiAttachment $att): array => $att->toClientPayload())
                ->values()
                ->all()
            : [];

        return [
            'id' => $msg->id,
            'conversation_id' => $msg->conversation_id,
            'user_id' => $msg->user_id,
            'reply_to_id' => $msg->reply_to_id,
            'reply_to' => $replyToPayload,
            'role' => $msg->role,
            'content' => $isMessageAuthorized ? (string) $msg->content : AiPermissionGuard::REDACTED_HISTORY_NOTICE,
            'reasoning' => ($isMessageAuthorized && $canViewThinking) ? $msg->reasoning : null,
            'thinking_ms' => $msg->thinking_ms,
            'model_id' => $msg->model_id,
            'thinking_mode' => $msg->thinking_mode,
            'feedback' => $msg->feedback,
            'sql_queries' => ($isMessageAuthorized && $canViewSql) ? ($msg->sql_queries ?? []) : [],
            'ui_components' => $isMessageAuthorized ? ($msg->ui_components ?? []) : [],
            'action_payload' => $isMessageAuthorized ? $msg->action_payload : null,
            'trigger_payload' => $isMessageAuthorized ? $msg->trigger_payload : null,
            'excel_meta' => $msg->excel_meta,
            'attachments' => $attachmentsPayload,
            'agent_run_id' => $isMessageAuthorized ? $toolCallsCollection->first()?->agent_run_id : null,
            'tool_calls' => $toolCalls,
            'created_at' => $msg->created_at?->toIso8601String(),
            'created_at_formatted' => $msg->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $msg->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Compact uploaded Excel workbook payload for LLM prompt synthesis without dropping sheet statistics.
     *
     * @param array<string, mixed> $excelData
     * @return array<string, mixed>
     */
    private function compactExcelForPrompt(array $excelData, ?int $contextLength = null): array
    {
        if (empty($excelData['sheets']) || !is_array($excelData['sheets'])) {
            return $excelData;
        }

        $isTightCtx = $contextLength !== null && $contextLength <= 9000;
        $sheetLimit = $isTightCtx ? 3 : 5;
        $rowLimit = $isTightCtx ? 40 : 120;

        $compactSheets = [];
        foreach (array_slice($excelData['sheets'], 0, $sheetLimit) as $sheet) {
            if (!is_array($sheet)) {
                continue;
            }
            $rows = is_array($sheet['rows'] ?? null) ? array_slice($sheet['rows'], 0, $rowLimit) : [];
            $compactSheets[] = [
                'name' => $sheet['name'] ?? 'Sheet1',
                'row_count' => $sheet['row_count'] ?? count($rows),
                'column_count' => $sheet['column_count'] ?? count($sheet['headers'] ?? []),
                'headers' => $sheet['headers'] ?? [],
                'column_stats' => $sheet['column_stats'] ?? [],
                'rows' => $rows,
                'truncated' => count($sheet['rows'] ?? []) > count($rows),
            ];
        }

        return [
            'file_name' => $excelData['file_name'] ?? $excelData['fileName'] ?? 'workbook.xlsx',
            'sheet_count' => $excelData['sheet_count'] ?? count($compactSheets),
            'active_sheet' => $excelData['active_sheet'] ?? ($compactSheets[0]['name'] ?? null),
            'total_rows' => $excelData['total_rows'] ?? 0,
            'sheets' => $compactSheets,
        ];
    }

    private function resolveModelContextLength(string $model): ?int
    {
        try {
            return $this->lm->getModelContextLength($model);
        } catch (Throwable) {
            return null;
        }
    }

    private function isContextOverflowError(Throwable $e): bool
    {
        return (bool) preg_match(
            '/exceed_context_size_error|context[_\s-]size|context[_\s-]length|maximum context|too many tokens|\b400\b/i',
            $e->getMessage()
        );
    }

    private function deriveConversationTitle(string $prompt, array $excelMeta, ?EloquentCollection $attachments = null): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $prompt));
        if ($clean !== '') {
            return Str::limit($clean, 72);
        }
        if ($attachments && $attachments->isNotEmpty()) {
            $first = $attachments->first();
            return Str::limit(ucfirst((string) $first->kind) . ': ' . (string) $first->original_name, 72);
        }
        if (!empty($excelMeta['file_name'])) {
            return Str::limit('Excel: ' . (string) $excelMeta['file_name'], 72);
        }

        return 'AI Conversation';
    }

    private function buildEmptyAnswerFallback(?array $actionPayload, ?array $triggerPayload, array $uiComponents): string
    {
        if ($actionPayload !== null) {
            return (string) ($actionPayload['message'] ?? $actionPayload['summary'] ?? 'Prepared the database action below.');
        }
        if ($triggerPayload !== null) {
            return 'Created real-time watcher: **' . ($triggerPayload['title'] ?? 'AI Trigger') . '**.';
        }
        if (!empty($uiComponents)) {
            foreach ($uiComponents as $comp) {
                if (is_array($comp) && ($comp['type'] ?? null) === 'file_export') {
                    $title = trim((string) ($comp['title'] ?? 'Data Export'));
                    $rowCount = (int) ($comp['row_count'] ?? 0);
                    $formats = is_array($comp['formats'] ?? null) ? $comp['formats'] : [];
                    $formatLabels = [];
                    if (in_array('xlsx', $formats, true)) {
                        $formatLabels[] = 'Excel (.xlsx)';
                    }
                    if (in_array('csv', $formats, true)) {
                        $formatLabels[] = 'CSV (.csv)';
                    }
                    $formatText = !empty($formatLabels) ? implode(' and ', $formatLabels) : 'Excel/CSV';

                    return sprintf(
                        'Your export **%s** (%s row%s) is ready to download below in %s format.',
                        $title,
                        number_format($rowCount),
                        $rowCount === 1 ? '' : 's',
                        $formatText
                    );
                }
            }

            return 'Here is the requested visual summary.';
        }

        return '';
    }

    private function stripSqlCodeFences(string $text): string
    {
        $trimmed = trim($text);
        if (preg_match('/```(?:sql)?\s*\R([\s\S]*?)```/i', $trimmed, $m)) {
            $trimmed = trim($m[1]);
        }

        return $trimmed;
    }

    private function refreshConversationLastMessageAt(int $conversationId): void
    {
        $conv = AiConversation::find($conversationId);
        if (!$conv) {
            return;
        }
        $latestAt = AiMessage::where('conversation_id', $conversationId)->max('created_at');
        $conv->update(['last_message_at' => $latestAt ?? $conv->created_at]);
    }

    /**
     * Emit one SSE event frame and flush cleanly across both PHP-FPM and CLI/test output buffers.
     *
     * @param array<string, mixed> $data
     */
    private function emitSse(string $event, array $data): void
    {
        $json = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            $json = '{}';
        }

        echo "event: {$event}\n";
        echo "data: {$json}\n\n";

        if (!app()->runningUnitTests()) {
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            @flush();
        }
    }
}
