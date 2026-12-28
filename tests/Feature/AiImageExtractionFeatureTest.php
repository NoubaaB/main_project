<?php

use App\Events\ModelChanged;
use App\Models\AiAttachment;
use App\Models\AiConversation;
use App\Models\AiImageExtractionSave;
use App\Models\AiMessage;
use App\Models\AuditLog;
use App\Models\BankName;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\Corporal;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FiscalYearClosing;
use App\Models\FortnightActivity;
use App\Models\Notification;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Section;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SparePartInvoiceItem;
use App\Models\SparePartMovement;
use App\Models\StockLotMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseCategory;
use App\Models\Workforce;
use App\Models\WorkforceFortnightPayment;
use App\Observers\ModelChangeObserver;
use App\Services\Accounting\AccountingAutoPostingService;
use App\Services\Ai\Agent\AiAgentOrchestrator;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\ImageExtraction\AiImageExtractionService;
use App\Services\Ai\ImageExtraction\ImageEntityMatcherService;
use App\Services\Ai\ImageExtraction\ImageExtractionPermissionGuard;
use App\Services\Ai\ImageExtraction\ImageExtractionSaveService;
use App\Services\Ai\Mutations\AiMutationCatalogRegistry;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\UnslothClient;
use App\Services\Kpi\KpiCacheService;
use App\Services\WarehouseCacheService;
use App\Services\WebPushService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Storage::fake('local');
    ModelChangeObserver::resetMutes();
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * Create a test user with an explicit RBAC permission set.
 *
 * @param array<int, string> $permissions
 */
function imgExtRoleUser(
    string $roleName,
    array $permissions = [],
    bool $isSuperAdmin = false,
    bool $isActive = true,
    bool $exactRoleName = false
): User {
    $role = Role::create([
        'name' => $exactRoleName ? $roleName : ($roleName . ' ' . Str::random(6)),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Create a real GD PNG binary payload for attachment uploads.
 */
function imgExtMakePngBytes(int $width = 360, int $height = 200, string $label = 'BON REC-2026-001'): string
{
    $im = imagecreatetruecolor($width, $height);
    $bg = imagecolorallocate($im, 255, 255, 255);
    $fg = imagecolorallocate($im, 13, 71, 161);
    imagefill($im, 0, 0, $bg);
    imagestring($im, 5, 16, 40, $label, $fg);
    ob_start();
    imagepng($im);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);

    return $bytes;
}

/**
 * Bind a mocked Guzzle-backed UnslothClient into Laravel container & flush route controllers.
 *
 * @param array<int, Response> $responses
 * @param array<int, array<string, mixed>> $history
 */
function imgExtBindMockLm(array $responses, array &$history = []): UnslothClient
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $guzzle = new GuzzleClient([
        'handler' => $stack,
        'http_errors' => false,
    ]);

    $lm = new UnslothClient(
        $guzzle,
        'http://192.168.1.160:8888',
        'http://192.168.1.160:8888/v1',
        'custom/Vision-Model',
        60
    );

    app()->instance(UnslothClient::class, $lm);
    app()->forgetInstance(AiAgentOrchestrator::class);
    app()->forgetInstance(AiImageExtractionService::class);
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }

    return $lm;
}

/**
 * Unsloth discovery responses with TextOnly (no vision), Vision (tools+vision), and VisionNoTools (vision, no tools).
 *
 * @return array<int, Response>
 */
function imgExtDiscoveryResponses(
    string $activeModel = 'custom/Vision-Model',
    bool $activeSupportsVision = true,
    bool $activeSupportsTools = true
): array {
    return [
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'custom/TextOnly-Model',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => $activeModel === 'custom/TextOnly-Model',
                    'supports_tools' => true,
                    'supports_vision' => false,
                    'supports_reasoning' => true,
                ],
                [
                    'id' => 'custom/Vision-Model',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => $activeModel === 'custom/Vision-Model',
                    'supports_tools' => true,
                    'supports_vision' => true,
                    'supports_reasoning' => true,
                ],
                [
                    'id' => 'custom/VisionNoTools-Model',
                    'owned_by' => 'unsloth-studio',
                    'loaded' => $activeModel === 'custom/VisionNoTools-Model',
                    'supports_tools' => false,
                    'supports_vision' => true,
                    'supports_reasoning' => false,
                ],
            ],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'load_in_flight' => false,
            'active_model' => $activeModel,
            'model_identifier' => $activeModel,
            'loaded' => [$activeModel],
            'supports_tools' => $activeSupportsTools,
            'is_vision' => $activeSupportsVision,
            'supports_reasoning' => $activeSupportsTools,
            'chat_template' => $activeSupportsTools ? "{%- if reasoning_effort in ['low', 'medium'] %}{% endif %}" : '',
            'context_length' => 65536,
            'max_context_length' => 131072,
            'parallel_slots' => 2,
        ])),
    ];
}

/**
 * Build standard OpenAI-compatible JSON chat completion response.
 */
function imgExtChatResponse(string $content, string $model = 'custom/Vision-Model'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'chatcmpl-img-' . Str::random(6),
        'object' => 'chat.completion',
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'message' => [
                'role' => 'assistant',
                'content' => $content,
            ],
            'finish_reason' => 'stop',
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/**
 * Parse raw SSE response body into structured event frames.
 *
 * @return array<int, array{event: string, data: array<string, mixed>}>
 */
function imgExtParseSse(string $raw): array
{
    $frames = [];
    $blocks = preg_split("/\r?\n\r?\n/", trim($raw)) ?: [];
    foreach ($blocks as $block) {
        $lines = preg_split("/\r?\n/", trim($block)) ?: [];
        $eventName = 'message';
        $dataLines = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, 'event:')) {
                $eventName = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $dataLines[] = trim(substr($line, 5));
            }
        }
        if (!empty($dataLines)) {
            $decoded = json_decode(implode("\n", $dataLines), true);
            $frames[] = [
                'event' => $eventName,
                'data' => is_array($decoded) ? $decoded : ['raw' => implode("\n", $dataLines)],
            ];
        }
    }

    return $frames;
}

/**
 * Seed shared ERP fixtures across all 8 modules.
 *
 * @return array<string, mixed>
 */
function imgExtSeedErpFixtures(): array
{
    $whCategory = WarehouseCategory::create(['name' => 'Zone Congélation Dakhla']);

    $merchWarehouse = Warehouse::create([
        'name' => 'Chambre Froide Centrale',
        'warehouse_category_id' => $whCategory->id,
        'warehouse_type' => 'FishType',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'allow_production_effect' => true,
        'is_carton_source' => false,
    ]);

    $sparePartsWarehouse = Warehouse::create([
        'name' => 'Magasin Pieces Detachees',
        'warehouse_category_id' => $whCategory->id,
        'stock_type' => Warehouse::STOCK_TYPE_SPARE_PARTS,
    ]);

    $supplier = Supplier::create([
        'name' => 'Armement Atlantique Dakhla',
        'ice' => '001528945000018',
        'payment_delay_days' => 30,
        'enable_plafond' => false,
        'block_on_plafond' => false,
    ]);

    $client = Client::create([
        'name' => 'Pesca Europa Export',
        'ice' => '002944812000077',
        'payment_delay_days' => 30,
        'enable_plafond' => false,
        'block_on_plafond' => false,
    ]);

    $fishFamily = FishFamily::create([
        'name_fr' => 'Pélagiques',
        'name_en' => 'Pelagics',
        'name_es' => 'Pelágicos',
    ]);

    $fishType = FishType::create([
        'name_fr' => 'Sardine Congelée',
        'name_en' => 'Frozen Sardine',
        'name_es' => 'Sardina Congelada',
        'name_in_invoice' => 'سردين مجمد',
        'type' => 'frozen',
        'fish_family_id' => $fishFamily->id,
    ]);

    $packageType = PackageType::create([
        'name_fr' => 'Carton 20KG',
        'name_en' => 'Box 20KG',
        'name_es' => 'Caja 20KG',
        'size' => 20,
    ]);

    $chargeCategory = ChargeCategory::create([
        'name' => 'Réception Poisson',
        'name_fr' => 'Réception Poisson',
        'name_en' => 'Fish Reception',
        'enable_reception_tracking_number' => true,
        'enable_suppliers' => true,
        'enable_invoices' => true,
    ]);

    $detailChargeCategory = DetailChargeCategory::create([
        'name_fr' => 'Poisson Entrant',
        'name_en' => 'Incoming Fish',
        'name_es' => 'Pescado Entrante',
        'charge_category_id' => $chargeCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'include_in_invoice' => true,
    ]);

    $shippingCategory = ShippingCategory::create([
        'name' => 'Expédition Client',
        'name_fr' => 'Expédition Client',
        'name_en' => 'Client Shipping',
        'enable_shipping_tracking_number' => true,
        'enable_clients' => true,
        'enable_direction' => true,
        'enable_invoices' => true,
    ]);

    $detailShippingCategory = DetailShippingCategory::create([
        'name_fr' => 'Sortie Congelée',
        'name_en' => 'Frozen Exit',
        'name_es' => 'Salida Congelada',
        'shipping_category_id' => $shippingCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_out',
        'include_in_invoice' => true,
    ]);

    $productionCategory = ProductionCategory::create([
        'name' => 'Congélation Tunnel',
        'name_fr' => 'Congélation Tunnel',
        'name_en' => 'Tunnel Freezing',
        'enable_production_tracking_number' => true,
        'enable_reception_tracking_number' => true,
        'enable_production_type' => true,
        'enable_suppliers' => true,
        'enable_clients' => true,
        'enable_invoices' => true,
    ]);

    $detailProductionCategory = DetailProductionCategory::create([
        'name_fr' => 'Produit Fini Congelé',
        'name_en' => 'Finished Frozen Product',
        'name_es' => 'Producto Congelado',
        'production_category_id' => $productionCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'include_in_invoice' => true,
    ]);

    $section = Section::create([
        'name' => 'Section Triage',
        'daily_price' => 150.0,
        'is_price_modifiable' => true,
    ]);

    $corporal = Corporal::create([
        'full_name' => 'Karim Caporal',
        'sex' => 'male',
        'daily_price' => 180.0,
    ]);

    $workforce1 = Workforce::create([
        'full_name' => 'Hassan Benali',
        'matricule' => 'EMP-2045',
        'cni' => 'JM998811',
        'sex' => 'male',
        'daily_price' => 150.0,
    ]);

    $workforce2 = Workforce::create([
        'full_name' => 'Fatima Zahra Mansouri',
        'matricule' => 'EMP-2046',
        'cni' => 'JM998822',
        'sex' => 'female',
        'daily_price' => 160.0,
    ]);

    BankName::create(['name' => 'Attijariwafa Bank']);
    BankName::create(['name' => 'BMCE Bank']);

    return compact(
        'whCategory',
        'merchWarehouse',
        'sparePartsWarehouse',
        'supplier',
        'client',
        'fishFamily',
        'fishType',
        'packageType',
        'chargeCategory',
        'detailChargeCategory',
        'shippingCategory',
        'detailShippingCategory',
        'productionCategory',
        'detailProductionCategory',
        'section',
        'corporal',
        'workforce1',
        'workforce2'
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Pure Image Analysis vs Image-to-Form Extraction Intent + Follow-up Turn
// ─────────────────────────────────────────────────────────────────────────────

it('1. keeps pure image analysis on non-tool buildLlmMessages vision path, triggers image_extraction_draft on follow-up sync/SSE turns without re-upload, and rejects non-vision models with 422', function () {
    $fx = imgExtSeedErpFixtures();
    $user = imgExtRoleUser('ImageChatOperator', [
        'ai_prompt.view',
        'ai.select_model',
        'charges.view',
        'charges.create',
    ]);
    Sanctum::actingAs($user);

    // Upload a real PNG image
    $upload = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('bon-reception.png', imgExtMakePngBytes(400, 220, 'BON REC-2026-077')),
    ])->assertStatus(201);
    $imgUuid = (string) $upload->json('attachment.uuid');

    // ── Turn 1: Pure image analysis on a NON-TOOL vision model (proves buildLlmMessages() encodes image_url!) ──
    $turn1History = [];
    imgExtBindMockLm(array_merge(
        imgExtDiscoveryResponses('custom/VisionNoTools-Model', true, false),
        [imgExtChatResponse('I see a reception weighbridge ticket labeled BON REC-2026-077 for 500 kg of Frozen Sardine.', 'custom/VisionNoTools-Model')]
    ), $turn1History);

    $analysisResp = $this->postJson('/api/ai/chat', [
        'message' => 'Analyze this image and describe what you see',
        'model' => 'custom/VisionNoTools-Model',
        'thinking_mode' => 'off',
        'attachment_uuids' => [$imgUuid],
    ])->assertStatus(200);

    expect($analysisResp->json('ok'))->toBeTrue()
        ->and($analysisResp->json('action_payload'))->toBeNull()
        ->and($analysisResp->json('intent'))->not->toBe('image_form_extraction')
        ->and($analysisResp->json('agent_mode'))->toBeNull() // non-tool buildLlmMessages() path!
        ->and(Charge::count())->toBe(0);

    $conversationId = (int) $analysisResp->json('conversation_id');
    expect($conversationId)->toBeGreaterThan(0);

    // Verify outgoing /chat/completions request from non-tool buildLlmMessages() contains base64 image_url
    $turn1ChatReq = collect($turn1History)->first(
        fn (array $h): bool => str_contains((string) $h['request']->getUri()->getPath(), '/chat/completions')
    );
    expect($turn1ChatReq)->not->toBeNull();
    $turn1Body = json_decode((string) $turn1ChatReq['request']->getBody(), true);
    $turn1UserMsg = collect($turn1Body['messages'] ?? [])->last(fn ($m) => ($m['role'] ?? '') === 'user');
    expect(is_array($turn1UserMsg['content'] ?? null))->toBeTrue();
    $turn1ImgPart = collect($turn1UserMsg['content'])->firstWhere('type', 'image_url');
    expect($turn1ImgPart)->not->toBeNull()
        ->and(str_starts_with((string) ($turn1ImgPart['image_url']['url'] ?? ''), 'data:image/'))->toBeTrue();

    // Shared mock VLM extraction JSON returned by UnslothClient::chatJson()
    $mockExtractionJson = (string) json_encode([
        'detected_module' => 'charges',
        'document_language' => 'en',
        'confidence' => 0.94,
        'summary' => 'Reception bon REC-2026-077 for Armement Atlantique Dakhla (500 kg Frozen Sardine).',
        'warnings' => [],
        'header' => [
            'date' => now()->toDateString(),
            'category_name' => 'Réception Poisson',
            'supplier_name' => 'Armement Atlantique Dakhla',
            'supplier_ice' => '001528945000018',
            'reception_tracking_number' => ['REC-2026-077'],
            'description' => 'Extracted reception bon from photo',
        ],
        'details' => [[
            'detail_category_name' => 'Poisson Entrant',
            'article_name' => 'Frozen Sardine',
            'article_kind' => 'fish',
            'package_type_name' => 'Carton 20KG',
            'nbr_box' => 25,
            'weight' => 500,
            'unit_price' => 18.5,
            'total_price' => 9250,
            'warehouse_name' => 'Chambre Froide Centrale',
            'warehouse_operation' => 'stock_in',
            'entry_bon' => 'REC-2026-077',
        ]],
    ], JSON_UNESCAPED_UNICODE);

    // ── Turn 2 (Sync /api/ai/chat): Follow-up in SAME conversation WITHOUT re-uploading the image ──
    Cache::flush();
    $turn2History = [];
    imgExtBindMockLm(array_merge(
        imgExtDiscoveryResponses('custom/Vision-Model', true, true),
        [imgExtChatResponse($mockExtractionJson, 'custom/Vision-Model')]
    ), $turn2History);

    $syncExtract = $this->postJson('/api/ai/chat', [
        'conversation_id' => $conversationId,
        'message' => 'Now save this reception bon into charges',
        'model' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
    ])->assertStatus(200);

    expect($syncExtract->json('ok'))->toBeTrue()
        ->and($syncExtract->json('intent'))->toBe('image_form_extraction')
        ->and($syncExtract->json('action_payload.kind'))->toBe('image_extraction_draft')
        ->and($syncExtract->json('action_payload.status'))->toBe('draft')
        ->and($syncExtract->json('action_payload.module'))->toBe('charges')
        ->and($syncExtract->json('action_payload.can_save'))->toBeTrue()
        ->and($syncExtract->json('action_payload.attachment_uuids'))->toContain($imgUuid)
        ->and($syncExtract->json('action_payload.form_data.supplier_id'))->toBe($fx['supplier']->id)
        ->and($syncExtract->json('action_payload.form_data.details.0.stockable_id'))->toBe($fx['fishType']->id)
        ->and($syncExtract->json('image_extraction.kind'))->toBe('image_extraction_draft')
        ->and(Charge::count())->toBe(0); // ZERO DB writes until user submits form!

    // Verify persisted AiMessage.action_payload in DB
    $syncMsgId = (int) $syncExtract->json('assistant_message_id');
    $persistedSyncMsg = AiMessage::findOrFail($syncMsgId);
    expect($persistedSyncMsg->action_payload)->toBeArray()
        ->and($persistedSyncMsg->action_payload['kind'] ?? null)->toBe('image_extraction_draft')
        ->and($persistedSyncMsg->action_payload['status'] ?? null)->toBe('draft');

    // Confirm vision data URL was automatically resolved from earlier turn and sent to chatJson
    $turn2ChatReq = collect($turn2History)->first(
        fn (array $h): bool => str_contains((string) $h['request']->getUri()->getPath(), '/chat/completions')
    );
    expect($turn2ChatReq)->not->toBeNull();
    $turn2Body = json_decode((string) $turn2ChatReq['request']->getBody(), true);
    $turn2UserMsg = collect($turn2Body['messages'] ?? [])->last(fn ($m) => ($m['role'] ?? '') === 'user');
    expect(collect($turn2UserMsg['content'] ?? [])->firstWhere('type', 'image_url'))->not->toBeNull();

    // ── Turn 3 (SSE /api/ai/chat/stream): Follow-up in SAME conversation WITHOUT re-uploading the image ──
    Cache::flush();
    imgExtBindMockLm(array_merge(
        imgExtDiscoveryResponses('custom/Vision-Model', true, true),
        [imgExtChatResponse($mockExtractionJson, 'custom/Vision-Model')]
    ));

    $streamResp = $this->post('/api/ai/chat/stream', [
        'conversation_id' => $conversationId,
        'message' => 'Now save this reception bon into charges',
        'model' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
    ]);
    $streamResp->assertStatus(200);

    $frames = imgExtParseSse($streamResp->streamedContent());
    $stageFrame = collect($frames)->first(fn ($f) => $f['event'] === 'stage' && ($f['data']['stage'] ?? null) === 'extracting_image_form');
    $imgExtractFrame = collect($frames)->firstWhere('event', 'image_extraction');
    $actionFrame = collect($frames)->firstWhere('event', 'action_payload');
    $doneFrame = collect($frames)->firstWhere('event', 'done');

    expect($stageFrame)->not->toBeNull()
        ->and($imgExtractFrame)->not->toBeNull()
        ->and($imgExtractFrame['data']['draft']['kind'] ?? null)->toBe('image_extraction_draft')
        ->and($imgExtractFrame['data']['draft']['status'] ?? null)->toBe('draft')
        ->and($imgExtractFrame['data']['draft']['module'] ?? null)->toBe('charges')
        ->and($actionFrame)->not->toBeNull()
        ->and($actionFrame['data']['action_payload']['kind'] ?? null)->toBe('image_extraction_draft')
        ->and($doneFrame)->not->toBeNull()
        ->and($doneFrame['data']['ok'] ?? false)->toBeTrue()
        ->and($doneFrame['data']['image_extraction']['kind'] ?? null)->toBe('image_extraction_draft')
        ->and(Charge::count())->toBe(0);

    $streamAssistantId = (int) ($doneFrame['data']['assistant_message_id'] ?? 0);
    $persistedStreamMsg = AiMessage::findOrFail($streamAssistantId);
    expect($persistedStreamMsg->action_payload['kind'] ?? null)->toBe('image_extraction_draft')
        ->and($persistedStreamMsg->action_payload['status'] ?? null)->toBe('draft');

    // ── Non-vision model returns 422 (vision_not_supported: true) on both /analyze and follow-up /chat ──
    Cache::flush();
    imgExtBindMockLm(imgExtDiscoveryResponses('custom/TextOnly-Model', false, true));

    $nonVisionAnalyze = $this->postJson('/api/ai/image-extract/analyze', [
        'attachment_uuids' => [$imgUuid],
        'target_module' => 'charges',
        'model' => 'custom/TextOnly-Model',
    ])->assertStatus(422);

    expect($nonVisionAnalyze->json('ok'))->toBeFalse()
        ->and($nonVisionAnalyze->json('vision_not_supported'))->toBeTrue()
        ->and($nonVisionAnalyze->json('available_vision_models'))->not->toBeEmpty();

    Cache::flush();
    imgExtBindMockLm(imgExtDiscoveryResponses('custom/TextOnly-Model', false, true));

    $nonVisionChat = $this->postJson('/api/ai/chat', [
        'conversation_id' => $conversationId,
        'message' => 'Now save this reception bon into charges',
        'model' => 'custom/TextOnly-Model',
        'thinking_mode' => 'off',
    ])->assertStatus(422);

    expect($nonVisionChat->json('ok'))->toBeFalse()
        ->and($nonVisionChat->json('vision_not_supported'))->toBeTrue()
        ->and(Charge::count())->toBe(0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Entity Fuzzy Matching & Unmatched/Ambiguous Warnings
// ─────────────────────────────────────────────────────────────────────────────

it('2. matches suppliers, multilingual fish types, merchandise-only warehouses, and workforce accurately while flagging unmatched and ambiguous entities without fabricating IDs', function () {
    $fx = imgExtSeedErpFixtures();

    // Add two equidistant suppliers to test ambiguity detection (zero fabrication!)
    $ambigA = Supplier::create(['name' => 'Oceanic Fish Nord']);
    $ambigB = Supplier::create(['name' => 'Oceanic Fish Sud']);

    /** @var ImageEntityMatcherService $matcher */
    $matcher = app(ImageEntityMatcherService::class);

    // Supplier by ICE (formatted with dashes/spaces) & by fuzzy name
    $supByIce = $matcher->matchSupplier(null, '0015-2894-5000-018');
    expect($supByIce['matched_id'])->toBe($fx['supplier']->id)
        ->and($supByIce['match_type'])->toBe('exact')
        ->and($supByIce['confidence'])->toBe(1.0);

    $supByFuzzy = $matcher->matchSupplier('Armement Atlantiqu Dakhla');
    expect($supByFuzzy['matched_id'])->toBe($fx['supplier']->id)
        ->and($supByFuzzy['match_type'])->toBe('fuzzy');

    // FishType by French (accent-insensitive), English, and Arabic (diacritic-insensitive)
    $fishFr = $matcher->matchStockable('Sardine Congelee', 'fish');
    $fishEn = $matcher->matchStockable('Frozen Sardine', 'fish');
    $fishAr = $matcher->matchStockable('سَرْدِينْ مُجَمَّد', 'fish');

    expect($fishFr['matched_id'])->toBe($fx['fishType']->id)
        ->and($fishFr['stockable_type'])->toBe('FishType')
        ->and($fishEn['matched_id'])->toBe($fx['fishType']->id)
        ->and($fishAr['matched_id'])->toBe($fx['fishType']->id);

    // Warehouse: merchandise warehouse matches; spare_parts warehouse MUST NEVER match!
    $whMerch = $matcher->matchWarehouse('Chambre Froide Centrale');
    $whSpare = $matcher->matchWarehouse('Magasin Pieces Detachees');

    expect($whMerch['matched_id'])->toBe($fx['merchWarehouse']->id)
        ->and($whMerch['match_type'])->toBe('exact')
        ->and($whSpare['matched_id'])->toBeNull()
        ->and($whSpare['match_type'])->toBe('unmatched')
        ->and($whSpare['warning'])->not->toBeEmpty();

    // Workforce by matricule & fuzzy name
    $wfByMat = $matcher->matchWorkforce(null, 'emp-2045');
    $wfByName = $matcher->matchWorkforce('Hassan Benalii');

    expect($wfByMat['matched_id'])->toBe($fx['workforce1']->id)
        ->and($wfByMat['match_type'])->toBe('exact')
        ->and($wfByName['matched_id'])->toBe($fx['workforce1']->id)
        ->and($wfByName['match_type'])->toBe('fuzzy');

    // Unknown entity -> matched_id = null + clear warning
    $unknownSup = $matcher->matchSupplier('Societe Fantome Introuvable 999');
    expect($unknownSup['matched_id'])->toBeNull()
        ->and($unknownSup['match_type'])->toBe('unmatched')
        ->and($unknownSup['warning'])->not->toBeEmpty();

    // Ambiguous entity -> matched_id = null + both candidates surfaced + clear warning
    $ambigSup = $matcher->matchSupplier('Oceanic Fish');
    expect($ambigSup['matched_id'])->toBeNull()
        ->and($ambigSup['match_type'])->toBe('ambiguous')
        ->and($ambigSup['warning'])->not->toBeEmpty()
        ->and(collect($ambigSup['candidates'])->pluck('id')->all())->toContain($ambigA->id, $ambigB->id);

    // End-to-end HTTP POST /api/ai/image-extract/analyze with mocked VLM returning mixed matched, spare-parts warehouse, ambiguous, and unknown values
    $user = imgExtRoleUser('AnalyzeMatcherUser', [
        'ai_prompt.view',
        'ai.select_model',
        'charges.view',
        'charges.create',
    ]);
    Sanctum::actingAs($user);

    $upload = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('ambig-bon.png', imgExtMakePngBytes()),
    ])->assertStatus(201);
    $imgUuid = (string) $upload->json('attachment.uuid');

    $vlmPayload = (string) json_encode([
        'detected_module' => 'charges',
        'document_language' => 'fr',
        'confidence' => 0.82,
        'summary' => 'Bon de réception avec entrepôt pièces et fournisseur ambigu.',
        'warnings' => [],
        'header' => [
            'date' => now()->toDateString(),
            'category_name' => 'Réception Poisson',
            'supplier_name' => 'Oceanic Fish',
        ],
        'details' => [
            [
                'detail_category_name' => 'Poisson Entrant',
                'article_name' => 'سردين مجمد',
                'article_kind' => 'fish',
                'weight' => 120,
                'unit_price' => 15,
                'warehouse_name' => 'Magasin Pieces Detachees', // spare_parts -> MUST NOT match!
                'warehouse_operation' => 'stock_in',
            ],
            [
                'detail_category_name' => 'Poisson Entrant',
                'article_name' => 'Espece Inconnue XYZ',
                'article_kind' => 'fish',
                'weight' => 50,
                'unit_price' => 10,
                'warehouse_name' => 'Chambre Froide Centrale',
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);

    imgExtBindMockLm(array_merge(
        imgExtDiscoveryResponses('custom/Vision-Model', true, true),
        [imgExtChatResponse($vlmPayload, 'custom/Vision-Model')]
    ));

    $analyze = $this->postJson('/api/ai/image-extract/analyze', [
        'attachment_uuids' => [$imgUuid],
        'target_module' => 'charges',
        'model' => 'custom/Vision-Model',
    ])->assertStatus(200);

    expect($analyze->json('ok'))->toBeTrue()
        ->and($analyze->json('draft.form_data.supplier_id'))->toBeNull()
        ->and($analyze->json('draft.entity_matches.supplier_id.match_type'))->toBe('ambiguous')
        ->and($analyze->json('draft.form_data.details.0.stockable_id'))->toBe($fx['fishType']->id)
        ->and($analyze->json('draft.form_data.details.0.warehouse_id'))->toBeNull() // spare_parts NEVER matched!
        ->and($analyze->json('draft.form_data.details.1.stockable_id'))->toBeNull() // unknown NEVER fabricated!
        ->and($analyze->json('draft.form_data.details.1.warehouse_id'))->toBe($fx['merchWarehouse']->id)
        ->and($analyze->json('draft.warnings'))->not->toBeEmpty();

    // Dropdown catalog options.warehouses MUST ONLY contain merchandise warehouses
    $optionWhIds = collect($analyze->json('options.warehouses'))->pluck('id')->all();
    expect($optionWhIds)->toContain($fx['merchWarehouse']->id)
        ->not->toContain($fx['sparePartsWarehouse']->id);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. End-to-End User-Verified Form Save Across ALL 8 Modules + Real-Time Sync
// ─────────────────────────────────────────────────────────────────────────────

it('3.1 saves verified charges form with Stage 7 WarehouseBalance & StockLotMovement, updates AiMessage draft status, broadcasts ModelChanged, and notifies only charges.view peers', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('ChargesActor', ['ai_prompt.view', 'charges.create', 'charges.view']);
    $peerAuthorized = imgExtRoleUser('ChargesViewer', ['charges.view']);
    $peerUnauthorized = imgExtRoleUser('ShippingsOnlyPeer', ['shippings.view']);

    Sanctum::actingAs($actor);

    $draftUuid = (string) Str::uuid();
    $conv = AiConversation::create([
        'user_id' => $actor->id,
        'title' => 'Reception bon',
        'model_id' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
        'last_message_at' => now(),
    ]);
    $draftMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $actor->id,
        'role' => 'assistant',
        'content' => 'Draft ready',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $draftUuid,
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);

    Event::fake([ModelChanged::class]);

    $resp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'ai_message_id' => $draftMsg->id,
        'form_data' => [
            'date' => now()->toDateString(),
            'charge_category_id' => $fx['chargeCategory']->id,
            'supplier_id' => $fx['supplier']->id,
            'reception_tracking_number' => ['REC-IMG-2026-01'],
            'description' => 'Verified from reception slip',
            'details' => [[
                'detail_charge_category_id' => $fx['detailChargeCategory']->id,
                'article_description' => 'Sardine Congelée',
                'stockable_type' => 'FishType',
                'stockable_id' => $fx['fishType']->id,
                'package_type_id' => $fx['packageType']->id,
                'nbr_box' => 25,
                'weight' => 500,
                'weight_invoice' => 500,
                'unit_price' => 20,
                'total_price' => 10000,
                'warehouse_id' => $fx['merchWarehouse']->id,
                'warehouse_operation' => 'stock_in',
                'entry_bon' => 'REC-IMG-2026-01',
            ]],
        ],
    ])->assertStatus(201);

    $chargeId = (int) $resp->json('primary_record_id');
    expect($resp->json('ok'))->toBeTrue()
        ->and($resp->json('module'))->toBe('charges')
        ->and($resp->json('model'))->toBe('Charge')
        ->and($resp->json('accent_color'))->toBe('#42A5F5')
        ->and($resp->json('created_count'))->toBe(1)
        ->and($resp->json('snackbar.color'))->toBe('#42A5F5')
        ->and($resp->json('snackbar.title'))->toBe('Charges Saved')
        ->and($resp->json('snackbar.details'))->not->toBeEmpty()
        ->and(Charge::whereKey($chargeId)->exists())->toBeTrue()
        ->and(DetailCharge::where('charge_id', $chargeId)->count())->toBe(1);

    // Stage 7 WarehouseBalance + immutable StockLotMovement verified
    $lot = WarehouseBalance::where('warehouse_id', $fx['merchWarehouse']->id)
        ->where('stockable_id', $fx['fishType']->id)
        ->where('entry_bon', 'REC-IMG-2026-01')
        ->first();
    expect($lot)->not->toBeNull()
        ->and((float) $lot->remaining_weight)->toBe(500.0)
        ->and((float) $lot->package_count)->toBe(25.0);

    $lotMove = StockLotMovement::where('warehouse_balance_id', $lot->id)
        ->where('movement_type', StockLotMovement::TYPE_ENTRY)
        ->first();
    expect($lotMove)->not->toBeNull()
        ->and((float) $lotMove->signed_weight)->toBe(500.0);

    // Persisted AiMessage.action_payload updated to saved
    $draftMsg->refresh();
    expect($draftMsg->action_payload['status'] ?? null)->toBe('saved')
        ->and($draftMsg->action_payload['saved_records'][0]['id'] ?? null)->toBe($chargeId)
        ->and($draftMsg->action_payload['saved_by'] ?? null)->toBe($actor->name);

    // Real-time broadcast ModelChanged('Charge', 'created', ...) on private-charges
    $chargeEvent = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'Charge' && $e->action === 'created' && $e->recordId === $chargeId);
    expect($chargeEvent)->not->toBeNull()
        ->and(array_map(fn ($c) => $c->name, $chargeEvent->broadcastOn()))->toContain('private-charges');

    // Permission-scoped Notifications: ONLY peer with charges.view (NOT actor, NOT shippings-only peer)
    expect(Notification::where('type', 'Charge')->where('user_id', $peerAuthorized->id)->count())->toBe(1)
        ->and(Notification::where('type', 'Charge')->where('user_id', $actor->id)->count())->toBe(0)
        ->and(Notification::where('type', 'Charge')->where('user_id', $peerUnauthorized->id)->count())->toBe(0);
});

it('3.2 enforces Stage 7 no-FIFO lot selection on shippings stock_out (422), succeeds with selected_balance_id, updates lot balance, broadcasts on private-shippings, and notifies only shippings.view peers', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('ShippingsActor', ['ai_prompt.view', 'shippings.create', 'shippings.view']);
    $peerAuthorized = imgExtRoleUser('ShippingsViewer', ['shippings.view']);
    $peerUnauthorized = imgExtRoleUser('ChargesOnlyPeer', ['charges.view']);

    Sanctum::actingAs($actor);

    $openLot = WarehouseBalance::create([
        'warehouse_id' => $fx['merchWarehouse']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fx['fishType']->id,
        'entry_bon' => 'LOT-SHIP-2026-01',
        'reception_tracking_number' => 'LOT-SHIP-2026-01',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->toDateString(),
        'total_weight' => 800.0,
        'remaining_weight' => 800.0,
        'package_count' => 40,
        'unit_price' => 20.0,
        'total_price' => 16000.0,
        'is_finished' => false,
    ]);

    // 1. Missing selected_balance_id on stock_out -> 422 Stage 7 no-FIFO rejection!
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'shippings',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'shipping_category_id' => $fx['shippingCategory']->id,
            'client_id' => $fx['client']->id,
            'direction' => 'local',
            'shipping_tracking_number' => ['BL-2026-FAIL'],
            'details' => [[
                'detail_shipping_category_id' => $fx['detailShippingCategory']->id,
                'article_description' => 'Sardine Congelée',
                'stockable_type' => 'FishType',
                'stockable_id' => $fx['fishType']->id,
                'package_type_id' => $fx['packageType']->id,
                'nbr_box' => 10,
                'weight' => 200,
                'unit_price' => 30,
                'total_price' => 6000,
                'warehouse_id' => $fx['merchWarehouse']->id,
                'warehouse_operation' => 'stock_out',
            ]],
        ],
    ])->assertStatus(422);

    expect(Shipping::count())->toBe(0)
        ->and((float) $openLot->fresh()->remaining_weight)->toBe(800.0);

    // 2. Explicit user-selected selected_balance_id -> 201 + lot decremented + broadcast + scoped notifications
    Event::fake([ModelChanged::class]);

    $okResp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'shippings',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'shipping_category_id' => $fx['shippingCategory']->id,
            'client_id' => $fx['client']->id,
            'direction' => 'local',
            'shipping_tracking_number' => ['BL-2026-055'],
            'details' => [[
                'detail_shipping_category_id' => $fx['detailShippingCategory']->id,
                'article_description' => 'Sardine Congelée',
                'stockable_type' => 'FishType',
                'stockable_id' => $fx['fishType']->id,
                'package_type_id' => $fx['packageType']->id,
                'nbr_box' => 10,
                'weight' => 200,
                'unit_price' => 30,
                'total_price' => 6000,
                'warehouse_id' => $fx['merchWarehouse']->id,
                'warehouse_operation' => 'stock_out',
                'selected_balance_id' => $openLot->id,
            ]],
        ],
    ])->assertStatus(201);

    $shippingId = (int) $okResp->json('primary_record_id');
    $exitMove = StockLotMovement::where('warehouse_balance_id', $openLot->id)
        ->where('movement_type', StockLotMovement::TYPE_SALE_EXIT)
        ->first();

    expect($okResp->json('ok'))->toBeTrue()
        ->and($okResp->json('model'))->toBe('Shipping')
        ->and($okResp->json('snackbar.color'))->toBe('#4643a0')
        ->and(Shipping::whereKey($shippingId)->exists())->toBeTrue()
        ->and(DetailShipping::where('shipping_id', $shippingId)->count())->toBe(1)
        ->and((float) $openLot->fresh()->remaining_weight)->toBe(600.0)
        ->and($exitMove)->not->toBeNull()
        ->and((float) $exitMove->signed_weight)->toBe(-200.0)
        ->and((float) $exitMove->signed_packages)->toBe(-10.0)
        ->and((float) $exitMove->balance_after_weight)->toBe(600.0)
        ->and((float) $exitMove->balance_after_packages)->toBe(30.0);

    $shipEvent = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'Shipping' && $e->action === 'created' && $e->recordId === $shippingId);
    expect($shipEvent)->not->toBeNull()
        ->and(array_map(fn ($c) => $c->name, $shipEvent->broadcastOn()))->toContain('private-shippings');

    expect(Notification::where('type', 'Shipping')->where('user_id', $peerAuthorized->id)->count())->toBe(1)
        ->and(Notification::where('type', 'Shipping')->where('user_id', $actor->id)->count())->toBe(0)
        ->and(Notification::where('type', 'Shipping')->where('user_id', $peerUnauthorized->id)->count())->toBe(0);
});

it('3.3 saves verified production form, broadcasts on private-productions, and creates Production notification with singular production_tracking_number snapshot for production.view peers only', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('ProdActor', ['ai_prompt.view', 'production.create', 'production.view']);
    $peerAuthorized = imgExtRoleUser('ProdViewer', ['production.view']);
    $peerUnauthorized = imgExtRoleUser('ChargesOnlyPeer', ['charges.view']);

    Sanctum::actingAs($actor);
    Event::fake([ModelChanged::class]);

    $resp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'production',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'production_category_id' => $fx['productionCategory']->id,
            'production_type' => 'intern',
            'supplier_id' => $fx['supplier']->id,
            'production_tracking_number' => ['PROD-2026-881'],
            'details' => [[
                'detail_production_category_id' => $fx['detailProductionCategory']->id,
                'article_description' => 'Sardine Congelée',
                'stockable_type' => 'FishType',
                'stockable_id' => $fx['fishType']->id,
                'package_type_id' => $fx['packageType']->id,
                'nbr_box' => 15,
                'weight' => 300,
                'unit_price' => 25,
                'total_price' => 7500,
                'warehouse_id' => $fx['merchWarehouse']->id,
                'warehouse_operation' => 'stock_in',
                'entry_bon' => 'PROD-2026-881',
            ]],
        ],
    ])->assertStatus(201);

    $prodId = (int) $resp->json('primary_record_id');
    expect($resp->json('ok'))->toBeTrue()
        ->and($resp->json('model'))->toBe('Production')
        ->and($resp->json('snackbar.color'))->toBe('#00897B')
        ->and(Production::whereKey($prodId)->exists())->toBeTrue()
        ->and(DetailProduction::where('production_id', $prodId)->count())->toBe(1);

    $prodEvent = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'Production' && $e->action === 'created' && $e->recordId === $prodId);
    expect($prodEvent)->not->toBeNull()
        ->and(array_map(fn ($c) => $c->name, $prodEvent->broadcastOn()))->toContain('private-productions');

    // Verify singular production_tracking_number snapshot fix in Notification
    $prodNotif = Notification::where('type', 'Production')->where('user_id', $peerAuthorized->id)->first();
    expect($prodNotif)->not->toBeNull()
        ->and($prodNotif->data['tracking'] ?? null)->toBe('PROD-2026-881')
        ->and((float) ($prodNotif->data['weight'] ?? 0))->toBe(300.0)
        ->and(Notification::where('type', 'Production')->where('user_id', $actor->id)->count())->toBe(0)
        ->and(Notification::where('type', 'Production')->where('user_id', $peerUnauthorized->id)->count())->toBe(0);
});

it('3.4 saves multi-row fortnight batch atomically, rolls back cleanly on XOR section/corporal violation or paid WorkforceFortnightPayment, broadcasts on private-workforce, and notifies only workforce.view peers', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('FortnightActor', ['ai_prompt.view', 'workforce.create', 'workforce.view']);
    $peerAuthorized = imgExtRoleUser('WorkforceViewer', ['workforce.view']);
    $peerUnauthorized = imgExtRoleUser('ChargesOnlyPeer', ['charges.view']);

    Sanctum::actingAs($actor);

    // 1. Atomic rollback on XOR violation (row 0 valid, row 1 sets BOTH section_id and corporal_id)
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'fortnight',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'rows' => [
                [
                    'workforce_id' => $fx['workforce1']->id,
                    'date' => '2026-05-05',
                    'section_id' => $fx['section']->id,
                    'corporal_id' => null,
                    'price' => 150,
                ],
                [
                    'workforce_id' => $fx['workforce2']->id,
                    'date' => '2026-05-05',
                    'section_id' => $fx['section']->id,
                    'corporal_id' => $fx['corporal']->id, // XOR violation!
                    'price' => 180,
                ],
            ],
        ],
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['rows.1.section_id']]);

    expect(FortnightActivity::count())->toBe(0); // Row 0 rolled back cleanly!

    // 2. Atomic rollback on paid WorkforceFortnightPayment (row 0 valid, row 1 hits paid Q1 for worker 2)
    WorkforceFortnightPayment::create([
        'workforce_id' => $fx['workforce2']->id,
        'year' => 2026,
        'month' => 5,
        'fortnight_period' => 'Q1',
        'is_paid' => true,
    ]);

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'fortnight',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'rows' => [
                [
                    'workforce_id' => $fx['workforce1']->id,
                    'date' => '2026-05-10',
                    'section_id' => $fx['section']->id,
                    'corporal_id' => null,
                    'price' => 150,
                ],
                [
                    'workforce_id' => $fx['workforce2']->id,
                    'date' => '2026-05-10',
                    'section_id' => null,
                    'corporal_id' => $fx['corporal']->id,
                    'price' => 180,
                ],
            ],
        ],
    ])->assertStatus(422);

    expect(FortnightActivity::count())->toBe(0); // Entire batch rolled back cleanly!

    // 3. Valid 2-worker atomic save in unpaid Q2 period
    Event::fake([ModelChanged::class]);

    $okResp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'fortnight',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'rows' => [
                [
                    'workforce_id' => $fx['workforce1']->id,
                    'date' => '2026-05-20',
                    'section_id' => $fx['section']->id,
                    'corporal_id' => null,
                    'price' => 150,
                    'is_fixed_price' => false,
                ],
                [
                    'workforce_id' => $fx['workforce2']->id,
                    'date' => '2026-05-20',
                    'section_id' => null,
                    'corporal_id' => $fx['corporal']->id,
                    'price' => 180,
                    'is_fixed_price' => true,
                ],
            ],
        ],
    ])->assertStatus(201);

    expect($okResp->json('ok'))->toBeTrue()
        ->and($okResp->json('model'))->toBe('FortnightActivity')
        ->and($okResp->json('created_count'))->toBe(2)
        ->and($okResp->json('snackbar.color'))->toBe('#42A5F5')
        ->and(FortnightActivity::count())->toBe(2);

    $faEvents = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->filter(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'created')
        ->values();
    expect($faEvents)->toHaveCount(2);
    expect(array_map(fn ($c) => $c->name, $faEvents[0]->broadcastOn()))->toContain('private-workforce');

    expect(Notification::where('type', 'FortnightActivity')->where('user_id', $peerAuthorized->id)->count())->toBe(2)
        ->and(Notification::where('type', 'FortnightActivity')->where('user_id', $actor->id)->count())->toBe(0)
        ->and(Notification::where('type', 'FortnightActivity')->where('user_id', $peerUnauthorized->id)->count())->toBe(0);
});

it('3.5 saves supplier_invoices for linked uninvoiced charges AND standalone custom spare_part_items with HT/TVA/TTC, blocks closed FiscalYearClosing (403), broadcasts on private-supplier-invoices, and notifies only supplier_invoices.view peers', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('SupInvActor', ['ai_prompt.view', 'supplier_invoices.create', 'supplier_invoices.view']);
    $peerAuthorized = imgExtRoleUser('SupInvViewer', ['supplier_invoices.view']);
    $peerUnauthorized = imgExtRoleUser('ChargesOnlyPeer', ['charges.view']);

    Sanctum::actingAs($actor);

    $uninvoicedCharge = Charge::create([
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'allow_invoice' => true,
        'invoice_id' => null,
        'total_weight' => 500,
        'total_price' => 10000,
    ]);

    // 1. Linked uninvoiced charge_ids + 20% TVA
    Event::fake([ModelChanged::class]);

    $linkedResp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'supplier_invoices',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'supplier_id' => $fx['supplier']->id,
            'type_invoice' => 'local',
            'tracking_numbers' => ['FAC-SUP-IMG-001'],
            'tax_percentage' => 20,
            'charge_ids' => [$uninvoicedCharge->id],
        ],
    ])->assertStatus(201);

    $inv1Id = (int) $linkedResp->json('primary_record_id');
    $inv1 = SupplierInvoice::findOrFail($inv1Id);
    expect($linkedResp->json('ok'))->toBeTrue()
        ->and($linkedResp->json('model'))->toBe('SupplierInvoice')
        ->and($linkedResp->json('snackbar.color'))->toBe('#E65100')
        ->and((float) $inv1->subtotal_ht)->toBe(10000.0)
        ->and((float) $inv1->tva_amount)->toBe(2000.0)
        ->and((float) $inv1->total_ttc)->toBe(12000.0)
        ->and((int) $uninvoicedCharge->fresh()->invoice_id)->toBe($inv1Id);

    $supInvEvent = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'SupplierInvoice' && $e->action === 'created' && $e->recordId === $inv1Id);
    expect($supInvEvent)->not->toBeNull()
        ->and(array_map(fn ($c) => $c->name, $supInvEvent->broadcastOn()))->toContain('private-supplier-invoices');

    expect(Notification::where('type', 'SupplierInvoice')->where('user_id', $peerAuthorized->id)->count())->toBe(1)
        ->and(Notification::where('type', 'SupplierInvoice')->where('user_id', $actor->id)->count())->toBe(0)
        ->and(Notification::where('type', 'SupplierInvoice')->where('user_id', $peerUnauthorized->id)->count())->toBe(0);

    // 2. Standalone custom spare_part_items with record_stock_movement: false -> clean HT/TVA/TTC & 0 stock movements
    $standaloneResp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'supplier_invoices',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'supplier_id' => $fx['supplier']->id,
            'type_invoice' => 'local',
            'tracking_numbers' => ['FAC-SUP-CUSTOM-002'],
            'tax_percentage' => 20,
            'record_stock_movement' => false,
            'spare_part_items' => [
                [
                    'designation' => 'Courroie Compresseur Froid',
                    'quantity' => 2,
                    'unit_price' => 500,
                    'unit' => 'pcs',
                    'notes' => 'Extracted from invoice scan',
                ],
                [
                    'designation' => 'Huile Frigorifique 20L',
                    'quantity' => 1,
                    'unit_price' => 1500,
                    'unit' => 'pcs',
                ],
            ],
        ],
    ])->assertStatus(201);

    $inv2 = SupplierInvoice::findOrFail((int) $standaloneResp->json('primary_record_id'));
    expect((float) $inv2->subtotal_ht)->toBe(2500.0)
        ->and((float) $inv2->tva_amount)->toBe(500.0)
        ->and((float) $inv2->total_ttc)->toBe(3000.0)
        ->and(SparePartInvoiceItem::where('supplier_invoice_id', $inv2->id)->count())->toBe(2)
        ->and(SparePartMovement::count())->toBe(0);

    // 3. Closed FiscalYearClosing -> HTTP 403
    FiscalYearClosing::create([
        'year' => 2024,
        'closing_date' => '2024-12-31',
        'total_invoices' => 0,
        'total_payments' => 0,
        'carried_forward' => 0,
        'is_closed' => true,
    ]);

    $countBefore = SupplierInvoice::count();
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'supplier_invoices',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => '2024-06-15',
            'supplier_id' => $fx['supplier']->id,
            'type_invoice' => 'local',
            'tracking_numbers' => ['FAC-SUP-CLOSED-2024'],
            'spare_part_items' => [[
                'designation' => 'Closed FY Item',
                'quantity' => 1,
                'unit_price' => 100,
            ]],
        ],
    ])->assertStatus(403);

    expect(SupplierInvoice::count())->toBe($countBefore);
});

it('3.6 saves client_invoices with type_invoice=export column guard, linked shippings and custom spare_part_items, blocks closed ClientFiscalYearClosing (403), broadcasts on private-client-invoices, and notifies only client_invoices.view peers', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('CliInvActor', ['ai_prompt.view', 'client_invoices.create', 'client_invoices.view']);
    $peerAuthorized = imgExtRoleUser('CliInvViewer', ['client_invoices.view']);
    $peerUnauthorized = imgExtRoleUser('ChargesOnlyPeer', ['charges.view']);

    Sanctum::actingAs($actor);

    $uninvoicedShipping = Shipping::create([
        'date' => now()->toDateString(),
        'shipping_category_id' => $fx['shippingCategory']->id,
        'client_id' => $fx['client']->id,
        'direction' => 'export',
        'allow_invoice' => true,
        'invoice_id' => null,
        'total_weight' => 750,
        'total_price' => 15000,
    ]);

    Event::fake([ModelChanged::class]);

    $resp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'client_invoices',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'client_id' => $fx['client']->id,
            'type_invoice' => 'export', // Verifies Schema::hasColumn export guard does NOT throw SQL error!
            'tracking_numbers' => ['FAC-EXP-IMG-001'],
            'shipping_ids' => [$uninvoicedShipping->id],
            'record_stock_movement' => false,
            'spare_part_items' => [[
                'designation' => 'Frais Manutention Export',
                'quantity' => 1,
                'unit_price' => 2500,
                'unit' => 'pcs',
            ]],
        ],
    ])->assertStatus(201);

    $invId = (int) $resp->json('primary_record_id');
    $inv = ClientInvoice::findOrFail($invId);
    expect($resp->json('ok'))->toBeTrue()
        ->and($resp->json('model'))->toBe('ClientInvoice')
        ->and($resp->json('snackbar.color'))->toBe('#00838F')
        ->and($inv->type_invoice)->toBe('export')
        ->and((float) $inv->subtotal_ht)->toBe(17500.0)
        ->and((float) $inv->tax_percentage)->toBe(0.0)
        ->and((float) $inv->total_ttc)->toBe(17500.0)
        ->and((int) $uninvoicedShipping->fresh()->invoice_id)->toBe($invId)
        ->and(SparePartInvoiceItem::where('client_invoice_id', $invId)->count())->toBe(1)
        ->and(SparePartMovement::count())->toBe(0);

    $cliInvEvent = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'ClientInvoice' && $e->action === 'created' && $e->recordId === $invId);
    expect($cliInvEvent)->not->toBeNull()
        ->and(array_map(fn ($c) => $c->name, $cliInvEvent->broadcastOn()))->toContain('private-client-invoices');

    expect(Notification::where('type', 'ClientInvoice')->where('user_id', $peerAuthorized->id)->count())->toBe(1)
        ->and(Notification::where('type', 'ClientInvoice')->where('user_id', $actor->id)->count())->toBe(0)
        ->and(Notification::where('type', 'ClientInvoice')->where('user_id', $peerUnauthorized->id)->count())->toBe(0);

    // Closed ClientFiscalYearClosing -> HTTP 403
    ClientFiscalYearClosing::create([
        'year' => 2024,
        'closing_date' => '2024-12-31',
        'total_invoices' => 0,
        'total_payments' => 0,
        'carried_forward' => 0,
        'is_closed' => true,
    ]);

    $countBefore = ClientInvoice::count();
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'client_invoices',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => '2024-07-15',
            'client_id' => $fx['client']->id,
            'type_invoice' => 'local',
            'tracking_numbers' => ['FAC-CLI-CLOSED-2024'],
            'spare_part_items' => [[
                'designation' => 'Closed FY Item',
                'quantity' => 1,
                'unit_price' => 200,
            ]],
        ],
    ])->assertStatus(403);

    expect(ClientInvoice::count())->toBe($countBefore);
});

it('3.7 saves supplier_payments (Reglement Fournisseur), creates Notification with permission_key=supplier_invoices.settlement for settlement/view peers only, records AuditLog, and builds WebPush payload', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('SupPayActor', ['ai_prompt.view', 'supplier_invoices.settlement']);
    $peerSettlement = imgExtRoleUser('SupPaySettlementPeer', ['supplier_invoices.settlement']);
    $peerView = imgExtRoleUser('SupPayViewPeer', ['supplier_invoices.view']);
    $peerUnauthorized = imgExtRoleUser('ChargesOnlyPeer', ['charges.view']);

    Sanctum::actingAs($actor);
    Event::fake([ModelChanged::class]);

    $resp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'supplier_payments',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'supplier_id' => $fx['supplier']->id,
            'payment_type' => 'bank_transfer',
            'amount' => 4500.00,
            'reference' => 'VIR-SUP-2026-01',
            'bank_name' => 'Attijariwafa Bank',
            'notes' => 'Extracted from bank transfer receipt',
        ],
    ])->assertStatus(201);

    $paymentId = (int) $resp->json('primary_record_id');
    expect($resp->json('ok'))->toBeTrue()
        ->and($resp->json('model'))->toBe('SupplierPayment')
        ->and($resp->json('snackbar.color'))->toBe('#E65100')
        ->and(SupplierPayment::whereKey($paymentId)->exists())->toBeTrue();

    // ModelChanged broadcast on private-supplier-invoices
    $payEvent = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'SupplierPayment' && $e->action === 'created' && $e->recordId === $paymentId);
    expect($payEvent)->not->toBeNull()
        ->and(array_map(fn ($c) => $c->name, $payEvent->broadcastOn()))->toContain('private-supplier-invoices');

    // Notification created ONLY for peers with supplier_invoices.settlement OR supplier_invoices.view
    $notifSettlement = Notification::where('type', 'SupplierPayment')->where('user_id', $peerSettlement->id)->first();
    $notifView = Notification::where('type', 'SupplierPayment')->where('user_id', $peerView->id)->first();

    expect($notifSettlement)->not->toBeNull()
        ->and($notifSettlement->permission_key)->toBe('supplier_invoices.settlement')
        ->and((float) ($notifSettlement->data['amount'] ?? 0))->toBe(4500.0)
        ->and($notifSettlement->data['payment_type'] ?? null)->toBe('bank_transfer')
        ->and($notifView)->not->toBeNull()
        ->and($notifView->permission_key)->toBe('supplier_invoices.settlement')
        ->and(Notification::where('type', 'SupplierPayment')->where('user_id', $actor->id)->count())->toBe(0)
        ->and(Notification::where('type', 'SupplierPayment')->where('user_id', $peerUnauthorized->id)->count())->toBe(0);

    // AuditLog created
    expect(AuditLog::where('auditable_type', 'SupplierPayment')
        ->where('auditable_id', $paymentId)
        ->where('action', 'created')
        ->exists())->toBeTrue();

    // WebPushService::buildModelPayload resolves /supplier_invoice/supplier_settlement with amount & payment_type
    /** @var WebPushService $webPush */
    $webPush = app(WebPushService::class);
    $pushPayload = $webPush->buildModelPayload('SupplierPayment', 'created', $paymentId, $actor->name, [
        'amount' => 4500.00,
        'payment_type' => 'bank_transfer',
        'reference' => 'VIR-SUP-2026-01',
        'supplier' => $fx['supplier']->name,
    ]);
    expect($pushPayload['data']['url'] ?? null)->toBe('/supplier_invoice/supplier_settlement')
        ->and($pushPayload['body'])->toContain('4,500.00 MAD')
        ->and($pushPayload['body'])->toContain('Bank Transfer');
});

it('3.8 saves client_payments (Reglement Client), creates Notification with permission_key=client_invoices.settlement for settlement/view peers only, records AuditLog, and builds WebPush payload', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('CliPayActor', ['ai_prompt.view', 'client_invoices.settlement']);
    $peerSettlement = imgExtRoleUser('CliPaySettlementPeer', ['client_invoices.settlement']);
    $peerView = imgExtRoleUser('CliPayViewPeer', ['client_invoices.view']);
    $peerUnauthorized = imgExtRoleUser('ChargesOnlyPeer', ['charges.view']);

    Sanctum::actingAs($actor);
    Event::fake([ModelChanged::class]);

    $resp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'client_payments',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'client_id' => $fx['client']->id,
            'payment_type' => 'check',
            'amount' => 8250.50,
            'reference' => 'CHQ-CLI-2026-09',
            'bank_name' => 'BMCE Bank',
            'notes' => 'Extracted from scanned client check',
        ],
    ])->assertStatus(201);

    $paymentId = (int) $resp->json('primary_record_id');
    expect($resp->json('ok'))->toBeTrue()
        ->and($resp->json('model'))->toBe('ClientPayment')
        ->and($resp->json('snackbar.color'))->toBe('#00838F')
        ->and(ClientPayment::whereKey($paymentId)->exists())->toBeTrue();

    // ModelChanged broadcast on private-client-invoices
    $payEvent = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'ClientPayment' && $e->action === 'created' && $e->recordId === $paymentId);
    expect($payEvent)->not->toBeNull()
        ->and(array_map(fn ($c) => $c->name, $payEvent->broadcastOn()))->toContain('private-client-invoices');

    // Notification created ONLY for peers with client_invoices.settlement OR client_invoices.view
    $notifSettlement = Notification::where('type', 'ClientPayment')->where('user_id', $peerSettlement->id)->first();
    $notifView = Notification::where('type', 'ClientPayment')->where('user_id', $peerView->id)->first();

    expect($notifSettlement)->not->toBeNull()
        ->and($notifSettlement->permission_key)->toBe('client_invoices.settlement')
        ->and((float) ($notifSettlement->data['amount'] ?? 0))->toBe(8250.50)
        ->and($notifSettlement->data['payment_type'] ?? null)->toBe('check')
        ->and($notifView)->not->toBeNull()
        ->and($notifView->permission_key)->toBe('client_invoices.settlement')
        ->and(Notification::where('type', 'ClientPayment')->where('user_id', $actor->id)->count())->toBe(0)
        ->and(Notification::where('type', 'ClientPayment')->where('user_id', $peerUnauthorized->id)->count())->toBe(0);

    // AuditLog created
    expect(AuditLog::where('auditable_type', 'ClientPayment')
        ->where('auditable_id', $paymentId)
        ->where('action', 'created')
        ->exists())->toBeTrue();

    // WebPushService::buildModelPayload resolves /client_invoice/client_settlement with amount & payment_type
    /** @var WebPushService $webPush */
    $webPush = app(WebPushService::class);
    $pushPayload = $webPush->buildModelPayload('ClientPayment', 'created', $paymentId, $actor->name, [
        'amount' => 8250.50,
        'payment_type' => 'check',
        'reference' => 'CHQ-CLI-2026-09',
        'client' => $fx['client']->name,
    ]);
    expect($pushPayload['data']['url'] ?? null)->toBe('/client_invoice/client_settlement')
        ->and($pushPayload['body'])->toContain('8,250.50 MAD')
        ->and($pushPayload['body'])->toContain('Check');
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Duplicate-Save Protection (409 Conflict)
// ─────────────────────────────────────────────────────────────────────────────

it('4. returns HTTP 409 Conflict on duplicate save of the same draft_uuid or ai_message_id and creates zero duplicate records', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('DupSaveActor', ['ai_prompt.view', 'charges.create', 'charges.view']);
    Sanctum::actingAs($actor);

    $draftUuid = (string) Str::uuid();
    $conv = AiConversation::create([
        'user_id' => $actor->id,
        'title' => 'Duplicate guard',
        'model_id' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
        'last_message_at' => now(),
    ]);
    $draftMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $actor->id,
        'role' => 'assistant',
        'content' => 'Draft ready',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $draftUuid,
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);

    $formData = [
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'reception_tracking_number' => ['REC-DUP-001'],
        'details' => [[
            'detail_charge_category_id' => $fx['detailChargeCategory']->id,
            'article_description' => 'Sardine Congelée',
            'weight' => 100,
            'unit_price' => 12,
            'total_price' => 1200,
        ]],
    ];

    // 1st save succeeds (201)
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'ai_message_id' => $draftMsg->id,
        'form_data' => $formData,
    ])->assertStatus(201);
    expect(Charge::count())->toBe(1);

    // 2nd save with same draft_uuid + ai_message_id -> 409 Conflict, 0 duplicate records
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'ai_message_id' => $draftMsg->id,
        'form_data' => $formData,
    ])->assertStatus(409)
        ->assertJsonPath('ok', false);
    expect(Charge::count())->toBe(1);

    // 3rd save with same draft_uuid ONLY (cache guard) -> 409 Conflict
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'form_data' => $formData,
    ])->assertStatus(409)
        ->assertJsonPath('ok', false);
    expect(Charge::count())->toBe(1);

    // 4th save with swapped draft_uuid on same ai_message_id (persisted status='saved' guard, even after Cache::flush()) -> 409 Conflict
    Cache::flush();
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => (string) Str::uuid(),
        'ai_message_id' => $draftMsg->id,
        'form_data' => $formData,
    ])->assertStatus(409)
        ->assertJsonPath('ok', false);
    expect(Charge::count())->toBe(1);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Strict RBAC & Zero Super Admin Bypass
// ─────────────────────────────────────────────────────────────────────────────

it('5. enforces strict zero-bypass RBAC across Super Admin, inactive users, view-only AI users, cross-module saves, and cross-user attachment UUIDs', function () {
    $fx = imgExtSeedErpFixtures();

    // Seed a real PNG owned by a legitimate AI user for attachment tests
    $ownerUser = imgExtRoleUser('AttachmentOwner', ['ai_prompt.view', 'charges.create']);
    Sanctum::actingAs($ownerUser);
    $ownerUpload = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('owner-slip.png', imgExtMakePngBytes()),
    ])->assertStatus(201);
    $ownerImgUuid = (string) $ownerUpload->json('attachment.uuid');

    // ── 5a. Super Admin with role="Super Admin", is_super_admin=true, permissions=[] -> 403 on ALL 4 endpoints! ──
    $superAdminNoPerms = imgExtRoleUser('Super Admin', [], isSuperAdmin: true, isActive: true, exactRoleName: true);
    Sanctum::actingAs($superAdminNoPerms);

    $this->getJson('/api/ai/image-extract/modules')->assertStatus(403);
    $this->postJson('/api/ai/image-extract/analyze', [
        'attachment_uuids' => [$ownerImgUuid],
        'target_module' => 'charges',
    ])->assertStatus(403);
    $this->getJson('/api/ai/image-extract/options/charges')->assertStatus(403);
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'charge_category_id' => $fx['chargeCategory']->id,
            'details' => [[
                'detail_charge_category_id' => $fx['detailChargeCategory']->id,
                'weight' => 10,
            ]],
        ],
    ])->assertStatus(403);

    // Super Admin with ONLY ai_prompt.view STILL gets can_save=false and 403 on /options/charges & /save
    $superAdminAiOnly = imgExtRoleUser('Super Admin AI Only', ['ai_prompt.view'], isSuperAdmin: true, isActive: true);
    Sanctum::actingAs($superAdminAiOnly);

    $saModules = $this->getJson('/api/ai/image-extract/modules')->assertStatus(200);
    expect($saModules->json('modules'))->toHaveCount(8);
    foreach ($saModules->json('modules') as $mod) {
        expect($mod['can_save'])->toBeFalse()
            ->and($mod['can_view'])->toBeFalse();
    }
    $this->getJson('/api/ai/image-extract/options/charges')->assertStatus(403);
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'charge_category_id' => $fx['chargeCategory']->id,
            'details' => [[
                'detail_charge_category_id' => $fx['detailChargeCategory']->id,
                'weight' => 10,
            ]],
        ],
    ])->assertStatus(403);

    // ── 5b. Inactive user (is_active=false) WITH full permissions -> 403 on ALL 4 endpoints! ──
    $inactiveUser = imgExtRoleUser('InactiveAdmin', [
        'ai_prompt.view',
        'charges.view',
        'charges.create',
        'shippings.create',
    ], isSuperAdmin: false, isActive: false);
    Sanctum::actingAs($inactiveUser);

    $this->getJson('/api/ai/image-extract/modules')->assertStatus(403);
    $this->postJson('/api/ai/image-extract/analyze', [
        'attachment_uuids' => [$ownerImgUuid],
        'target_module' => 'charges',
    ])->assertStatus(403);
    $this->getJson('/api/ai/image-extract/options/charges')->assertStatus(403);
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'charge_category_id' => $fx['chargeCategory']->id,
            'details' => [[
                'detail_charge_category_id' => $fx['detailChargeCategory']->id,
                'weight' => 10,
            ]],
        ],
    ])->assertStatus(403);

    // ── 5c. User with ai_prompt.view ONLY (no charges.create) -> can_save=false + missing_permission_message on /analyze, 403 on /save & /options/charges ──
    $aiOnlyUser = imgExtRoleUser('AiPromptOnly', ['ai_prompt.view', 'ai.select_model']);
    Sanctum::actingAs($aiOnlyUser);

    $aiOnlyUpload = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('viewer-slip.png', imgExtMakePngBytes()),
    ])->assertStatus(201);
    $aiOnlyImgUuid = (string) $aiOnlyUpload->json('attachment.uuid');

    Cache::flush();
    imgExtBindMockLm(array_merge(
        imgExtDiscoveryResponses('custom/Vision-Model', true, true),
        [imgExtChatResponse((string) json_encode([
            'detected_module' => 'charges',
            'document_language' => 'en',
            'confidence' => 0.90,
            'summary' => 'Charge slip detected.',
            'header' => [
                'date' => now()->toDateString(),
                'supplier_name' => 'Armement Atlantique Dakhla',
            ],
            'details' => [[
                'article_name' => 'Frozen Sardine',
                'weight' => 250,
                'unit_price' => 15,
            ]],
        ]), 'custom/Vision-Model')]
    ));

    $aiOnlyAnalyze = $this->postJson('/api/ai/image-extract/analyze', [
        'attachment_uuids' => [$aiOnlyImgUuid],
        'target_module' => 'charges',
        'model' => 'custom/Vision-Model',
    ])->assertStatus(200);

    expect($aiOnlyAnalyze->json('ok'))->toBeTrue()
        ->and($aiOnlyAnalyze->json('draft.can_save'))->toBeFalse()
        ->and($aiOnlyAnalyze->json('draft.missing_permission_message'))->not->toBeEmpty()
        ->and($aiOnlyAnalyze->json('options'))->toBe([]) // Zero DB catalog leakage!
        ->and($aiOnlyAnalyze->json('draft.form_data.supplier_id'))->toBeNull(); // Zero ERP entity match leakage!

    $this->getJson('/api/ai/image-extract/options/charges')->assertStatus(403);
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'charge_category_id' => $fx['chargeCategory']->id,
            'details' => [[
                'detail_charge_category_id' => $fx['detailChargeCategory']->id,
                'weight' => 250,
            ]],
        ],
    ])->assertStatus(403);

    // ── 5d. User with ai_prompt.view + charges.create CANNOT save to shippings/supplier_payments (403) and cannot read another user's attachment UUID (422) ──
    $chargesOnlyUser = imgExtRoleUser('ChargesOnlyCreator', ['ai_prompt.view', 'ai.select_model', 'charges.create']);
    Sanctum::actingAs($chargesOnlyUser);

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'shippings',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'shipping_category_id' => $fx['shippingCategory']->id,
            'details' => [[
                'detail_shipping_category_id' => $fx['detailShippingCategory']->id,
                'weight' => 50,
            ]],
        ],
    ])->assertStatus(403);

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'supplier_payments',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'date' => now()->toDateString(),
            'supplier_id' => $fx['supplier']->id,
            'payment_type' => 'cash',
            'amount' => 1000,
        ],
    ])->assertStatus(403);

    // Cross-user attachment UUID rejected with 422
    $this->postJson('/api/ai/image-extract/analyze', [
        'attachment_uuids' => [$ownerImgUuid],
        'target_module' => 'charges',
        'model' => 'custom/Vision-Model',
    ])->assertStatus(422);

    expect(Charge::count())->toBe(0)
        ->and(Shipping::count())->toBe(0)
        ->and(SupplierPayment::count())->toBe(0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Stage 4–9 Invariants Untouched
// ─────────────────────────────────────────────────────────────────────────────

it('6. preserves Stage 4-9 AiMutationCatalogRegistry, AiToolRegistry, and AiProposalToolRegistry invariants untouched', function () {
    // 1. AiMutationCatalogRegistry::allowedModules() strictly unchanged
    expect(AiMutationCatalogRegistry::allowedModules())->toBe([
        'spare_parts',
        'charges',
        'production',
        'shippings',
        'data_entry',
        'trash',
    ]);

    // 2. AiToolRegistry count & read-only invariant unchanged (13 read-only tools)
    /** @var AiToolRegistry $toolRegistry */
    $toolRegistry = app(AiToolRegistry::class);
    $allTools = $toolRegistry->all();
    expect($allTools)->toHaveCount(13)
        ->and(array_keys($allTools))->toEqualCanonicalizing([
            'query_erp_database',
            'warehouse_stock_overview',
            'article_wap_history',
            'client_wap_analytics',
            'invoice_settlement_summary',
            'spare_parts_inventory',
            'analyze_spreadsheet',
            'inspect_attachment',
            'app_navigation',
            'render_ui_blueprint',
            'list_soft_deleted_records',
            'search_business_knowledge',
            'calculate_business_rule',
        ]);
    foreach ($allTools as $tool) {
        expect($tool->isReadOnly())->toBeTrue();
    }

    // 3. AiProposalToolRegistry count & keys strictly unchanged (6 allowlisted proposal tools)
    /** @var AiProposalToolRegistry $proposalRegistry */
    $proposalRegistry = app(AiProposalToolRegistry::class);
    expect($proposalRegistry->all())->toHaveCount(6)
        ->and(array_keys($proposalRegistry->all()))->toBe([
            'propose_spare_part_mutation',
            'propose_charge_mutation',
            'propose_production_mutation',
            'propose_shipping_mutation',
            'propose_data_entry_batch',
            'propose_trash_mutation',
        ]);

    // 4. ImageExtractionPermissionGuard exposes exactly the 8 locked ERP modules
    expect(ImageExtractionPermissionGuard::MODULE_KEYS)->toBe([
        'charges',
        'shippings',
        'production',
        'fortnight',
        'supplier_invoices',
        'client_invoices',
        'supplier_payments',
        'client_payments',
    ]);
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. FIX FIRST Regression Suites (Groups 1–8)
// ─────────────────────────────────────────────────────────────────────────────

it('7.1 rejects missing, null, blank, and invalid draft_uuid on /save with HTTP 422 and creates zero records', function () {
    $fx = imgExtSeedErpFixtures();
    $actor = imgExtRoleUser('DraftUuidActor', ['ai_prompt.view', 'charges.create', 'charges.view']);
    Sanctum::actingAs($actor);

    $formData = [
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'details' => [[
            'detail_charge_category_id' => $fx['detailChargeCategory']->id,
            'article_description' => 'Sardine',
            'weight' => 100,
            'unit_price' => 10,
            'total_price' => 1000,
        ]],
    ];

    // Missing draft_uuid
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'form_data' => $formData,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['draft_uuid']]);

    // Null draft_uuid
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => null,
        'form_data' => $formData,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['draft_uuid']]);

    // Blank draft_uuid
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => '   ',
        'form_data' => $formData,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['draft_uuid']]);

    // Non-UUID string
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => 'not-a-valid-uuid-123',
        'form_data' => $formData,
    ])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['draft_uuid']]);

    // Direct service defense-in-depth check
    /** @var ImageExtractionSaveService $saveService */
    $saveService = app(ImageExtractionSaveService::class);
    expect(fn () => $saveService->save($actor, 'charges', $formData, ['draft_uuid' => 'invalid-uuid']))
        ->toThrow(ValidationException::class);

    expect(Charge::count())->toBe(0)
        ->and(AiImageExtractionSave::count())->toBe(0);
});

it('7.2 enforces atomic DB unique-constraint idempotency on draft_uuid and ai_message_id across cache flushes and processing collisions', function () {
    $fx = imgExtSeedErpFixtures();
    $actor = imgExtRoleUser('AtomicIdempotencyActor', ['ai_prompt.view', 'charges.create', 'charges.view']);
    Sanctum::actingAs($actor);

    $formData = [
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'reception_tracking_number' => ['REC-ATOMIC-01'],
        'details' => [[
            'detail_charge_category_id' => $fx['detailChargeCategory']->id,
            'article_description' => 'Sardine',
            'weight' => 150,
            'unit_price' => 12,
            'total_price' => 1800,
        ]],
    ];

    // 1. Save same draft_uuid twice even after Cache::flush() -> 201 then 409 with action_payload
    $draftUuid = (string) Str::uuid();
    $first = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'form_data' => $formData,
    ])->assertStatus(201);
    $firstChargeId = (int) $first->json('primary_record_id');

    Cache::flush();

    $second = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'form_data' => $formData,
    ])->assertStatus(409)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('duplicate', true)
        ->assertJsonPath('action_payload.status', 'saved')
        ->assertJsonPath('action_payload.draft_uuid', $draftUuid);

    expect($second->json('action_payload.saved_records.0.id'))->toBe($firstChargeId)
        ->and(Charge::count())->toBe(1)
        ->and(AiImageExtractionSave::count())->toBe(1);

    // 2. Pre-existing 'processing' row for same draft_uuid -> 409 WITHOUT action_payload, 0 new records
    $processingDraftUuid = (string) Str::uuid();
    AiImageExtractionSave::create([
        'user_id' => $actor->id,
        'draft_uuid' => $processingDraftUuid,
        'ai_message_id' => null,
        'module' => 'charges',
        'status' => AiImageExtractionSave::STATUS_PROCESSING,
    ]);

    $procDraftResp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $processingDraftUuid,
        'form_data' => $formData,
    ])->assertStatus(409)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('duplicate', true)
        ->assertJsonMissingPath('action_payload');

    expect($procDraftResp->json('message'))->toContain('currently being saved')
        ->and(Charge::count())->toBe(1);

    // 3. Pre-existing 'processing' row for same ai_message_id -> 409 WITHOUT action_payload, 0 new records
    $conv = AiConversation::create([
        'user_id' => $actor->id,
        'title' => 'Concurrent worker test',
        'model_id' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
        'last_message_at' => now(),
    ]);
    $procMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $actor->id,
        'role' => 'assistant',
        'content' => 'Processing draft',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);
    AiImageExtractionSave::create([
        'user_id' => $actor->id,
        'draft_uuid' => (string) Str::uuid(),
        'ai_message_id' => $procMsg->id,
        'module' => 'charges',
        'status' => AiImageExtractionSave::STATUS_PROCESSING,
    ]);

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => (string) Str::uuid(),
        'ai_message_id' => $procMsg->id,
        'form_data' => $formData,
    ])->assertStatus(409)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('duplicate', true)
        ->assertJsonMissingPath('action_payload');

    expect(Charge::count())->toBe(1);

    // 4. Direct DB unique constraints reject duplicate draft_uuid and duplicate ai_message_id
    expect(fn () => AiImageExtractionSave::create([
        'user_id' => $actor->id,
        'draft_uuid' => $processingDraftUuid,
        'ai_message_id' => null,
        'module' => 'charges',
        'status' => AiImageExtractionSave::STATUS_PROCESSING,
    ]))->toThrow(QueryException::class);

    expect(fn () => AiImageExtractionSave::create([
        'user_id' => $actor->id,
        'draft_uuid' => (string) Str::uuid(),
        'ai_message_id' => $procMsg->id,
        'module' => 'charges',
        'status' => AiImageExtractionSave::STATUS_PROCESSING,
    ]))->toThrow(QueryException::class);
});

it('7.3 rolls back entire save transaction on simulated AiMessage failure, succeeds cleanly on retry, and reconciles drifted draft status on 409', function () {
    $fx = imgExtSeedErpFixtures();
    $actor = imgExtRoleUser('ConsistencyActor', ['ai_prompt.view', 'charges.create', 'charges.view']);
    $peer = imgExtRoleUser('ConsistencyPeer', ['charges.view']);
    Sanctum::actingAs($actor);

    $draftUuid = (string) Str::uuid();
    $conv = AiConversation::create([
        'user_id' => $actor->id,
        'title' => 'Consistency test',
        'model_id' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
        'last_message_at' => now(),
    ]);
    $draftMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $actor->id,
        'role' => 'assistant',
        'content' => 'Draft ready',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $draftUuid,
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);

    $formData = [
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'reception_tracking_number' => ['REC-RETRY-01'],
        'details' => [[
            'detail_charge_category_id' => $fx['detailChargeCategory']->id,
            'article_description' => 'Sardine Congelée',
            'stockable_type' => 'FishType',
            'stockable_id' => $fx['fishType']->id,
            'package_type_id' => $fx['packageType']->id,
            'nbr_box' => 10,
            'weight' => 200,
            'unit_price' => 20,
            'total_price' => 4000,
            'warehouse_id' => $fx['merchWarehouse']->id,
            'warehouse_operation' => 'stock_in',
            'entry_bon' => 'REC-RETRY-01',
        ]],
    ];

    // 1. Simulate AiMessage::saving throwing ONCE when marking draft as 'saved' inside transaction
    $throwOnce = true;
    AiMessage::saving(function (AiMessage $msg) use (&$throwOnce, $draftMsg): void {
        if (
            $throwOnce
            && (int) $msg->id === (int) $draftMsg->id
            && is_array($msg->action_payload)
            && ($msg->action_payload['status'] ?? null) === 'saved'
        ) {
            $throwOnce = false;
            throw new \RuntimeException('Simulated AiMessage save failure');
        }
    });

    Event::fake([ModelChanged::class]);
    $whVerBefore = WarehouseCacheService::getVersion();
    $kpiVerBefore = KpiCacheService::getVersion();

    $webPushMock = Mockery::mock(WebPushService::class);
    $webPushMock->shouldNotReceive('sendToUsers');
    $webPushMock->shouldNotReceive('sendModelChangePush');
    app()->instance(WebPushService::class, $webPushMock);

    try {
        $this->postJson('/api/ai/image-extract/save', [
            'module' => 'charges',
            'draft_uuid' => $draftUuid,
            'ai_message_id' => $draftMsg->id,
            'form_data' => $formData,
        ])->assertStatus(500);
    } finally {
        $throwOnce = false;
    }

    // Complete rollback verified: 0 ERP records, 0 ledger rows, 0 notifications/broadcasts/cache bumps
    expect(Charge::count())->toBe(0)
        ->and(DetailCharge::count())->toBe(0)
        ->and(WarehouseBalance::count())->toBe(0)
        ->and(StockLotMovement::count())->toBe(0)
        ->and(AiImageExtractionSave::count())->toBe(0)
        ->and(Notification::count())->toBe(0)
        ->and(AuditLog::count())->toBe(0)
        ->and(WarehouseCacheService::getVersion())->toBe($whVerBefore)
        ->and(KpiCacheService::getVersion())->toBe($kpiVerBefore)
        ->and($draftMsg->fresh()->action_payload['status'] ?? null)->toBe('draft');
    Event::assertNotDispatched(ModelChanged::class);

    // 2. Retry succeeds with exactly 1 ERP record and AiMessage marked 'saved'
    app()->forgetInstance(WebPushService::class);
    $retryResp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'ai_message_id' => $draftMsg->id,
        'form_data' => $formData,
    ])->assertStatus(201);

    $createdChargeId = (int) $retryResp->json('primary_record_id');
    expect(Charge::count())->toBe(1)
        ->and(AiImageExtractionSave::where('draft_uuid', $draftUuid)->where('status', 'saved')->count())->toBe(1)
        ->and($draftMsg->fresh()->action_payload['status'] ?? null)->toBe('saved')
        ->and(Notification::where('type', 'Charge')->where('user_id', $peer->id)->count())->toBe(1);

    // 3. Simulate committed ledger (status='saved') while AiMessage.action_payload drifted back to 'draft'
    $draftMsg->update([
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $draftUuid,
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);

    $reconcileResp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'ai_message_id' => $draftMsg->id,
        'form_data' => $formData,
    ])->assertStatus(409)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('duplicate', true)
        ->assertJsonPath('action_payload.status', 'saved');

    expect($reconcileResp->json('action_payload.saved_records.0.id'))->toBe($createdChargeId)
        ->and(Charge::count())->toBe(1)
        ->and($draftMsg->fresh()->action_payload['status'] ?? null)->toBe('saved');
});

it('7.4 enforces strict draft ownership across ai_message_id, draft_uuid (saved, unsaved, and trashed), and attachment_uuids while allowing expired user-owned attachments', function () {
    $fx = imgExtSeedErpFixtures();

    $userA = imgExtRoleUser('OwnerUserA', ['ai_prompt.view', 'charges.create', 'charges.view']);
    $userB = imgExtRoleUser('OtherUserB', ['ai_prompt.view', 'charges.create', 'charges.view']);

    // User A uploads an image and owns drafts
    Sanctum::actingAs($userA);
    $attUpload = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('user-a-slip.png', imgExtMakePngBytes()),
    ])->assertStatus(201);
    $userAAttUuid = (string) $attUpload->json('attachment.uuid');

    $convA = AiConversation::create([
        'user_id' => $userA->id,
        'title' => 'User A draft',
        'model_id' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
        'last_message_at' => now(),
    ]);

    $savedDraftUuidA = (string) Str::uuid();
    $unsavedDraftUuidA = (string) Str::uuid();
    $trashedDraftUuidA = (string) Str::uuid();

    $msgA = AiMessage::create([
        'conversation_id' => $convA->id,
        'user_id' => $userA->id,
        'role' => 'assistant',
        'content' => 'User A saved draft',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $savedDraftUuidA,
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);

    $unsavedMsgA = AiMessage::create([
        'conversation_id' => $convA->id,
        'user_id' => $userA->id,
        'role' => 'assistant',
        'content' => 'User A unsaved draft',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $unsavedDraftUuidA,
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);

    $trashedMsgA = AiMessage::create([
        'conversation_id' => $convA->id,
        'user_id' => $userA->id,
        'role' => 'assistant',
        'content' => 'User A trashed draft',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $trashedDraftUuidA,
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);
    $trashedMsgA->delete();

    $formData = [
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'reception_tracking_number' => ['REC-OWN-01'],
        'details' => [[
            'detail_charge_category_id' => $fx['detailChargeCategory']->id,
            'article_description' => 'Sardine',
            'weight' => 80,
            'unit_price' => 10,
            'total_price' => 800,
        ]],
    ];

    // User A saves savedDraftUuidA first
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $savedDraftUuidA,
        'ai_message_id' => $msgA->id,
        'attachment_uuids' => [$userAAttUuid],
        'form_data' => $formData,
    ])->assertStatus(201);
    expect(Charge::count())->toBe(1);

    // Switch to User B (who HAS ai_prompt.view + charges.create)
    Sanctum::actingAs($userB);

    // 1. User B submitting User A's ai_message_id -> 403
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => (string) Str::uuid(),
        'ai_message_id' => $unsavedMsgA->id,
        'form_data' => $formData,
    ])->assertStatus(403);

    // 2a. User B submitting User A's already-saved draft_uuid -> 403 (and no action_payload leak)
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $savedDraftUuidA,
        'form_data' => $formData,
    ])->assertStatus(403)
        ->assertJsonMissingPath('action_payload');

    // 2b. User B submitting User A's unsaved draft_uuid -> 403
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $unsavedDraftUuidA,
        'form_data' => $formData,
    ])->assertStatus(403);

    // 2c. User B submitting User A's soft-deleted draft_uuid -> 403
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $trashedDraftUuidA,
        'form_data' => $formData,
    ])->assertStatus(403);

    // 3. User B submitting User A's attachment_uuids -> 403
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => (string) Str::uuid(),
        'attachment_uuids' => [$userAAttUuid],
        'form_data' => $formData,
    ])->assertStatus(403);

    expect(Charge::count())->toBe(1);

    // 4. User A submitting own expired AND soft-deleted attachment_uuids -> succeeds 201 (no spurious 422)
    Sanctum::actingAs($userA);
    $attA = AiAttachment::where('uuid', $userAAttUuid)->firstOrFail();
    $attA->update(['expires_at' => now()->subDays(2)]);
    $attA->delete();

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $unsavedDraftUuidA,
        'ai_message_id' => $unsavedMsgA->id,
        'attachment_uuids' => [$userAAttUuid],
        'form_data' => $formData,
    ])->assertStatus(201);

    expect(Charge::count())->toBe(2);
});

it('7.5 blocks replay of completed draft with modified module, modified form_data, or swapped draft_uuid on saved ai_message_id (HTTP 409)', function () {
    $fx = imgExtSeedErpFixtures();
    $actor = imgExtRoleUser('ReplayActor', ['ai_prompt.view', 'charges.create', 'shippings.create']);
    Sanctum::actingAs($actor);

    $draftUuid = (string) Str::uuid();
    $conv = AiConversation::create([
        'user_id' => $actor->id,
        'title' => 'Replay protection',
        'model_id' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
        'last_message_at' => now(),
    ]);
    $draftMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $actor->id,
        'role' => 'assistant',
        'content' => 'Draft',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $draftUuid,
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'ai_message_id' => $draftMsg->id,
        'form_data' => [
            'date' => now()->toDateString(),
            'charge_category_id' => $fx['chargeCategory']->id,
            'supplier_id' => $fx['supplier']->id,
            'reception_tracking_number' => ['REC-REPLAY-1'],
            'details' => [[
                'detail_charge_category_id' => $fx['detailChargeCategory']->id,
                'article_description' => 'Sardine',
                'weight' => 100,
                'unit_price' => 15,
                'total_price' => 1500,
            ]],
        ],
    ])->assertStatus(201);

    // 1. Replay same draft_uuid with modified module ('shippings') -> 409
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'shippings',
        'draft_uuid' => $draftUuid,
        'ai_message_id' => $draftMsg->id,
        'form_data' => [
            'date' => now()->toDateString(),
            'shipping_category_id' => $fx['shippingCategory']->id,
            'client_id' => $fx['client']->id,
            'direction' => 'local',
            'details' => [[
                'detail_shipping_category_id' => $fx['detailShippingCategory']->id,
                'article_description' => 'Modified shipping',
                'weight' => 50,
                'unit_price' => 20,
                'total_price' => 1000,
            ]],
        ],
    ])->assertStatus(409)
        ->assertJsonPath('duplicate', true);

    // 2. Replay same draft_uuid with modified form_data -> 409
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'form_data' => [
            'date' => now()->toDateString(),
            'charge_category_id' => $fx['chargeCategory']->id,
            'supplier_id' => $fx['supplier']->id,
            'reception_tracking_number' => ['REC-REPLAY-MUTATED'],
            'details' => [[
                'detail_charge_category_id' => $fx['detailChargeCategory']->id,
                'article_description' => 'Mutated Fish',
                'weight' => 9999,
                'unit_price' => 99,
                'total_price' => 989901,
            ]],
        ],
    ])->assertStatus(409)
        ->assertJsonPath('duplicate', true);

    // 3. Replay saved ai_message_id with swapped new draft_uuid -> 409
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => (string) Str::uuid(),
        'ai_message_id' => $draftMsg->id,
        'form_data' => [
            'date' => now()->toDateString(),
            'charge_category_id' => $fx['chargeCategory']->id,
            'supplier_id' => $fx['supplier']->id,
            'reception_tracking_number' => ['REC-REPLAY-SWAP'],
            'details' => [[
                'detail_charge_category_id' => $fx['detailChargeCategory']->id,
                'article_description' => 'Swapped UUID',
                'weight' => 50,
                'unit_price' => 10,
                'total_price' => 500,
            ]],
        ],
    ])->assertStatus(409)
        ->assertJsonPath('duplicate', true);

    expect(Charge::count())->toBe(1)
        ->and(Shipping::count())->toBe(0);
});

it('7.6 denies save with HTTP 403 when charges.create permission is revoked or user is deactivated between extraction and save', function () {
    $fx = imgExtSeedErpFixtures();
    $user = imgExtRoleUser('RevocableUser', ['ai_prompt.view', 'ai.select_model', 'charges.create', 'charges.view']);
    Sanctum::actingAs($user);

    $upload = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('revoke-slip.png', imgExtMakePngBytes()),
    ])->assertStatus(201);
    $imgUuid = (string) $upload->json('attachment.uuid');

    imgExtBindMockLm(array_merge(
        imgExtDiscoveryResponses('custom/Vision-Model', true, true),
        [imgExtChatResponse((string) json_encode([
            'detected_module' => 'charges',
            'document_language' => 'en',
            'confidence' => 0.95,
            'summary' => 'Charge slip',
            'header' => [
                'date' => now()->toDateString(),
                'category_name' => 'Réception Poisson',
                'supplier_name' => 'Armement Atlantique Dakhla',
            ],
            'details' => [[
                'detail_category_name' => 'Poisson Entrant',
                'article_name' => 'Frozen Sardine',
                'weight' => 100,
                'unit_price' => 15,
            ]],
        ]), 'custom/Vision-Model')]
    ));

    $analyze = $this->postJson('/api/ai/image-extract/analyze', [
        'attachment_uuids' => [$imgUuid],
        'target_module' => 'charges',
        'model' => 'custom/Vision-Model',
    ])->assertStatus(200);

    $draftUuid = (string) $analyze->json('draft.draft_uuid');
    expect($analyze->json('draft.can_save'))->toBeTrue()
        ->and(Str::isUuid($draftUuid))->toBeTrue();

    $formData = [
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'details' => [[
            'detail_charge_category_id' => $fx['detailChargeCategory']->id,
            'article_description' => 'Sardine',
            'weight' => 100,
            'unit_price' => 15,
            'total_price' => 1500,
        ]],
    ];

    // 1. Revoke charges.create in DB before /save -> 403, 0 records
    $user->role->update(['permissions' => ['ai_prompt.view', 'charges.view']]);

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'attachment_uuids' => [$imgUuid],
        'form_data' => $formData,
    ])->assertStatus(403);

    expect(Charge::count())->toBe(0)
        ->and(AiImageExtractionSave::count())->toBe(0);

    // 2. Restore permission, then deactivate user -> 403, 0 records
    $user->role->update(['permissions' => ['ai_prompt.view', 'charges.create', 'charges.view']]);
    $user->update(['is_active' => false]);

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => $draftUuid,
        'attachment_uuids' => [$imgUuid],
        'form_data' => $formData,
    ])->assertStatus(403);

    expect(Charge::count())->toBe(0);
});

it('7.7 emits ZERO ModelChanged (incl. StockLotMovement & FEC AccountingEntry), Notification, WebPush, or cache version bumps on rolled-back saves', function () {
    $fx = imgExtSeedErpFixtures();

    $actor = imgExtRoleUser('RollbackTimingActor', [
        'ai_prompt.view',
        'workforce.create',
        'workforce.view',
        'shippings.create',
        'shippings.view',
        'supplier_invoices.create',
        'supplier_invoices.view',
    ]);
    $peer = imgExtRoleUser('RollbackTimingPeer', [
        'workforce.view',
        'shippings.view',
        'supplier_invoices.view',
        'warehouses.view',
    ]);
    Sanctum::actingAs($actor);

    $openLot = WarehouseBalance::create([
        'warehouse_id' => $fx['merchWarehouse']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fx['fishType']->id,
        'entry_bon' => 'LOT-TIMING-01',
        'reception_tracking_number' => 'LOT-TIMING-01',
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->toDateString(),
        'total_weight' => 500.0,
        'remaining_weight' => 500.0,
        'package_count' => 25,
        'unit_price' => 20.0,
        'total_price' => 10000.0,
        'is_finished' => false,
    ]);

    $uninvoicedCharge = Charge::create([
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'allow_invoice' => true,
        'invoice_id' => null,
        'total_weight' => 300,
        'total_price' => 6000,
    ]);

    $conv = AiConversation::create([
        'user_id' => $actor->id,
        'title' => 'Timing verification',
        'model_id' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
        'last_message_at' => now(),
    ]);

    $webPushMock = Mockery::mock(WebPushService::class);
    $webPushMock->shouldNotReceive('sendToUsers');
    $webPushMock->shouldNotReceive('sendModelChangePush');
    app()->instance(WebPushService::class, $webPushMock);

    // ── 7.7a. Fortnight batch row 2 failure (row 1 succeeds then row 2 fails XOR) -> 0 side effects ──
    Event::fake([ModelChanged::class]);
    $whVer0 = WarehouseCacheService::getVersion();
    $kpiVer0 = KpiCacheService::getVersion();

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'fortnight',
        'draft_uuid' => (string) Str::uuid(),
        'form_data' => [
            'rows' => [
                [
                    'workforce_id' => $fx['workforce1']->id,
                    'date' => '2026-06-05',
                    'section_id' => $fx['section']->id,
                    'corporal_id' => null,
                    'price' => 150,
                ],
                [
                    'workforce_id' => $fx['workforce2']->id,
                    'date' => '2026-06-05',
                    'section_id' => $fx['section']->id,
                    'corporal_id' => $fx['corporal']->id,
                    'price' => 180,
                ],
            ],
        ],
    ])->assertStatus(422);

    expect(FortnightActivity::count())->toBe(0)
        ->and(Notification::count())->toBe(0)
        ->and(AuditLog::count())->toBe(0)
        ->and(WarehouseCacheService::getVersion())->toBe($whVer0)
        ->and(KpiCacheService::getVersion())->toBe($kpiVer0);
    Event::assertNotDispatched(ModelChanged::class);

    // ── 7.7b. Shipping stock_out + StockLotMovement rolled back on simulated AiMessage failure -> 0 side effects ──
    $shipDraftUuid = (string) Str::uuid();
    $shipMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $actor->id,
        'role' => 'assistant',
        'content' => 'Shipping draft',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $shipDraftUuid,
            'status' => 'draft',
            'module' => 'shippings',
        ],
    ]);

    $throwShipOnce = true;
    AiMessage::saving(function (AiMessage $msg) use (&$throwShipOnce, $shipMsg): void {
        if ($throwShipOnce && (int) $msg->id === (int) $shipMsg->id && ($msg->action_payload['status'] ?? null) === 'saved') {
            $throwShipOnce = false;
            throw new \RuntimeException('Simulated shipping AiMessage failure');
        }
    });

    Event::fake([ModelChanged::class]);
    $whVer1 = WarehouseCacheService::getVersion();
    $kpiVer1 = KpiCacheService::getVersion();

    try {
        $this->postJson('/api/ai/image-extract/save', [
            'module' => 'shippings',
            'draft_uuid' => $shipDraftUuid,
            'ai_message_id' => $shipMsg->id,
            'form_data' => [
                'date' => now()->toDateString(),
                'shipping_category_id' => $fx['shippingCategory']->id,
                'client_id' => $fx['client']->id,
                'direction' => 'local',
                'shipping_tracking_number' => ['BL-ROLLBACK-01'],
                'details' => [[
                    'detail_shipping_category_id' => $fx['detailShippingCategory']->id,
                    'article_description' => 'Sardine Congelée',
                    'stockable_type' => 'FishType',
                    'stockable_id' => $fx['fishType']->id,
                    'package_type_id' => $fx['packageType']->id,
                    'nbr_box' => 5,
                    'weight' => 100,
                    'unit_price' => 30,
                    'total_price' => 3000,
                    'warehouse_id' => $fx['merchWarehouse']->id,
                    'warehouse_operation' => 'stock_out',
                    'selected_balance_id' => $openLot->id,
                ]],
            ],
        ])->assertStatus(500);
    } finally {
        $throwShipOnce = false;
    }

    expect(Shipping::count())->toBe(0)
        ->and(StockLotMovement::count())->toBe(0)
        ->and((float) $openLot->fresh()->remaining_weight)->toBe(500.0)
        ->and(Notification::count())->toBe(0)
        ->and(AuditLog::count())->toBe(0)
        ->and(WarehouseCacheService::getVersion())->toBe($whVer1)
        ->and(KpiCacheService::getVersion())->toBe($kpiVer1);
    Event::assertNotDispatched(ModelChanged::class);

    // ── 7.7c. SupplierInvoice + FEC AccountingEntry broadcast rolled back on simulated AiMessage failure -> 0 side effects ──
    $invDraftUuid = (string) Str::uuid();
    $invMsg = AiMessage::create([
        'conversation_id' => $conv->id,
        'user_id' => $actor->id,
        'role' => 'assistant',
        'content' => 'SupplierInvoice draft',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $invDraftUuid,
            'status' => 'draft',
            'module' => 'supplier_invoices',
        ],
    ]);

    $fecMock = Mockery::mock(AccountingAutoPostingService::class);
    $fecMock->shouldReceive('postSupplierInvoice')->once()->andReturn([
        'status' => 'created',
        'entry' => [
            'fiscal_year' => (int) date('Y'),
            'entry_number' => 909,
            'journal_code' => 'AC',
            'status' => 'draft',
        ],
    ]);
    app()->instance(AccountingAutoPostingService::class, $fecMock);

    $throwInvOnce = true;
    AiMessage::saving(function (AiMessage $msg) use (&$throwInvOnce, $invMsg): void {
        if ($throwInvOnce && (int) $msg->id === (int) $invMsg->id && ($msg->action_payload['status'] ?? null) === 'saved') {
            $throwInvOnce = false;
            throw new \RuntimeException('Simulated invoice AiMessage failure');
        }
    });

    Event::fake([ModelChanged::class]);
    $whVer2 = WarehouseCacheService::getVersion();
    $kpiVer2 = KpiCacheService::getVersion();

    try {
        $this->postJson('/api/ai/image-extract/save', [
            'module' => 'supplier_invoices',
            'draft_uuid' => $invDraftUuid,
            'ai_message_id' => $invMsg->id,
            'form_data' => [
                'date' => now()->toDateString(),
                'supplier_id' => $fx['supplier']->id,
                'type_invoice' => 'local',
                'tracking_numbers' => ['FAC-ROLLBACK-909'],
                'tax_percentage' => 20,
                'charge_ids' => [$uninvoicedCharge->id],
            ],
        ])->assertStatus(500);
    } finally {
        $throwInvOnce = false;
    }

    expect(SupplierInvoice::count())->toBe(0)
        ->and($uninvoicedCharge->fresh()->invoice_id)->toBeNull()
        ->and(Notification::where('user_id', $peer->id)->count())->toBe(0)
        ->and(AuditLog::count())->toBe(0)
        ->and(WarehouseCacheService::getVersion())->toBe($whVer2)
        ->and(KpiCacheService::getVersion())->toBe($kpiVer2);
    Event::assertNotDispatched(ModelChanged::class);
});

it('7.8 rejects oversized, corrupt, SVG/PHP disguised uploads, enforces 401/403/404 attachment access control, and stores files privately without path leakage', function () {
    Storage::fake('public');

    // 1. Unauthenticated upload & preview -> 401
    $fakeUuid = (string) Str::uuid();
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('anon.png', imgExtMakePngBytes()),
    ])->assertStatus(401);
    $this->getJson("/api/ai/attachments/{$fakeUuid}/preview")->assertStatus(401);

    // 2. Authenticated user WITHOUT ai_prompt.view -> 403
    $noAiUser = imgExtRoleUser('NoAiPermUser', ['charges.create']);
    Sanctum::actingAs($noAiUser);
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('noai.png', imgExtMakePngBytes()),
    ])->assertStatus(403);
    $this->getJson("/api/ai/attachments/{$fakeUuid}/preview")->assertStatus(403);

    // 3. Authorized user uploads unsafe / invalid payloads -> 422
    $owner = imgExtRoleUser('ImgSecurityOwner', ['ai_prompt.view', 'ai.select_model', 'charges.create']);
    $otherAiUser = imgExtRoleUser('ImgSecurityOther', ['ai_prompt.view']);
    Sanctum::actingAs($owner);

    // >10 MB oversized upload (10241 KB > 10 MB) -> 422
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->create('oversized.png', 10241, 'image/png'),
    ])->assertStatus(422);

    // Malformed / corrupt PNG bytes -> 422
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('corrupt.png', "\x89PNG\r\n\x1a\nCORRUPT_DATA"),
    ])->assertStatus(422);

    // Disguised PHP upload (.php and .png containing PHP) -> 422
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('shell.php', '<?php echo "evil"; ?>'),
    ])->assertStatus(422);
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('disguised.png', '<?php phpinfo(); ?>'),
    ])->assertStatus(422);

    // Blocked SVG upload -> 422
    $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('xss.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
    ])->assertStatus(422);

    expect(AiAttachment::count())->toBe(0);

    // 4. Valid upload stored privately on 'local' disk, NOT on 'public' disk, and never leaks internal paths
    $uploadResp = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('valid-bon.png', imgExtMakePngBytes()),
    ])->assertStatus(201);

    $imgUuid = (string) $uploadResp->json('attachment.uuid');
    $attachment = AiAttachment::where('uuid', $imgUuid)->firstOrFail();

    expect($attachment->storage_disk)->toBe('local')
        ->and(Storage::disk('local')->exists($attachment->storage_path))->toBeTrue()
        ->and(Storage::disk('public')->exists($attachment->storage_path))->toBeFalse();

    $uploadJson = (string) json_encode($uploadResp->json());
    expect($uploadJson)->not->toContain('storage_path')
        ->not->toContain('storage_disk')
        ->not->toContain('/storage/');

    $showResp = $this->getJson("/api/ai/attachments/{$imgUuid}")->assertStatus(200);
    $showJson = (string) json_encode($showResp->json());
    expect($showJson)->not->toContain('storage_path')
        ->not->toContain('storage_disk')
        ->not->toContain('/storage/');

    // Owner preview & download succeed (200)
    $this->get("/api/ai/attachments/{$imgUuid}/preview")->assertStatus(200);
    $this->get("/api/ai/attachments/{$imgUuid}/download")->assertStatus(200);

    // 5. Cross-user show / preview / download -> 404
    Sanctum::actingAs($otherAiUser);
    $this->getJson("/api/ai/attachments/{$imgUuid}")->assertStatus(404);
    $this->getJson("/api/ai/attachments/{$imgUuid}/preview")->assertStatus(404);
    $this->getJson("/api/ai/attachments/{$imgUuid}/download")->assertStatus(404);
});

it('7.9 normalizes uppercase/mixed-case draft_uuid and attachment_uuids across ownership, persistence, and 409 replay checks', function () {
    $fx = imgExtSeedErpFixtures();

    $userA = imgExtRoleUser('CaseNormUserA', ['ai_prompt.view', 'charges.create', 'charges.view']);
    $userB = imgExtRoleUser('CaseNormUserB', ['ai_prompt.view', 'charges.create', 'charges.view']);

    Sanctum::actingAs($userA);
    $attUpload = $this->postJson('/api/ai/attachments', [
        'file' => UploadedFile::fake()->createWithContent('case-uuid-slip.png', imgExtMakePngBytes()),
    ])->assertStatus(201);
    $userAAttUuid = strtolower((string) $attUpload->json('attachment.uuid'));

    $convA = AiConversation::create([
        'user_id' => $userA->id,
        'title' => 'Case UUID draft',
        'model_id' => 'custom/Vision-Model',
        'thinking_mode' => 'off',
        'last_message_at' => now(),
    ]);

    $draftUuidLower = strtolower((string) Str::uuid());
    $msgA = AiMessage::create([
        'conversation_id' => $convA->id,
        'user_id' => $userA->id,
        'role' => 'assistant',
        'content' => 'Draft A',
        'action_payload' => [
            'kind' => 'image_extraction_draft',
            'draft_uuid' => $draftUuidLower,
            'status' => 'draft',
            'module' => 'charges',
        ],
    ]);

    $formData = [
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'reception_tracking_number' => ['REC-CASE-01'],
        'details' => [[
            'detail_charge_category_id' => $fx['detailChargeCategory']->id,
            'article_description' => 'Sardine',
            'weight' => 120,
            'unit_price' => 15,
            'total_price' => 1800,
        ]],
    ];

    // 1. User B submitting strtoupper($userADraftUuid) on unsaved draft AND strtoupper($userAAttachmentUuid) -> 403
    Sanctum::actingAs($userB);
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => strtoupper($draftUuidLower),
        'form_data' => $formData,
    ])->assertStatus(403);

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => strtoupper((string) Str::uuid()),
        'attachment_uuids' => [strtoupper($userAAttUuid)],
        'form_data' => $formData,
    ])->assertStatus(403);

    expect(Charge::count())->toBe(0);

    // 2. User A saving unsaved AiMessage draft with strtoupper($draftUuid) -> 201 and stores canonical lowercase draft_uuid
    Sanctum::actingAs($userA);
    $saveResp = $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => strtoupper($draftUuidLower),
        'ai_message_id' => $msgA->id,
        'attachment_uuids' => [strtoupper($userAAttUuid)],
        'form_data' => $formData,
    ])->assertStatus(201);

    $ledgerRow = AiImageExtractionSave::where('draft_uuid', $draftUuidLower)->first();
    expect($saveResp->json('ok'))->toBeTrue()
        ->and($ledgerRow)->not->toBeNull()
        ->and($ledgerRow->draft_uuid)->toBe($draftUuidLower)
        ->and($ledgerRow->status)->toBe(AiImageExtractionSave::STATUS_SAVED)
        ->and(Charge::count())->toBe(1);

    // 3. User B submitting strtoupper($draftUuid) on already-saved draft -> 403 (no payload leak)
    Sanctum::actingAs($userB);
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => strtoupper($draftUuidLower),
        'form_data' => $formData,
    ])->assertStatus(403)
        ->assertJsonMissingPath('action_payload');

    // 4. User A replaying strtoupper($draftUuid) (without and with ai_message_id) -> 409, 0 duplicates
    Sanctum::actingAs($userA);
    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => strtoupper($draftUuidLower),
        'form_data' => $formData,
    ])->assertStatus(409)
        ->assertJsonPath('duplicate', true)
        ->assertJsonPath('action_payload.status', 'saved');

    $this->postJson('/api/ai/image-extract/save', [
        'module' => 'charges',
        'draft_uuid' => strtoupper($draftUuidLower),
        'ai_message_id' => $msgA->id,
        'form_data' => $formData,
    ])->assertStatus(409)
        ->assertJsonPath('duplicate', true);

    expect(Charge::count())->toBe(1);
});

it('7.10 recovers cleanly from real QueryException unique-constraint collision via lockForUpdate lookup returning 409 or 403 without 500 or duplicate writes', function () {
    $fx = imgExtSeedErpFixtures();

    $userA = imgExtRoleUser('RaceActorA', ['ai_prompt.view', 'charges.create', 'charges.view']);
    $userB = imgExtRoleUser('RaceActorB', ['ai_prompt.view', 'charges.create', 'charges.view']);

    $formData = [
        'date' => now()->toDateString(),
        'charge_category_id' => $fx['chargeCategory']->id,
        'supplier_id' => $fx['supplier']->id,
        'reception_tracking_number' => ['REC-RACE-01'],
        'details' => [[
            'detail_charge_category_id' => $fx['detailChargeCategory']->id,
            'article_description' => 'Sardine',
            'weight' => 100,
            'unit_price' => 12,
            'total_price' => 1200,
        ]],
    ];

    $raceMode = null;
    $winningPayload = [
        'kind' => 'image_extraction_draft',
        'status' => 'saved',
        'module' => 'charges',
        'saved_records' => [['id' => 999, 'label' => 'Charge #999', 'summary' => '100 kg']],
    ];

    AiImageExtractionSave::creating(function (AiImageExtractionSave $model) use (&$raceMode, $userA, $userB, $winningPayload): void {
        if ($raceMode === 'same_user_saved') {
            $raceMode = null;
            DB::table('ai_image_extraction_saves')->insert([
                'user_id' => $userA->id,
                'draft_uuid' => $model->draft_uuid,
                'ai_message_id' => null,
                'module' => 'charges',
                'status' => AiImageExtractionSave::STATUS_SAVED,
                'primary_record_id' => 999,
                'saved_records' => json_encode($winningPayload['saved_records']),
                'action_payload' => json_encode(array_merge($winningPayload, ['draft_uuid' => $model->draft_uuid])),
                'saved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } elseif ($raceMode === 'foreign_user_saved') {
            $raceMode = null;
            DB::table('ai_image_extraction_saves')->insert([
                'user_id' => $userB->id,
                'draft_uuid' => $model->draft_uuid,
                'ai_message_id' => null,
                'module' => 'charges',
                'status' => AiImageExtractionSave::STATUS_SAVED,
                'primary_record_id' => 1000,
                'saved_records' => json_encode($winningPayload['saved_records']),
                'action_payload' => json_encode(array_merge($winningPayload, ['draft_uuid' => $model->draft_uuid])),
                'saved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    });

    // Listen to executed SQL queries to verify collision recovery lookup inspects ai_image_extraction_saves cleanly
    $capturedSql = [];
    DB::listen(function ($query) use (&$capturedSql): void {
        $capturedSql[] = [
            'sql' => $query->sql,
            'bindings' => $query->bindings,
        ];
    });

    // 1. Same-user winning row inserted right before INSERT -> real SQLite UNIQUE QueryException -> 409 with action_payload
    Sanctum::actingAs($userA);
    $raceDraftA = strtolower((string) Str::uuid());
    $raceMode = 'same_user_saved';

    try {
        $respA = $this->postJson('/api/ai/image-extract/save', [
            'module' => 'charges',
            'draft_uuid' => $raceDraftA,
            'form_data' => $formData,
        ])->assertStatus(409)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('action_payload.status', 'saved')
            ->assertJsonPath('action_payload.saved_records.0.id', 999);
    } finally {
        $raceMode = null;
    }

    $collisionSelect = collect($capturedSql)->first(
        fn (array $q): bool => str_contains(strtolower($q['sql']), 'select')
            && str_contains(strtolower($q['sql']), 'ai_image_extraction_saves')
            && in_array($raceDraftA, array_map('strval', $q['bindings']), true)
    );
    expect($collisionSelect)->not->toBeNull()
        ->and(Charge::count())->toBe(0);

    // 2. Foreign-user winning row inserted right before INSERT -> real SQLite UNIQUE QueryException -> 403 without payload leak
    $raceDraftForeign = strtolower((string) Str::uuid());
    $raceMode = 'foreign_user_saved';

    try {
        $this->postJson('/api/ai/image-extract/save', [
            'module' => 'charges',
            'draft_uuid' => $raceDraftForeign,
            'form_data' => $formData,
        ])->assertStatus(403)
            ->assertJsonMissingPath('action_payload');
    } finally {
        $raceMode = null;
    }

    expect(Charge::count())->toBe(0);
});
