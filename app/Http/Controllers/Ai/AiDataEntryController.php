<?php

namespace App\Http\Controllers\Ai;

use App\Events\ModelChanged;
use App\Http\Controllers\Controller;
use App\Models\AiDataEntryBatch;
use App\Models\User;
use App\Services\Ai\DataEntry\AiDataEntryExecutionService;
use App\Services\Ai\DataEntry\AiDataEntryProposalBuilder;
use App\Services\Ai\DataEntry\DataEntryTableRegistry;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\DataEntryMutationCatalog;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Stage 5A AI Data Entry Engine API controller.
 *
 * Exposes allowlisted table metadata, batch staging/preview, live chunk progress polling,
 * resumable continuation, and SoftDelete/before-snapshot batch compensation.
 */
class AiDataEntryController extends Controller
{
    public function __construct(
        private DataEntryTableRegistry $tableRegistry,
        private AiDataEntryProposalBuilder $proposalBuilder,
        private AiDataEntryExecutionService $executionService,
        private AiMutationPermissionGuard $guard,
        private AiMutationAuditService $auditService
    ) {}

    /**
     * List allowlisted data-entry tables and writable field metadata authorized for the user.
     */
    public function tables(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (!$this->guard->isKillSwitchEnabled()) {
            return response()->json([
                'ok' => false,
                'code' => 'kill_switch_blocked',
                'message' => 'AI mutations are disabled by the global kill switch.',
            ], 423);
        }

        if (!$this->guard->hasMutationPermission($user, 'ai.mutations.propose')) {
            return response()->json([
                'ok' => false,
                'code' => 'proposal_denied',
                'message' => 'Missing required explicit opt-in permission: ai.mutations.propose.',
            ], 403);
        }

        $operation = strtolower(trim((string) $request->input('operation_type', AiDataEntryBatch::OP_INSERT)));
        if ($this->tableRegistry->isProhibitedOperation($operation)) {
            $operation = AiDataEntryBatch::OP_INSERT;
        }

        $tables = $this->tableRegistry->listAuthorizedTables($user, $operation);

        return response()->json([
            'ok' => true,
            'tables' => $tables,
            'synthetic_allowed_in_current_env' => !(app()->environment('production') && !config('ai_mutations.data_entry.allow_synthetic_in_production', false)),
        ]);
    }

    /**
     * Validate and stage a new AI data-entry batch + proposal awaiting confirmation.
     */
    public function propose(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $input = $request->all();
            if ($request->hasFile('file')) {
                $input['uploaded_file'] = $request->file('file');
            }

            $proposal = $this->proposalBuilder->propose($user, $input, $request);
            $batch = $proposal->dataEntryBatch;
            $batchPayload = $batch ? $this->executionService->buildBatchStatusPayload($batch) : null;
            $proposalPayload = $proposal->toClientPayload(true);
            if ($batchPayload !== null) {
                $proposalPayload['data_entry_batch'] = $batchPayload;
            }

            try {
                $wirePayload = BroadcastPayloadHelper::compact('AiMutationProposal', $proposalPayload);
                broadcast(new ModelChanged(
                    'AiMutationProposal',
                    'created',
                    (int) $proposal->id,
                    $user->name,
                    $wirePayload,
                    $user->id,
                    'ai.mutations.propose',
                    ['App.Models.User.' . $user->id]
                ))->toOthers();
            } catch (Throwable $e) {
                Log::warning('[AiDataEntryController] Broadcast failed: ' . $e->getMessage());
            }

            return response()->json([
                'ok' => true,
                'status' => 201,
                'proposal' => $proposalPayload,
                'batch' => $batchPayload,
                'data_entry_batch' => $batchPayload,
            ], 201);
        } catch (HttpException $e) {
            $statusCode = $e->getStatusCode();
            $code = match ($statusCode) {
                423 => 'kill_switch_blocked',
                403 => 'proposal_denied',
                409 => 'proposal_conflict',
                default => 'proposal_blocked',
            };

            return response()->json([
                'ok' => false,
                'status' => $statusCode,
                'code' => $code,
                'message' => $e->getMessage(),
            ], $statusCode);
        } catch (ValidationException $e) {
            return response()->json([
                'ok' => false,
                'status' => 422,
                'code' => 'validation_failed',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'ok' => false,
                'status' => 422,
                'code' => 'invalid_proposal_input',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Fetch live batch & chunk progress status (accepts batch UUID or numeric ID).
     */
    public function show(Request $request, string $batch): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $record = $this->resolveBatch($user, $batch, true, 'view', $request);
        if (!$record) {
            return response()->json(['ok' => false, 'message' => 'Data entry batch not found.'], 404);
        }

        $batchPayload = $this->executionService->buildBatchStatusPayload($record);
        $proposal = $record->proposal;

        return response()->json([
            'ok' => true,
            'batch' => $batchPayload,
            'data_entry_batch' => $batchPayload,
            'proposal' => $proposal ? $this->executionService->attachBatchToProposalPayload($proposal, $record) : null,
        ]);
    }

    /**
     * Resume pending/failed chunks of a partial_completed or failed batch.
     */
    public function resume(Request $request, string $batch): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $record = $this->resolveBatch($user, $batch, false, 'resume', $request);
        if (!$record) {
            return response()->json(['ok' => false, 'message' => 'Data entry batch not found.'], 404);
        }

        $result = $this->executionService->resumeBatch($user, $record, $request, $request->boolean('async'));

        return response()->json($result, (int) ($result['status'] ?? 200));
    }

    /**
     * Compensate a completed or partial_completed batch via SoftDeletes + before-snapshot restoration.
     */
    public function rollback(Request $request, string $batch): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $record = $this->resolveBatch($user, $batch, false, 'rollback', $request);
        if (!$record) {
            return response()->json(['ok' => false, 'message' => 'Data entry batch not found.'], 404);
        }

        $result = $this->executionService->rollbackBatch($user, $record, $request);

        return response()->json($result, (int) ($result['status'] ?? 200));
    }

    private function resolveBatch(
        User $user,
        string $batchKey,
        bool $allowAuditViewer,
        string $operation,
        Request $request
    ): ?AiDataEntryBatch {
        $clean = trim($batchKey);
        if ($clean === '') {
            return null;
        }

        $query = AiDataEntryBatch::query();
        if (Str::isUuid($clean)) {
            $query->where('uuid', $clean);
        } elseif (ctype_digit($clean)) {
            $query->where('id', (int) $clean);
        } else {
            $query->where('uuid', $clean);
        }

        /** @var AiDataEntryBatch|null $batch */
        $batch = $query->first();
        if (!$batch) {
            return null;
        }

        if ((int) $batch->user_id === (int) $user->id) {
            return $batch;
        }

        if ($allowAuditViewer && $this->guard->canViewAllAuditLogs($user)) {
            return $batch;
        }

        $this->auditService->record('ownership_access_denied', $user, [
            'proposal_id' => $batch->proposal_id,
            'module_key' => DataEntryMutationCatalog::MODULE_KEY,
            'action_name' => 'data_entry.batch',
            'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
            'target_type' => $batch->target_table,
            'target_id' => $batch->uuid,
            'permission_granted' => false,
            'result_status' => 'denied',
            'error_message' => "Cross-user batch {$operation} attempt denied (masked as 404).",
            'request' => $request,
        ]);

        return null;
    }
}
