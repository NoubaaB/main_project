<?php

namespace App\Services\Ai\ImageExtraction;

use App\Http\Controllers\ChargeController;
use App\Http\Controllers\ClientInvoiceController;
use App\Http\Controllers\ClientPaymentController;
use App\Http\Controllers\FortnightActivityController;
use App\Http\Controllers\ProductionController;
use App\Http\Controllers\ShippingController;
use App\Http\Controllers\SupplierInvoiceController;
use App\Http\Controllers\SupplierPaymentController;
use App\Models\AiAttachment;
use App\Models\AiConversation;
use App\Models\AiImageExtractionSave;
use App\Models\AiMessage;
use App\Models\User;
use App\Models\WarehouseBalance;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Permission-checked save orchestrator for verified AI image extraction forms.
 *
 * Delegates every create operation directly to the authoritative ERP module controller
 * (`ChargeController`, `ShippingController`, `ProductionController`, `FortnightActivityController`,
 * `SupplierInvoiceController`, `ClientInvoiceController`, `SupplierPaymentController`,
 * `ClientPaymentController`) so ALL existing validation, Plafond, MoroccanTaxService,
 * Stage 7 StockLotLedger, Stage 8B FEC AutoPosting, FY Closing, paid-fortnight locks,
 * BroadcastsModelChanges, Notifications, WebPush, AuditLog, and cache invalidations fire identically.
 */
class ImageExtractionSaveService
{
    public function __construct(
        private ImageExtractionPermissionGuard $permissionGuard,
        private ImageExtractionSchemaRegistry $schemaRegistry
    ) {}

    /**
     * Save a user-verified extracted form into the target ERP module.
     *
     * @param array<string, mixed> $formData
     * @param array<string, mixed> $meta  Optional keys: draft_uuid, ai_message_id, attachment_uuids
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     * @throws ValidationException
     * @throws HttpException
     */
    public function save(User $user, string $module, array $formData, array $meta = []): array
    {
        $canonical = $this->permissionGuard->normalizeModuleKey($module);
        if ($canonical === null) {
            throw new InvalidArgumentException("Unsupported image extraction module '{$module}'.");
        }

        // Strict fresh-DB permission check (ZERO super_admin bypass)
        $freshUser = $this->permissionGuard->assertModuleCreatePermission($user, $canonical);
        $moduleMeta = $this->schemaRegistry->getModuleMeta($canonical);

        // Mandatory draft_uuid defense-in-depth (normalize to lowercase so SQLite/JSON checks are case-consistent)
        $rawDraftUuid = $meta['draft_uuid'] ?? null;
        $draftUuid = is_string($rawDraftUuid) ? strtolower(trim($rawDraftUuid)) : '';
        if ($draftUuid === '' || !Str::isUuid($draftUuid)) {
            throw ValidationException::withMessages([
                'draft_uuid' => ['A valid draft_uuid UUID is required to save an extracted form.'],
            ]);
        }

        $aiMessageId = null;
        if (array_key_exists('ai_message_id', $meta) && $meta['ai_message_id'] !== null && $meta['ai_message_id'] !== '') {
            if (!is_numeric($meta['ai_message_id']) || (int) $meta['ai_message_id'] <= 0) {
                throw ValidationException::withMessages([
                    'ai_message_id' => ['The referenced ai_message_id must be a positive integer.'],
                ]);
            }
            $aiMessageId = (int) $meta['ai_message_id'];
        }

        $attachmentUuids = [];
        if (isset($meta['attachment_uuids']) && is_array($meta['attachment_uuids'])) {
            foreach ($meta['attachment_uuids'] as $attUuid) {
                if (is_string($attUuid)) {
                    $cleanUuid = strtolower(trim($attUuid));
                    if ($cleanUuid !== '') {
                        $attachmentUuids[] = $cleanUuid;
                    }
                }
            }
            $attachmentUuids = array_values(array_unique($attachmentUuids));
        }

        try {
            $txResult = DB::transaction(function () use (
                $freshUser,
                $canonical,
                $moduleMeta,
                $formData,
                $draftUuid,
                $aiMessageId,
                $attachmentUuids
            ): array {
                $persistedMessage = null;
                $resolvedAiMessageId = $aiMessageId;

                // 1. Bind & lock AiMessage
                if ($resolvedAiMessageId !== null) {
                    /** @var AiMessage|null $lockedMsg */
                    $lockedMsg = AiMessage::withTrashed()->lockForUpdate()->find($resolvedAiMessageId);
                    if ($lockedMsg === null) {
                        throw ValidationException::withMessages([
                            'ai_message_id' => ['The referenced AI draft message was not found.'],
                        ]);
                    }

                    if ((int) $lockedMsg->user_id !== (int) $freshUser->id) {
                        throw new AuthorizationException('You do not have permission to save another user\'s AI extraction draft.');
                    }

                    if ($lockedMsg->conversation_id !== null) {
                        $convOwnerId = AiConversation::withTrashed()
                            ->whereKey($lockedMsg->conversation_id)
                            ->value('user_id');
                        if ($convOwnerId !== null && (int) $convOwnerId !== (int) $freshUser->id) {
                            throw new AuthorizationException('You do not have permission to save another user\'s AI extraction draft.');
                        }
                    }

                    if ($lockedMsg->trashed()) {
                        throw ValidationException::withMessages([
                            'ai_message_id' => ['The referenced AI draft message is no longer available.'],
                        ]);
                    }

                    $existingPayload = is_array($lockedMsg->action_payload) ? $lockedMsg->action_payload : null;
                    if (
                        is_array($existingPayload)
                        && ($existingPayload['kind'] ?? null) === 'image_extraction_draft'
                    ) {
                        if (($existingPayload['status'] ?? null) === 'saved') {
                            throw $this->makeConflictException(
                                'This extracted form draft has already been saved.',
                                $existingPayload
                            );
                        }

                        $msgDraftUuid = isset($existingPayload['draft_uuid']) && is_string($existingPayload['draft_uuid'])
                            ? strtolower(trim($existingPayload['draft_uuid']))
                            : '';
                        if ($msgDraftUuid !== '' && $msgDraftUuid !== $draftUuid) {
                            throw ValidationException::withMessages([
                                'draft_uuid' => ['The provided draft_uuid does not match the referenced AI extraction draft.'],
                            ]);
                        }
                    }

                    $persistedMessage = $lockedMsg;
                } else {
                    /** @var AiMessage|null $matchedMsg */
                    $matchedMsg = AiMessage::forUser($freshUser)
                        ->whereNotNull('action_payload')
                        ->where('action_payload->draft_uuid', $draftUuid)
                        ->lockForUpdate()
                        ->first();

                    if ($matchedMsg !== null) {
                        $persistedMessage = $matchedMsg;
                        $resolvedAiMessageId = (int) $matchedMsg->id;
                        $existingPayload = is_array($matchedMsg->action_payload) ? $matchedMsg->action_payload : null;

                        if (
                            is_array($existingPayload)
                            && ($existingPayload['kind'] ?? null) === 'image_extraction_draft'
                            && ($existingPayload['status'] ?? null) === 'saved'
                        ) {
                            throw $this->makeConflictException(
                                'This extracted form draft has already been saved.',
                                $existingPayload
                            );
                        }
                    }
                }

                // 2. Cross-user draft_uuid ownership check
                $foreignDraftExists = AiMessage::withTrashed()
                    ->where('user_id', '!=', $freshUser->id)
                    ->whereNotNull('action_payload')
                    ->where('action_payload->draft_uuid', $draftUuid)
                    ->exists();
                if ($foreignDraftExists) {
                    throw new AuthorizationException('You do not have permission to save another user\'s extraction draft.');
                }

                // 3. Cross-user attachment_uuids ownership check (do not 422 on missing/expired user-owned attachments)
                if (!empty($attachmentUuids)) {
                    $foundAttachments = AiAttachment::withTrashed()
                        ->whereIn('uuid', $attachmentUuids)
                        ->get(['uuid', 'user_id']);

                    foreach ($foundAttachments as $att) {
                        if ((int) $att->user_id !== (int) $freshUser->id) {
                            throw new AuthorizationException('You do not have permission to use another user\'s attachment.');
                        }
                    }
                }

                // 4. Atomic claim INSERT into ai_image_extraction_saves
                try {
                    $saveLedger = AiImageExtractionSave::create([
                        'user_id' => $freshUser->id,
                        'draft_uuid' => $draftUuid,
                        'ai_message_id' => $resolvedAiMessageId,
                        'module' => $canonical,
                        'status' => AiImageExtractionSave::STATUS_PROCESSING,
                    ]);
                } catch (QueryException $qe) {
                    if (!$this->isStrictUniqueConstraintViolation($qe)) {
                        throw $qe;
                    }

                    $collisions = AiImageExtractionSave::query()
                        ->where('draft_uuid', $draftUuid)
                        ->when($resolvedAiMessageId !== null, fn ($q) => $q->orWhere('ai_message_id', $resolvedAiMessageId))
                        ->lockForUpdate()
                        ->get();

                    if ($collisions->isEmpty()) {
                        throw $qe;
                    }

                    foreach ($collisions as $row) {
                        if ((int) $row->user_id !== (int) $freshUser->id) {
                            throw new AuthorizationException('You do not have permission to save another user\'s extraction draft.');
                        }
                    }

                    /** @var AiImageExtractionSave|null $savedRow */
                    $savedRow = $collisions->firstWhere('status', AiImageExtractionSave::STATUS_SAVED);
                    if ($savedRow !== null) {
                        $conflictPayload = is_array($savedRow->action_payload) && !empty($savedRow->action_payload)
                            ? $savedRow->action_payload
                            : null;
                        $reconcileMsgId = $persistedMessage !== null
                            ? (int) $persistedMessage->id
                            : ($savedRow->ai_message_id !== null ? (int) $savedRow->ai_message_id : null);

                        throw $this->makeConflictException(
                            'This extracted form draft has already been saved.',
                            $conflictPayload,
                            $reconcileMsgId
                        );
                    }

                    throw $this->makeConflictException(
                        'This extracted form draft is currently being saved.',
                        null
                    );
                }

                // 5. Execute authoritative ERP controller store() inside the outer transaction
                $previousUser = Auth::user();
                $switchedAuth = ($previousUser === null || (int) $previousUser->getKey() !== (int) $freshUser->getKey());
                if ($switchedAuth) {
                    Auth::setUser($freshUser);
                }

                try {
                    $savedRecords = match ($canonical) {
                        ImageExtractionPermissionGuard::MODULE_CHARGES => $this->saveCharge($freshUser, $formData),
                        ImageExtractionPermissionGuard::MODULE_SHIPPINGS => $this->saveShipping($freshUser, $formData),
                        ImageExtractionPermissionGuard::MODULE_PRODUCTION => $this->saveProduction($freshUser, $formData),
                        ImageExtractionPermissionGuard::MODULE_FORTNIGHT => $this->saveFortnightBatch($freshUser, $formData),
                        ImageExtractionPermissionGuard::MODULE_SUPPLIER_INVOICES => $this->saveSupplierInvoice($freshUser, $formData),
                        ImageExtractionPermissionGuard::MODULE_CLIENT_INVOICES => $this->saveClientInvoice($freshUser, $formData),
                        ImageExtractionPermissionGuard::MODULE_SUPPLIER_PAYMENTS => $this->saveSupplierPayment($freshUser, $formData),
                        ImageExtractionPermissionGuard::MODULE_CLIENT_PAYMENTS => $this->saveClientPayment($freshUser, $formData),
                    };
                } finally {
                    if ($switchedAuth) {
                        if ($previousUser !== null) {
                            Auth::setUser($previousUser);
                        } elseif (method_exists(Auth::guard(), 'forgetUser')) {
                            Auth::guard()->forgetUser();
                        }
                    }
                }

                $savedAtCarbon = now();
                $savedAt = $savedAtCarbon->toIso8601String();
                $compactSavedRecords = array_map(
                    static fn (array $r): array => [
                        'id' => (int) $r['id'],
                        'label' => (string) $r['label'],
                        'summary' => (string) $r['summary'],
                    ],
                    $savedRecords
                );
                $primaryRecordId = isset($savedRecords[0]['id']) ? (int) $savedRecords[0]['id'] : null;

                if ($persistedMessage !== null) {
                    $basePayload = is_array($persistedMessage->action_payload) ? $persistedMessage->action_payload : [];
                    $updatedActionPayload = array_merge($basePayload, [
                        'kind' => 'image_extraction_draft',
                        'draft_uuid' => $draftUuid,
                        'status' => 'saved',
                        'module' => $canonical,
                        'model' => $moduleMeta['model'],
                        'accent_color' => $moduleMeta['accent_color'],
                        'hero_gradient' => $moduleMeta['hero_gradient'],
                        'icon' => $moduleMeta['icon'],
                        'route_name' => $moduleMeta['route_name'],
                        'form_data' => $formData,
                        'saved_records' => $compactSavedRecords,
                        'saved_at' => $savedAt,
                        'saved_by' => $freshUser->name,
                    ]);
                } else {
                    $updatedActionPayload = [
                        'kind' => 'image_extraction_draft',
                        'draft_uuid' => $draftUuid,
                        'status' => 'saved',
                        'module' => $canonical,
                        'model' => $moduleMeta['model'],
                        'accent_color' => $moduleMeta['accent_color'],
                        'hero_gradient' => $moduleMeta['hero_gradient'],
                        'icon' => $moduleMeta['icon'],
                        'route_name' => $moduleMeta['route_name'],
                        'attachment_uuids' => $attachmentUuids,
                        'form_data' => $formData,
                        'saved_records' => $compactSavedRecords,
                        'saved_at' => $savedAt,
                        'saved_by' => $freshUser->name,
                    ];
                }

                // 6. Finalize ledger & AiMessage atomically inside the SAME outer transaction
                $saveLedger->update([
                    'status' => AiImageExtractionSave::STATUS_SAVED,
                    'primary_record_id' => $primaryRecordId,
                    'saved_records' => $compactSavedRecords,
                    'action_payload' => $updatedActionPayload,
                    'saved_at' => $savedAtCarbon,
                ]);

                if ($persistedMessage !== null) {
                    $persistedMessage->action_payload = $updatedActionPayload;
                    $persistedMessage->save();
                }

                return [
                    'saved_records' => $savedRecords,
                    'primary_record_id' => $primaryRecordId,
                    'action_payload' => $updatedActionPayload,
                ];
            });
        } catch (HttpException $e) {
            // Reconcile AiMessage AFTER the rolled-back DB::transaction() if a committed ledger row exists
            if ($e->getStatusCode() === 409) {
                $reconcileId = property_exists($e, 'reconcileMessageId') ? $e->reconcileMessageId : null;
                $conflictPayload = property_exists($e, 'actionPayload') ? $e->actionPayload : null;
                if ($reconcileId !== null && is_array($conflictPayload) && !empty($conflictPayload)) {
                    try {
                        $msgToReconcile = AiMessage::forUser($freshUser)->find($reconcileId);
                        if ($msgToReconcile !== null) {
                            $curPayload = is_array($msgToReconcile->action_payload) ? $msgToReconcile->action_payload : [];
                            if (($curPayload['status'] ?? null) !== 'saved') {
                                $msgToReconcile->action_payload = array_merge($curPayload, $conflictPayload, ['status' => 'saved']);
                                $msgToReconcile->save();
                            }
                        }
                    } catch (Throwable) {
                        // Non-fatal: committed ledger already prevents duplicate saves
                    }
                }
            }

            throw $e;
        }

        $savedRecords = $txResult['saved_records'];
        $createdCount = count($savedRecords);
        $primaryRecordId = $txResult['primary_record_id'];
        $updatedActionPayload = $txResult['action_payload'];
        $snackbar = $this->buildSnackbarPayload($moduleMeta, $freshUser, $savedRecords);

        return [
            'ok' => true,
            'module' => $canonical,
            'model' => $moduleMeta['model'],
            'accent_color' => $moduleMeta['accent_color'],
            'route_name' => $moduleMeta['route_name'],
            'created_count' => $createdCount,
            'saved_records' => $savedRecords,
            'primary_record_id' => $primaryRecordId,
            'action_payload' => $updatedActionPayload,
            'snackbar' => $snackbar,
        ];
    }

    /**
     * @param array<string, mixed> $formData
     * @return array<int, array<string, mixed>>
     */
    private function saveCharge(User $user, array $formData): array
    {
        $details = $this->sanitizeDetails($formData['details'] ?? [], 'detail_charge_category_id', true);

        $payload = $this->filterNullOptional([
            'date' => $this->strOrNull($formData['date'] ?? null),
            'charge_category_id' => $this->intOrNull($formData['charge_category_id'] ?? null),
            'supplier_id' => $this->intOrNull($formData['supplier_id'] ?? null),
            'fishery_id' => $this->intOrNull($formData['fishery_id'] ?? null),
            'ship_id' => $this->intOrNull($formData['ship_id'] ?? null),
            'origin_id' => $this->intOrNull($formData['origin_id'] ?? null),
            'description' => $this->strOrNull($formData['description'] ?? null),
            'tva_rate' => $this->numOrNull($formData['tva_rate'] ?? null),
            'truck_ids' => $this->intArrayOrNull($formData['truck_ids'] ?? null),
            'reception_tracking_number' => $this->stringArrayOrNull($formData['reception_tracking_number'] ?? null),
            'tracking_onp_numbers' => $this->stringArrayOrNull($formData['tracking_onp_numbers'] ?? null),
            'details' => $details,
        ], ['date', 'charge_category_id', 'details']);

        $json = $this->dispatchControllerStore(ChargeController::class, '/api/charge', $payload, $user);
        $record = is_array($json['charge'] ?? null) ? $json['charge'] : [];
        $id = (int) ($record['id'] ?? 0);
        $tracking = $this->formatTrackingLabel($record['reception_tracking_number'] ?? null);
        $total = round((float) ($record['total_ttc'] ?? $record['total_price'] ?? 0), 2);
        $weight = round((float) ($record['total_weight'] ?? 0), 2);

        return [[
            'id' => $id,
            'label' => $tracking !== '' ? "Charge #{$id} ({$tracking})" : "Charge #{$id}",
            'summary' => trim("{$weight} kg • {$total} MAD"),
            'record_data' => $record,
        ]];
    }

    /**
     * @param array<string, mixed> $formData
     * @return array<int, array<string, mixed>>
     */
    private function saveShipping(User $user, array $formData): array
    {
        $details = $this->sanitizeDetails($formData['details'] ?? [], 'detail_shipping_category_id', false);

        $payload = $this->filterNullOptional([
            'date' => $this->strOrNull($formData['date'] ?? null),
            'shipping_category_id' => $this->intOrNull($formData['shipping_category_id'] ?? null),
            'client_id' => $this->intOrNull($formData['client_id'] ?? null),
            'direction' => $this->strOrNull($formData['direction'] ?? null),
            'fishery_id' => $this->intOrNull($formData['fishery_id'] ?? null),
            'ship_id' => $this->intOrNull($formData['ship_id'] ?? null),
            'origin_id' => $this->intOrNull($formData['origin_id'] ?? null),
            'description' => $this->strOrNull($formData['description'] ?? null),
            'tva_rate' => $this->numOrNull($formData['tva_rate'] ?? null),
            'truck_ids' => $this->intArrayOrNull($formData['truck_ids'] ?? null),
            'shipping_tracking_number' => $this->stringArrayOrNull($formData['shipping_tracking_number'] ?? null),
            'tracking_onp_numbers' => $this->stringArrayOrNull($formData['tracking_onp_numbers'] ?? null),
            'details' => $details,
        ], ['date', 'shipping_category_id', 'details']);

        $json = $this->dispatchControllerStore(ShippingController::class, '/api/shipping', $payload, $user);
        $record = is_array($json['shipping'] ?? null) ? $json['shipping'] : [];
        $id = (int) ($record['id'] ?? 0);
        $tracking = $this->formatTrackingLabel($record['shipping_tracking_number'] ?? null);
        $total = round((float) ($record['total_ttc'] ?? $record['total_price'] ?? 0), 2);
        $weight = round((float) ($record['total_weight'] ?? 0), 2);

        return [[
            'id' => $id,
            'label' => $tracking !== '' ? "Shipping #{$id} ({$tracking})" : "Shipping #{$id}",
            'summary' => trim("{$weight} kg • {$total} MAD"),
            'record_data' => $record,
        ]];
    }

    /**
     * @param array<string, mixed> $formData
     * @return array<int, array<string, mixed>>
     */
    private function saveProduction(User $user, array $formData): array
    {
        $details = $this->sanitizeDetails($formData['details'] ?? [], 'detail_production_category_id', false);
        $packageDetails = $this->sanitizePackageDetails($formData['package_details'] ?? []);

        $payload = $this->filterNullOptional([
            'date' => $this->strOrNull($formData['date'] ?? null),
            'production_category_id' => $this->intOrNull($formData['production_category_id'] ?? null),
            'production_type' => $this->strOrNull($formData['production_type'] ?? null),
            'charge_id' => $this->intOrNull($formData['charge_id'] ?? null),
            'supplier_id' => $this->intOrNull($formData['supplier_id'] ?? null),
            'client_id' => $this->intOrNull($formData['client_id'] ?? null),
            'fishery_id' => $this->intOrNull($formData['fishery_id'] ?? null),
            'ship_id' => $this->intOrNull($formData['ship_id'] ?? null),
            'origin_id' => $this->intOrNull($formData['origin_id'] ?? null),
            'reception_tracking_number' => $this->stringArrayOrNull($formData['reception_tracking_number'] ?? null),
            'production_tracking_number' => $this->stringArrayOrNull($formData['production_tracking_number'] ?? null),
            'tracking_onp_numbers' => $this->stringArrayOrNull($formData['tracking_onp_numbers'] ?? null),
            'details' => $details,
            'package_details' => !empty($packageDetails) ? $packageDetails : null,
        ], ['date', 'production_category_id', 'details']);

        $json = $this->dispatchControllerStore(ProductionController::class, '/api/productions', $payload, $user);
        $record = is_array($json['production'] ?? null) ? $json['production'] : [];
        $id = (int) ($record['id'] ?? 0);
        $tracking = $this->formatTrackingLabel($record['production_tracking_number'] ?? null);
        $weight = round((float) ($record['total_weight'] ?? 0), 2);
        $total = round((float) ($record['total_price'] ?? 0), 2);

        return [[
            'id' => $id,
            'label' => $tracking !== '' ? "Production #{$id} ({$tracking})" : "Production #{$id}",
            'summary' => trim("{$weight} kg • {$total} MAD"),
            'record_data' => $record,
        ]];
    }

    /**
     * Save 1..N FortnightActivity rows atomically via FortnightActivityController::store.
     * Any validation or paid-fortnight failure rolls back the whole batch with row-indexed errors.
     *
     * @param array<string, mixed> $formData
     * @return array<int, array<string, mixed>>
     */
    private function saveFortnightBatch(User $user, array $formData): array
    {
        $rows = [];
        if (isset($formData['rows']) && is_array($formData['rows'])) {
            $rows = array_values($formData['rows']);
        } elseif (isset($formData['workforce_id']) || isset($formData['date'])) {
            $rows = [$formData];
        }

        if (empty($rows)) {
            throw ValidationException::withMessages([
                'rows' => ['At least one fortnight activity row is required.'],
            ]);
        }

        return DB::transaction(function () use ($rows, $user): array {
            $saved = [];

            foreach ($rows as $idx => $row) {
                if (!is_array($row)) {
                    throw ValidationException::withMessages([
                        "rows.{$idx}" => ['Invalid row payload.'],
                    ]);
                }

                $assignmentType = strtolower(trim((string) ($row['assignment_type'] ?? '')));
                $sectionId = $this->intOrNull($row['section_id'] ?? null);
                $corporalId = $this->intOrNull($row['corporal_id'] ?? null);

                // Enforce XOR based on explicit assignment_type if both happened to be populated in UI
                if ($assignmentType === 'section') {
                    $corporalId = null;
                } elseif ($assignmentType === 'corporal') {
                    $sectionId = null;
                }

                $payload = [
                    'workforce_id' => $this->intOrNull($row['workforce_id'] ?? null),
                    'date' => $this->strOrNull($row['date'] ?? null),
                    'fortnight_period' => $this->strOrNull($row['fortnight_period'] ?? null),
                    'section_id' => $sectionId,
                    'corporal_id' => $corporalId,
                    'price' => $this->numOrNull($row['price'] ?? null),
                    'is_fixed_price' => (bool) ($row['is_fixed_price'] ?? false),
                ];

                try {
                    $json = $this->dispatchControllerStore(FortnightActivityController::class, '/api/fortnight-activities', $payload, $user);
                } catch (ValidationException $ve) {
                    $prefixed = [];
                    foreach ($ve->errors() as $field => $msgs) {
                        $prefixed["rows.{$idx}.{$field}"] = $msgs;
                    }
                    throw ValidationException::withMessages($prefixed);
                }

                $act = is_array($json['activity'] ?? null) ? $json['activity'] : [];
                $id = (int) ($act['id'] ?? 0);
                $wfName = $act['workforce']['full_name'] ?? ('Workforce #' . ($act['workforce_id'] ?? '?'));
                $assignName = $act['section']['name'] ?? ($act['corporal']['full_name'] ?? '');
                $price = round((float) ($act['price'] ?? 0), 2);
                $actDate = is_string($act['date'] ?? null) ? substr($act['date'], 0, 10) : ($payload['date'] ?? '');

                $saved[] = [
                    'id' => $id,
                    'label' => "{$wfName} ({$actDate})",
                    'summary' => trim(($assignName !== '' ? "{$assignName} • " : '') . "{$price} MAD"),
                    'record_data' => $act,
                ];
            }

            return $saved;
        });
    }

    /**
     * @param array<string, mixed> $formData
     * @return array<int, array<string, mixed>>
     */
    private function saveSupplierInvoice(User $user, array $formData): array
    {
        $spareItems = $this->sanitizeInvoiceItems($formData['spare_part_items'] ?? []);

        $payload = $this->filterNullOptional([
            'date' => $this->strOrNull($formData['date'] ?? null),
            'supplier_id' => $this->intOrNull($formData['supplier_id'] ?? null),
            'type_invoice' => $this->strOrNull($formData['type_invoice'] ?? null) ?? 'local',
            'tracking_numbers' => $this->stringArrayOrNull($formData['tracking_numbers'] ?? null) ?? [],
            'tax_percentage' => $this->numOrNull($formData['tax_percentage'] ?? $formData['tva_rate'] ?? null),
            'due_date' => $this->strOrNull($formData['due_date'] ?? null),
            'payment_delay_days' => $this->intOrNull($formData['payment_delay_days'] ?? null),
            'charge_ids' => $this->intArrayOrNull($formData['charge_ids'] ?? null) ?? [],
            'production_ids' => $this->intArrayOrNull($formData['production_ids'] ?? null) ?? [],
            'spare_part_movement_ids' => $this->intArrayOrNull($formData['spare_part_movement_ids'] ?? null) ?? [],
            'spare_part_items' => $spareItems,
            'record_stock_movement' => (bool) ($formData['record_stock_movement'] ?? false),
        ], ['date', 'supplier_id', 'tracking_numbers', 'type_invoice']);

        $json = $this->dispatchControllerStore(SupplierInvoiceController::class, '/api/supplier_invoice', $payload, $user);
        $record = is_array($json['supplier_invoice'] ?? null) ? $json['supplier_invoice'] : [];
        $id = (int) ($record['id'] ?? 0);
        $tracking = $this->formatTrackingLabel($record['tracking_numbers'] ?? null);
        $total = round((float) ($record['total_ttc'] ?? $record['total_price'] ?? 0), 2);
        $supName = $record['supplier']['name'] ?? '';

        return [[
            'id' => $id,
            'label' => $tracking !== '' ? "Supplier Invoice {$tracking}" : "Supplier Invoice #{$id}",
            'summary' => trim(($supName !== '' ? "{$supName} • " : '') . "{$total} MAD"),
            'record_data' => $record,
        ]];
    }

    /**
     * @param array<string, mixed> $formData
     * @return array<int, array<string, mixed>>
     */
    private function saveClientInvoice(User $user, array $formData): array
    {
        $spareItems = $this->sanitizeInvoiceItems($formData['spare_part_items'] ?? []);

        $typeInvoice = $this->strOrNull($formData['type_invoice'] ?? null) ?? 'local';
        if ($typeInvoice === 'export' && !Schema::hasColumn('client_invoices', 'incoterm')) {
            // Safe fallback while still honoring explicit tax_percentage (0% for export)
            if (!isset($formData['tax_percentage']) && !isset($formData['tva_rate'])) {
                $formData['tax_percentage'] = 0.0;
            }
        }

        $payload = $this->filterNullOptional([
            'date' => $this->strOrNull($formData['date'] ?? null),
            'client_id' => $this->intOrNull($formData['client_id'] ?? null),
            'type_invoice' => $typeInvoice,
            'tracking_numbers' => $this->stringArrayOrNull($formData['tracking_numbers'] ?? null) ?? [],
            'tax_percentage' => $this->numOrNull($formData['tax_percentage'] ?? $formData['tva_rate'] ?? null),
            'due_date' => $this->strOrNull($formData['due_date'] ?? null),
            'payment_delay_days' => $this->intOrNull($formData['payment_delay_days'] ?? null),
            'shipping_ids' => $this->intArrayOrNull($formData['shipping_ids'] ?? null) ?? [],
            'production_ids' => $this->intArrayOrNull($formData['production_ids'] ?? null) ?? [],
            'spare_part_movement_ids' => $this->intArrayOrNull($formData['spare_part_movement_ids'] ?? null) ?? [],
            'spare_part_items' => $spareItems,
            'record_stock_movement' => (bool) ($formData['record_stock_movement'] ?? false),
        ], ['date', 'client_id', 'tracking_numbers', 'type_invoice']);

        $json = $this->dispatchControllerStore(ClientInvoiceController::class, '/api/client_invoice', $payload, $user);
        $record = is_array($json['client_invoice'] ?? null) ? $json['client_invoice'] : [];
        $id = (int) ($record['id'] ?? 0);
        $tracking = $this->formatTrackingLabel($record['tracking_numbers'] ?? null);
        $total = round((float) ($record['total_ttc'] ?? $record['total_price'] ?? 0), 2);
        $cliName = $record['client']['name'] ?? '';

        return [[
            'id' => $id,
            'label' => $tracking !== '' ? "Client Invoice {$tracking}" : "Client Invoice #{$id}",
            'summary' => trim(($cliName !== '' ? "{$cliName} • " : '') . "{$total} MAD"),
            'record_data' => $record,
        ]];
    }

    /**
     * @param array<string, mixed> $formData
     * @return array<int, array<string, mixed>>
     */
    private function saveSupplierPayment(User $user, array $formData): array
    {
        $payload = $this->filterNullOptional([
            'date' => $this->strOrNull($formData['date'] ?? null),
            'supplier_id' => $this->intOrNull($formData['supplier_id'] ?? null),
            'supplier_invoice_id' => $this->intOrNull($formData['supplier_invoice_id'] ?? null),
            'payment_type' => $this->strOrNull($formData['payment_type'] ?? null),
            'amount' => $this->numOrNull($formData['amount'] ?? null),
            'reference' => $this->strOrNull($formData['reference'] ?? null),
            'bank_name' => $this->strOrNull($formData['bank_name'] ?? null),
            'due_date' => $this->strOrNull($formData['due_date'] ?? null),
            'notes' => $this->strOrNull($formData['notes'] ?? null),
        ], ['date', 'supplier_id', 'payment_type', 'amount']);

        $json = $this->dispatchControllerStore(SupplierPaymentController::class, '/api/supplier_payments', $payload, $user);
        $record = is_array($json['payment'] ?? null) ? $json['payment'] : [];
        $id = (int) ($record['id'] ?? 0);
        $amount = round((float) ($record['amount'] ?? 0), 2);
        $supName = $record['supplier']['name'] ?? '';
        $ref = $record['reference'] ?? '';

        return [[
            'id' => $id,
            'label' => $ref !== '' ? "Supplier Payment #{$id} ({$ref})" : "Supplier Payment #{$id}",
            'summary' => trim(($supName !== '' ? "{$supName} • " : '') . "{$amount} MAD"),
            'record_data' => $record,
        ]];
    }

    /**
     * @param array<string, mixed> $formData
     * @return array<int, array<string, mixed>>
     */
    private function saveClientPayment(User $user, array $formData): array
    {
        $payload = $this->filterNullOptional([
            'date' => $this->strOrNull($formData['date'] ?? null),
            'client_id' => $this->intOrNull($formData['client_id'] ?? null),
            'client_invoice_id' => $this->intOrNull($formData['client_invoice_id'] ?? null),
            'payment_type' => $this->strOrNull($formData['payment_type'] ?? null),
            'amount' => $this->numOrNull($formData['amount'] ?? null),
            'reference' => $this->strOrNull($formData['reference'] ?? null),
            'bank_name' => $this->strOrNull($formData['bank_name'] ?? null),
            'due_date' => $this->strOrNull($formData['due_date'] ?? null),
            'notes' => $this->strOrNull($formData['notes'] ?? null),
        ], ['date', 'client_id', 'payment_type', 'amount']);

        $json = $this->dispatchControllerStore(ClientPaymentController::class, '/api/client_payments', $payload, $user);
        $record = is_array($json['payment'] ?? null) ? $json['payment'] : [];
        $id = (int) ($record['id'] ?? 0);
        $amount = round((float) ($record['amount'] ?? 0), 2);
        $cliName = $record['client']['name'] ?? '';
        $ref = $record['reference'] ?? '';

        return [[
            'id' => $id,
            'label' => $ref !== '' ? "Client Payment #{$id} ({$ref})" : "Client Payment #{$id}",
            'summary' => trim(($cliName !== '' ? "{$cliName} • " : '') . "{$amount} MAD"),
            'record_data' => $record,
        ]];
    }

    /**
     * Dispatch an internal authenticated JSON request directly to an ERP controller's `store()` action.
     *
     * @param class-string $controllerClass
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function dispatchControllerStore(string $controllerClass, string $uri, array $payload, User $user): array
    {
        $subRequest = Request::create($uri, 'POST', $payload);
        $subRequest->headers->set('Accept', 'application/json');
        $subRequest->setUserResolver(static fn (): User => $user);

        // Preserve Reverb/Pusher X-Socket-Id header so broadcast(...)->toOthers() excludes current user
        try {
            $ambient = request();
            if ($ambient instanceof Request && $ambient->headers->has('X-Socket-Id')) {
                $subRequest->headers->set('X-Socket-Id', (string) $ambient->headers->get('X-Socket-Id'));
            }
        } catch (Throwable) {
            // Ignore in non-HTTP/CLI contexts
        }

        $controller = app($controllerClass);
        $response = $controller->store($subRequest);

        if (!$response instanceof JsonResponse) {
            return [];
        }

        $status = $response->getStatusCode();
        $decoded = $response->getData(true);
        $decoded = is_array($decoded) ? $decoded : [];

        if ($status >= 400) {
            $message = (string) ($decoded['message'] ?? 'Failed to save record.');
            if ($status === 422) {
                $errors = is_array($decoded['errors'] ?? null) && !empty($decoded['errors'])
                    ? $decoded['errors']
                    : ['form_data' => [$message]];
                throw ValidationException::withMessages($errors);
            }

            throw new HttpException($status, $message);
        }

        return $decoded;
    }

    /**
     * Sanitize detail rows for Charges, Shippings, and Production.
     *
     * @param mixed $rawDetails
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeDetails(mixed $rawDetails, string $categoryKey, bool $includeWeightInvoice): array
    {
        if (!is_array($rawDetails)) {
            return [];
        }

        $clean = [];
        foreach ($rawDetails as $row) {
            if (!is_array($row)) {
                continue;
            }

            $stockableType = $this->strOrNull($row['stockable_type'] ?? null);
            $stockableId = $this->intOrNull($row['stockable_id'] ?? null);
            if ($stockableType !== null && $stockableId !== null) {
                $stockableType = WarehouseBalance::normalizeStockableType($stockableType);
            } else {
                $stockableType = null;
                $stockableId = null;
            }

            $weight = $this->numOrNull($row['weight'] ?? null);
            $nbrBox = $this->numOrNull($row['nbr_box'] ?? null);
            $unitPrice = $this->numOrNull($row['unit_price'] ?? null);
            $totalPrice = $this->numOrNull($row['total_price'] ?? null);

            if (($totalPrice === null || $totalPrice == 0.0) && $unitPrice !== null && $unitPrice > 0) {
                if ($weight !== null && $weight > 0) {
                    $totalPrice = round($weight * $unitPrice, 2);
                } elseif ($nbrBox !== null && $nbrBox > 0) {
                    $totalPrice = round($nbrBox * $unitPrice, 2);
                }
            }

            $item = [
                $categoryKey => $this->intOrNull($row[$categoryKey] ?? null),
                'article_description' => $this->strOrNull($row['article_description'] ?? null),
                'stockable_type' => $stockableType,
                'stockable_id' => $stockableId,
                'package_type_id' => $this->intOrNull($row['package_type_id'] ?? null),
                'nbr_box' => $nbrBox,
                'weight' => $weight,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
                'warehouse_id' => $this->intOrNull($row['warehouse_id'] ?? null),
                'warehouse_operation' => $this->strOrNull($row['warehouse_operation'] ?? null),
                'selected_balance_id' => $this->intOrNull($row['selected_balance_id'] ?? null),
                'entry_bon' => $this->strOrNull($row['entry_bon'] ?? null),
                'truck_id' => $this->intOrNull($row['truck_id'] ?? null),
            ];

            if ($includeWeightInvoice) {
                $item['weight_invoice'] = $this->numOrNull($row['weight_invoice'] ?? null) ?? $weight;
                $item['supplier_id'] = $this->intOrNull($row['supplier_id'] ?? null);
            }

            $clean[] = $item;
        }

        return $clean;
    }

    /**
     * Sanitize optional manual `package_details` rows on Production submissions.
     *
     * @param mixed $rawPackages
     * @return array<int, array<string, mixed>>
     */
    private function sanitizePackageDetails(mixed $rawPackages): array
    {
        if (!is_array($rawPackages)) {
            return [];
        }

        $clean = [];
        foreach ($rawPackages as $row) {
            if (!is_array($row)) {
                continue;
            }
            $packageTypeId = $this->intOrNull($row['package_type_id'] ?? null);
            $nbrBox = $this->numOrNull($row['nbr_box'] ?? null);
            if ($packageTypeId === null || $nbrBox === null || $nbrBox <= 0) {
                continue;
            }

            $rawMult = $row['multiplier'] ?? null;
            $multiplier = ($rawMult !== null && $rawMult !== '' && is_numeric($rawMult) && (float) $rawMult > 0)
                ? round((float) $rawMult, 4)
                : 1.0;

            $clean[] = [
                'package_type_id' => $packageTypeId,
                'nbr_box' => $nbrBox,
                'multiplier' => $multiplier,
                'warehouse_id' => $this->intOrNull($row['warehouse_id'] ?? null),
                'notes' => $this->strOrNull($row['notes'] ?? null),
            ];
        }

        return $clean;
    }

    /**
     * Sanitize optional standalone `spare_part_items` on Supplier/Client invoices.
     *
     * @param mixed $rawItems
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeInvoiceItems(mixed $rawItems): array
    {
        if (!is_array($rawItems)) {
            return [];
        }

        $clean = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $sparePartId = $this->intOrNull($item['spare_part_id'] ?? null);
            $movementId = $this->intOrNull($item['spare_part_movement_id'] ?? null);
            $designation = $this->strOrNull($item['designation'] ?? null);

            if ($sparePartId === null && $movementId === null && $designation === null) {
                continue;
            }

            $entry = [
                'designation' => $designation,
                'quantity' => $this->numOrNull($item['quantity'] ?? null) ?? 1.0,
                'unit_price' => $this->numOrNull($item['unit_price'] ?? null) ?? 0.0,
                'unit' => $this->strOrNull($item['unit'] ?? null) ?? 'pcs',
                'notes' => $this->strOrNull($item['notes'] ?? null),
            ];

            if ($sparePartId !== null) {
                $entry['spare_part_id'] = $sparePartId;
            }
            if ($movementId !== null) {
                $entry['spare_part_movement_id'] = $movementId;
            }
            if (!empty($item['date'])) {
                $entry['date'] = $this->strOrNull($item['date']);
            }
            if (!empty($item['reference'])) {
                $entry['reference'] = $this->strOrNull($item['reference']);
            }

            $clean[] = $entry;
        }

        return $clean;
    }

    /**
     * Build Rule 5 Summary Snackbar payload styled with exact CLAUDE.md module color.
     *
     * @param array<string, mixed> $moduleMeta
     * @param array<int, array<string, mixed>> $savedRecords
     * @return array<string, mixed>
     */
    private function buildSnackbarPayload(array $moduleMeta, User $actor, array $savedRecords): array
    {
        $count = count($savedRecords);
        $first = $savedRecords[0] ?? null;

        $details = [];
        foreach (array_slice($savedRecords, 0, 4) as $rec) {
            $details[] = [
                'label' => (string) ($rec['label'] ?? $moduleMeta['model']),
                'value' => (string) ($rec['summary'] ?? ''),
                'icon' => $moduleMeta['icon'],
            ];
        }
        if ($count > 4) {
            $details[] = [
                'label' => 'Additional records',
                'value' => '+' . ($count - 4) . ' more',
                'icon' => 'mdi-dots-horizontal',
            ];
        }

        return [
            'title' => "{$moduleMeta['label']} Saved",
            'subtitle' => $count === 1 && $first !== null
                ? (string) $first['label']
                : "{$count} {$moduleMeta['label']} records saved",
            'icon' => $moduleMeta['icon'],
            'color' => $moduleMeta['accent_color'],
            'actor_name' => $actor->name,
            'details' => $details,
        ];
    }

    private function isStrictUniqueConstraintViolation(QueryException $e): bool
    {
        $errorInfo = is_array($e->errorInfo) ? $e->errorInfo : [];
        $sqlState = (string) ($errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($errorInfo[1] ?? 0);
        $message = $e->getMessage();

        if ($sqlState === '23505') {
            return true;
        }

        if ($sqlState === '23000') {
            if ($driverCode === 1062) {
                return true;
            }
            if ($driverCode === 19 && str_contains($message, 'UNIQUE constraint failed')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed>|null $actionPayload
     */
    private function makeConflictException(
        string $message,
        ?array $actionPayload = null,
        ?int $reconcileMessageId = null
    ): HttpException {
        return new class(409, $message, $actionPayload, $reconcileMessageId) extends HttpException {
            public function __construct(
                int $statusCode,
                string $message,
                public readonly ?array $actionPayload = null,
                public readonly ?int $reconcileMessageId = null
            ) {
                parent::__construct($statusCode, $message);
            }
        };
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $keepAlways
     * @return array<string, mixed>
     */
    private function filterNullOptional(array $data, array $keepAlways = []): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if ($v !== null || in_array($k, $keepAlways, true)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    private function formatTrackingLabel(mixed $value): string
    {
        if (is_array($value)) {
            return implode(', ', array_values(array_filter(array_map('strval', $value))));
        }

        return trim((string) ($value ?? ''));
    }

    private function strOrNull(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }
        $s = trim((string) $value);

        return $s !== '' ? $s : null;
    }

    private function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '' || is_bool($value) || is_array($value)) {
            return null;
        }

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function numOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '' || is_bool($value) || is_array($value)) {
            return null;
        }

        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    /**
     * @return array<int, int>|null
     */
    private function intArrayOrNull(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($v): int => is_numeric($v) ? (int) $v : 0, $value),
            static fn (int $id): bool => $id > 0
        )));

        return !empty($ids) ? $ids : null;
    }

    /**
     * @return array<int, string>|null
     */
    private function stringArrayOrNull(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        $list = is_array($value) ? $value : [$value];
        $clean = [];
        foreach ($list as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $s = trim((string) $item);
            if ($s !== '') {
                $clean[] = $s;
            }
        }
        $clean = array_values(array_unique($clean));

        return !empty($clean) ? $clean : null;
    }
}
