<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\AiAttachment;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\Ai\Agent\AiToolExecutionLogger;
use App\Services\Ai\ImageExtraction\AiImageExtractionService;
use App\Services\Ai\ImageExtraction\ImageExtractionPermissionGuard;
use App\Services\Ai\ImageExtraction\ImageExtractionSaveService;
use App\Services\Ai\ImageExtraction\ImageExtractionSchemaRegistry;
use App\Services\Ai\UnslothClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Stage-safe HTTP controller for AI Image Analysis & Interactive Form-Extraction-to-Save.
 *
 * Every endpoint enforces strict zero-bypass fresh-DB RBAC via ImageExtractionPermissionGuard
 * (no is_super_admin or role-name shortcut).
 */
class AiImageExtractionController extends Controller
{
    public function __construct(
        private ImageExtractionPermissionGuard $permissionGuard,
        private ImageExtractionSchemaRegistry $schemaRegistry,
        private AiImageExtractionService $extractionService,
        private ImageExtractionSaveService $saveService,
        private UnslothClient $lm,
        private ?AiToolExecutionLogger $toolLogger = null
    ) {
        $this->toolLogger ??= app(AiToolExecutionLogger::class);
    }

    /**
     * GET /api/ai/image-extract/modules
     *
     * Return all 8 supported ERP target modules with CLAUDE.md design tokens and
     * fresh-DB per-user view/save capability flags.
     */
    public function modules(Request $request): JsonResponse
    {
        try {
            $freshUser = $this->permissionGuard->assertAiAccess($request->user());
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage(), [ImageExtractionPermissionGuard::PERM_AI_VIEW]);
        }

        $modules = [];
        foreach ($this->schemaRegistry->allModules() as $key => $meta) {
            $modules[] = [
                'module_key' => $meta['module_key'],
                'model' => $meta['model'],
                'label' => $meta['label'],
                'accent_color' => $meta['accent_color'],
                'hero_gradient' => $meta['hero_gradient'],
                'icon' => $meta['icon'],
                'route_name' => $meta['route_name'],
                'can_save' => $this->permissionGuard->canCreateModule($freshUser, $key),
                'can_view' => $this->permissionGuard->canViewModule($freshUser, $key),
                'create_permissions' => $meta['create_permissions'],
                'view_permissions' => $meta['view_permissions'],
            ];
        }

        return response()->json([
            'ok' => true,
            'modules' => $modules,
        ], 200);
    }

    /**
     * POST /api/ai/image-extract/analyze
     *
     * Extract structured ERP form data from 1–3 owner-scoped ready image attachments,
     * perform deterministic ERP entity matching, and return both the interactive draft
     * and authorized module reference dropdown options.
     */
    public function analyze(Request $request): JsonResponse
    {
        try {
            $freshUser = $this->permissionGuard->assertAiAccess($request->user());
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage(), [ImageExtractionPermissionGuard::PERM_AI_VIEW]);
        }

        $validated = $request->validate([
            'attachment_uuids' => 'required|array|min:1|max:3',
            'attachment_uuids.*' => 'required|string|uuid',
            'target_module' => 'nullable|string|max:64',
            'prompt' => 'nullable|string|max:4000',
            'model' => 'nullable|string|max:200',
            'conversation_id' => 'nullable|integer|min:1',
            'ai_message_id' => 'nullable|integer|min:1',
        ]);

        $targetModule = null;
        if (isset($validated['target_module']) && trim((string) $validated['target_module']) !== '') {
            $targetModule = $this->permissionGuard->normalizeModuleKey((string) $validated['target_module']);
            if ($targetModule === null) {
                $rawMod = trim((string) $validated['target_module']);

                return response()->json([
                    'ok' => false,
                    'message' => "Unsupported target module '{$rawMod}'.",
                    'errors' => ['target_module' => ["Unsupported target module '{$rawMod}'."]],
                ], 422);
            }
        }

        $requestedUuids = array_values(array_unique(array_map(
            static fn ($u): string => strtolower(trim((string) $u)),
            $validated['attachment_uuids']
        )));
        $foundByUuid = AiAttachment::forUser($freshUser->id)
            ->ready()
            ->where('kind', AiAttachment::KIND_IMAGE)
            ->byUuids($requestedUuids)
            ->get()
            ->keyBy('uuid');

        $images = collect();
        foreach ($requestedUuids as $uuid) {
            if ($foundByUuid->has($uuid)) {
                $images->push($foundByUuid->get($uuid));
            }
        }

        if ($images->isEmpty() || $images->count() !== count($requestedUuids)) {
            return response()->json([
                'ok' => false,
                'message' => 'One or more requested image attachments were not found or are not accessible.',
                'errors' => ['attachment_uuids' => ['At least one accessible ready image attachment owned by you is required.']],
            ], 422);
        }

        $modelResolution = $this->resolveVisionModel(
            $freshUser,
            isset($validated['model']) ? trim((string) $validated['model']) : null
        );
        if (!$modelResolution['ok']) {
            return $modelResolution['response'];
        }
        $resolvedModel = (string) $modelResolution['model'];

        try {
            @set_time_limit(max(300, $this->lm->getTimeout() + 60));

            $draft = $this->extractionService->extractFromAttachments(
                $freshUser,
                $images,
                $targetModule,
                (string) ($validated['prompt'] ?? ''),
                $resolvedModel
            );

            $detectedModule = (string) ($draft['module'] ?? '');
            $options = [];
            if (
                $detectedModule !== ''
                && (
                    $this->permissionGuard->canCreateModule($freshUser, $detectedModule)
                    || $this->permissionGuard->canViewModule($freshUser, $detectedModule)
                )
            ) {
                $options = $this->schemaRegistry->getReferenceOptionsForModule($freshUser, $detectedModule);
            }

            if (!empty($validated['ai_message_id'])) {
                $persistedMsg = AiMessage::forUser($freshUser)->find((int) $validated['ai_message_id']);
                if ($persistedMsg !== null) {
                    $existingPayload = is_array($persistedMsg->action_payload) ? $persistedMsg->action_payload : null;
                    $alreadySaved = is_array($existingPayload)
                        && ($existingPayload['kind'] ?? null) === 'image_extraction_draft'
                        && ($existingPayload['status'] ?? null) === 'saved';
                    if (!$alreadySaved) {
                        $persistedMsg->action_payload = $draft;
                        $persistedMsg->save();
                    }
                }
            }

            return response()->json([
                'ok' => true,
                'draft' => $draft,
                'options' => $options,
                'model' => $resolvedModel,
            ], 200);
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            $safeErr = $this->lm->sanitizeClientError($this->toolLogger->sanitizeError($e->getMessage()));
            Log::error('[AiImageExtractionController] Image extraction analyze failed: ' . $safeErr, [
                'user_id' => $freshUser->id,
                'model' => $resolvedModel,
                'target_module' => $targetModule,
            ]);

            return response()->json([
                'ok' => false,
                'message' => $safeErr !== '' ? $safeErr : 'AI image extraction failed.',
            ], 502);
        }
    }

    /**
     * GET /api/ai/image-extract/options/{module}
     *
     * Return strictly permission-gated reference dropdown options for the requested ERP module.
     */
    public function options(Request $request, string $module): JsonResponse
    {
        try {
            $freshUser = $this->permissionGuard->assertAiAccess($request->user());
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage(), [ImageExtractionPermissionGuard::PERM_AI_VIEW]);
        }

        $canonical = $this->permissionGuard->normalizeModuleKey($module);
        if ($canonical === null) {
            return response()->json([
                'ok' => false,
                'message' => "Unsupported image extraction module '{$module}'.",
            ], 422);
        }

        try {
            $this->permissionGuard->assertModuleReadOrCreatePermission($freshUser, $canonical);
            $options = $this->schemaRegistry->getReferenceOptionsForModule($freshUser, $canonical);

            return response()->json([
                'ok' => true,
                'module' => $canonical,
                'options' => $options,
            ], 200);
        } catch (AuthorizationException $e) {
            $required = array_values(array_unique(array_merge(
                $this->permissionGuard->getCreatePermissionsForModule($canonical),
                $this->permissionGuard->getViewPermissionsForModule($canonical)
            )));

            return $this->forbiddenResponse($e->getMessage(), $required);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /api/ai/image-extract/save
     *
     * Persist a user-verified extracted form into the target ERP module via authoritative
     * ERP controllers (preserving Stage 7 StockLotLedger, Stage 8B FEC, Plafond, FY Closing,
     * MoroccanTaxService, BroadcastsModelChanges, Notifications, WebPush, and AuditLog).
     */
    public function save(Request $request): JsonResponse
    {
        try {
            $freshUser = $this->permissionGuard->assertAiAccess($request->user());
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse($e->getMessage(), [ImageExtractionPermissionGuard::PERM_AI_VIEW]);
        }

        $validated = $request->validate([
            'module' => 'required|string|max:64',
            'form_data' => 'required|array',
            'draft_uuid' => 'required|uuid|max:100',
            'ai_message_id' => 'nullable|integer|min:1',
            'attachment_uuids' => 'nullable|array|max:3',
            'attachment_uuids.*' => 'string|uuid',
        ]);

        $canonical = $this->permissionGuard->normalizeModuleKey((string) $validated['module']);
        if ($canonical === null) {
            return response()->json([
                'ok' => false,
                'message' => "Unsupported image extraction module '{$validated['module']}'.",
                'errors' => ['module' => ["Unsupported image extraction module '{$validated['module']}'."]],
            ], 422);
        }

        try {
            $attachmentUuids = array_values(array_unique(array_map(
                static fn ($u): string => strtolower(trim((string) $u)),
                $validated['attachment_uuids'] ?? []
            )));

            $result = $this->saveService->save(
                $freshUser,
                $canonical,
                $validated['form_data'],
                [
                    'draft_uuid' => strtolower(trim((string) $validated['draft_uuid'])),
                    'ai_message_id' => $validated['ai_message_id'] ?? null,
                    'attachment_uuids' => $attachmentUuids,
                ]
            );

            return response()->json($result, 201);
        } catch (AuthorizationException $e) {
            return $this->forbiddenResponse(
                $e->getMessage(),
                $this->permissionGuard->getCreatePermissionsForModule($canonical)
            );
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (HttpException $e) {
            $statusCode = $e->getStatusCode();
            $body = [
                'ok' => false,
                'message' => $e->getMessage() ?: 'Request could not be completed.',
            ];

            if ($statusCode === 409) {
                $body['duplicate'] = true;
                $conflictPayload = property_exists($e, 'actionPayload') ? $e->actionPayload : null;
                if (is_array($conflictPayload) && !empty($conflictPayload)) {
                    $body['action_payload'] = $conflictPayload;
                }
            }

            return response()->json($body, $statusCode);
        } catch (Throwable $e) {
            $safeErr = $this->toolLogger->sanitizeError($e->getMessage());
            Log::error('[AiImageExtractionController] Save failed: ' . $safeErr, [
                'user_id' => $freshUser->id,
                'module' => $canonical,
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Failed to save extracted record.',
            ], 500);
        }
    }

    /**
     * Resolve and validate a vision-capable model (explicit request or automatic loaded VLM selection).
     *
     * @return array{ok: true, model: string}|array{ok: false, response: JsonResponse}
     */
    private function resolveVisionModel(User $user, ?string $requestedModel): array
    {
        $cleanRequested = trim((string) ($requestedModel ?? ''));

        if ($cleanRequested !== '') {
            if ($this->lm->isEmbeddingModel($cleanRequested)) {
                return [
                    'ok' => false,
                    'response' => response()->json([
                        'ok' => false,
                        'message' => 'Embedding models cannot be used for image extraction.',
                    ], 422),
                ];
            }

            $resolved = $this->lm->resolveModelIdAlias($cleanRequested);
            if ($this->lm->isEmbeddingModel($resolved)) {
                return [
                    'ok' => false,
                    'response' => response()->json([
                        'ok' => false,
                        'message' => 'Embedding models cannot be used for image extraction.',
                    ], 422),
                ];
            }

            if (!$user->isModelAllowed($resolved) && !$user->isModelAllowed($cleanRequested)) {
                return [
                    'ok' => false,
                    'response' => $this->forbiddenResponse(
                        'You do not have permission to use the selected AI model.',
                        ['ai.select_model']
                    ),
                ];
            }

            $this->ensureModelLoadedIfNeeded($resolved);
            $caps = $this->lm->detectModelCapabilities($resolved);
            if (!empty($caps['supports_vision'])) {
                return ['ok' => true, 'model' => $resolved];
            }

            $visionModels = $this->collectAvailableVisionModels($user);

            return [
                'ok' => false,
                'response' => response()->json([
                    'ok' => false,
                    'vision_not_supported' => true,
                    'model' => $resolved,
                    'available_vision_models' => $visionModels,
                    'message' => !empty($visionModels)
                        ? "The selected model ({$resolved}) does not support image vision inputs. Switch to a vision-capable model (e.g. {$visionModels[0]['label']})."
                        : "The selected model ({$resolved}) does not support image vision inputs.",
                ], 422),
            ];
        }

        // Model omitted: prefer an already-loaded vision-capable model
        $catalog = [];
        try {
            $catalog = $this->lm->listLlmModels(false);
        } catch (Throwable) {
            $catalog = [];
        }

        // 1. Loaded vision model explicitly allowed for the user
        foreach ($catalog as $entry) {
            if (!is_array($entry) || empty($entry['is_loaded']) || empty($entry['supports_vision'])) {
                continue;
            }
            $mid = trim((string) ($entry['id'] ?? ''));
            if ($mid !== '' && !$this->lm->isEmbeddingModel($mid, $entry) && $user->isModelAllowed($mid)) {
                return ['ok' => true, 'model' => $mid];
            }
        }

        // 2. User's default model if it supports vision
        $defaultModel = $this->lm->resolveModelIdAlias($user->getDefaultAIModel());
        if ($defaultModel !== '' && !$this->lm->isEmbeddingModel($defaultModel)) {
            $defaultCaps = $this->lm->detectModelCapabilities($defaultModel);
            if (!empty($defaultCaps['supports_vision'])) {
                $this->ensureModelLoadedIfNeeded($defaultModel);

                return ['ok' => true, 'model' => $defaultModel];
            }
        }

        // 3. Any available vision model allowed for the user
        foreach ($catalog as $entry) {
            if (!is_array($entry) || empty($entry['supports_vision'])) {
                continue;
            }
            $mid = trim((string) ($entry['id'] ?? ''));
            if ($mid !== '' && !$this->lm->isEmbeddingModel($mid, $entry) && $user->isModelAllowed($mid)) {
                $this->ensureModelLoadedIfNeeded($mid);

                return ['ok' => true, 'model' => $mid];
            }
        }

        // 4. Fallback for operators without explicit model allowlists when a system vision model is already loaded
        $hasExplicitAllowlist = (!empty($user->allowed_ai_models) && is_array($user->allowed_ai_models))
            || ($user->role && !empty($user->role->allowed_ai_models) && is_array($user->role->allowed_ai_models));
        if (!$hasExplicitAllowlist) {
            foreach ($catalog as $entry) {
                if (!is_array($entry) || empty($entry['is_loaded']) || empty($entry['supports_vision'])) {
                    continue;
                }
                $mid = trim((string) ($entry['id'] ?? ''));
                if ($mid !== '' && !$this->lm->isEmbeddingModel($mid, $entry)) {
                    return ['ok' => true, 'model' => $mid];
                }
            }
        }

        $visionModels = $this->collectAvailableVisionModels($user);

        return [
            'ok' => false,
            'response' => response()->json([
                'ok' => false,
                'vision_not_supported' => true,
                'model' => $defaultModel,
                'available_vision_models' => $visionModels,
                'message' => !empty($visionModels)
                    ? "The default model ({$defaultModel}) does not support image vision inputs. Switch to a vision-capable model (e.g. {$visionModels[0]['label']})."
                    : "The selected model ({$defaultModel}) does not support image vision inputs.",
            ], 422),
        ];
    }

    /**
     * @return array<int, array{id: string, label: string}>
     */
    private function collectAvailableVisionModels(User $user): array
    {
        $visionModels = [];
        try {
            foreach ($this->lm->listLlmModels(false) as $entry) {
                if (!is_array($entry) || empty($entry['supports_vision'])) {
                    continue;
                }
                $mid = trim((string) ($entry['id'] ?? ''));
                if ($mid !== '' && !$this->lm->isEmbeddingModel($mid, $entry) && $user->isModelAllowed($mid)) {
                    $visionModels[] = [
                        'id' => $mid,
                        'label' => (string) ($entry['display_name'] ?? $entry['name'] ?? $mid),
                    ];
                }
            }
        } catch (Throwable) {
            $visionModels = [];
        }

        return $visionModels;
    }

    private function ensureModelLoadedIfNeeded(string $targetModel): void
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

        try {
            $this->lm->loadModel($targetModel);
            $this->lm->detectModelCapabilities($targetModel, true);
        } catch (Throwable $e) {
            Log::warning("[AiImageExtractionController] Auto-load failed for {$targetModel}: " . $e->getMessage());
        }
    }

    /**
     * @param array<int, string> $requiredPermissions
     */
    private function forbiddenResponse(string $message, array $requiredPermissions = []): JsonResponse
    {
        $payload = [
            'ok' => false,
            'permission_denied' => true,
            'message' => $message,
        ];

        if (!empty($requiredPermissions)) {
            $payload['required_permissions'] = array_values($requiredPermissions);
            if (count($requiredPermissions) === 1) {
                $payload['required_permission'] = $requiredPermissions[0];
            }
        }

        return response()->json($payload, 403);
    }
}
