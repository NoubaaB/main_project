<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use App\Observers\ModelChangeObserver;
use App\Support\TransactionAfterCommit;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\Ai\UnslothClient::class);
        $this->app->singleton(\App\Services\Ai\Voice\AiVoiceAudioValidator::class);
        $this->app->singleton(\App\Services\Ai\Voice\AiVoiceTranscriptNormalizer::class);
        $this->app->singleton(\App\Services\Ai\Voice\AiVoiceSttClient::class);
        $this->app->singleton(\App\Services\Ai\Multimodal\AiFileIngestService::class);
        $this->app->singleton(\App\Services\Ai\Export\AiTabularExportService::class);
        $this->app->singleton(\App\Services\Ai\Agent\AiSegmentPermissionGuard::class);
        $this->app->singleton(\App\Services\Ai\Agent\AiPermissionGuard::class);
        $this->app->singleton(\App\Services\Ai\Agent\AiToolExecutionLogger::class);
        $this->app->singleton(\App\Services\Ai\Agent\AiToolRegistry::class, function ($app) {
            $registry = new \App\Services\Ai\Agent\AiToolRegistry(
                $app->make(\App\Services\Ai\Agent\AiPermissionGuard::class)
            );

            $readOnlyToolClasses = [
                \App\Services\Ai\Tools\SearchBusinessKnowledgeTool::class,
                \App\Services\Ai\Tools\CalculateBusinessRuleTool::class,
                \App\Services\Ai\Tools\QueryErpDatabaseTool::class,
                \App\Services\Ai\Tools\WarehouseStockOverviewTool::class,
                \App\Services\Ai\Tools\ArticleWapHistoryTool::class,
                \App\Services\Ai\Tools\ClientWapAnalyticsTool::class,
                \App\Services\Ai\Tools\InvoiceSettlementSummaryTool::class,
                \App\Services\Ai\Tools\SparePartsInventoryTool::class,
                \App\Services\Ai\Tools\AnalyzeSpreadsheetTool::class,
                \App\Services\Ai\Tools\InspectAttachmentTool::class,
                \App\Services\Ai\Tools\AppNavigationTool::class,
                \App\Services\Ai\Tools\RenderUiBlueprintTool::class,
                \App\Services\Ai\Tools\ListSoftDeletedRecordsTool::class,
            ];

            foreach ($readOnlyToolClasses as $toolClass) {
                if (class_exists($toolClass)) {
                    $registry->register($app->make($toolClass));
                }
            }

            return $registry;
        });
        $this->app->singleton(\App\Services\SpareParts\SparePartsDomainService::class);
        $this->app->singleton(\App\Services\Charges\ChargesDomainService::class);
        $this->app->singleton(\App\Services\Production\ProductionDomainService::class);
        $this->app->singleton(\App\Services\Shippings\ShippingsDomainService::class);
        $this->app->singleton(\App\Services\QualityControl\QualityEvaluationService::class);
        $this->app->singleton(\App\Services\Ai\Mutations\AiMutationPermissionGuard::class);
        $this->app->singleton(\App\Services\Ai\Mutations\AiMutationAuditService::class);
        $this->app->singleton(\App\Services\Ai\Mutations\AiMutationExecutionService::class);
        $this->app->singleton(\App\Services\Ai\Mutations\AiMutationProposalService::class);
        $this->app->singleton(\App\Services\Ai\DataEntry\DataEntryTableRegistry::class);
        $this->app->singleton(\App\Services\Ai\DataEntry\AiDataEntryImportParser::class);
        $this->app->singleton(\App\Services\Ai\DataEntry\AiDataEntryProposalBuilder::class);
        $this->app->singleton(\App\Services\Ai\DataEntry\AiDataEntryExecutionService::class);
        $this->app->singleton(\App\Services\Ai\Mutations\SparePartsProposalBuilder::class);
        $this->app->singleton(\App\Services\Ai\Mutations\ChargesProposalBuilder::class);
        $this->app->singleton(\App\Services\Ai\Mutations\ProductionProposalBuilder::class);
        $this->app->singleton(\App\Services\Ai\Mutations\ShippingsProposalBuilder::class);
        $this->app->singleton(\App\Services\Ai\Mutations\TrashDomainService::class);
        $this->app->singleton(\App\Services\Ai\Mutations\TrashProposalBuilder::class);
        $this->app->singleton(\App\Services\Ai\Mutations\AiProposalToolRegistry::class, function ($app) {
            $registry = new \App\Services\Ai\Mutations\AiProposalToolRegistry(
                $app->make(\App\Services\Ai\Mutations\AiMutationPermissionGuard::class),
                $app->make(\App\Services\Ai\Agent\AiPermissionGuard::class)
            );

            $registry->register($app->make(\App\Services\Ai\Tools\ProposeSparePartMutationTool::class));
            $registry->register($app->make(\App\Services\Ai\Tools\ProposeChargeMutationTool::class));
            $registry->register($app->make(\App\Services\Ai\Tools\ProposeProductionMutationTool::class));
            $registry->register($app->make(\App\Services\Ai\Tools\ProposeShippingMutationTool::class));
            $registry->register($app->make(\App\Services\Ai\Mutations\Tools\ProposeDataEntryBatchTool::class));
            $registry->register($app->make(\App\Services\Ai\Tools\ProposeTrashMutationTool::class));

            return $registry;
        });
        $this->app->singleton(\App\Services\Ai\Agent\AiAgentOrchestrator::class);
        $this->app->singleton(\App\Services\Ai\Proactive\AiProactivePermissionGuard::class);
        $this->app->singleton(\App\Services\Ai\Proactive\AiProactiveMonitorService::class);
        $this->app->singleton(\App\Services\Ai\Proactive\AiProactiveReportService::class);
        $this->app->singleton(\App\Services\Ai\Proactive\AiProactiveProposalHandoffService::class);
        $this->app->singleton(\App\Services\Ai\Proactive\ChangeIntelligence\AiChangeModuleRegistry::class);
        $this->app->singleton(\App\Services\Ai\Proactive\ChangeIntelligence\AiChangeSanitizer::class);
        $this->app->singleton(\App\Services\Ai\Proactive\ChangeIntelligence\AiChangeSignificanceEngine::class);
        $this->app->singleton(\App\Services\Ai\Proactive\ChangeIntelligence\AiChangeUnslothEvaluator::class);
        $this->app->singleton(\App\Services\Ai\Proactive\ChangeIntelligence\AiChangeCaptureService::class);
        $this->app->singleton(\App\Services\Ai\Proactive\ChangeIntelligence\AiChangeEvaluationService::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgePermissionGuard::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgeSourceRegistry::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\RuleAstValidator::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgeAuditService::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgeRuleService::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgeNoteService::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgeSearchService::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\SafeFormulaEvaluator::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgeDomainAggregator::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgeCalculatorService::class);
        $this->app->singleton(\App\Services\Ai\BusinessKnowledge\BusinessKnowledgeHgtReconciliationService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        TransactionAfterCommit::registerListeners();

        //
        Relation::enforceMorphMap([
            'GuanoType' => \App\Models\GuanoType::class,
            'FishType'  => \App\Models\FishType::class,
            'PackageType'  => \App\Models\PackageType::class,
            'Charge'  => \App\Models\Charge::class,
            'Shipping'  => \App\Models\Shipping::class,
            'Production'  => \App\Models\Production::class,
            'DetailCharge'  => \App\Models\DetailCharge::class,
            'DetailShipping'  => \App\Models\DetailShipping::class,
            'DetailProduction'  => \App\Models\DetailProduction::class,
            'DetailProductionPackage'  => \App\Models\DetailProductionPackage::class,
            'DetailWarehouseTransfer'  => \App\Models\DetailWarehouseTransfer::class,
            'User'  => \App\Models\User::class,
        ]);

        // Register model change observer for real-time broadcasting
        $observedModels = [
            \App\Models\Charge::class,
            \App\Models\Shipping::class,
            \App\Models\Production::class,
            \App\Models\Supplier::class,
            \App\Models\Client::class,
            \App\Models\Ship::class,
            \App\Models\Truck::class,
            \App\Models\Workforce::class,
            \App\Models\Section::class,
            \App\Models\Corporal::class,
            \App\Models\FortnightActivity::class,
            \App\Models\Warehouse::class,
            \App\Models\WarehouseCategory::class,
            \App\Models\Origin::class,
            \App\Models\Fishery::class,
            \App\Models\FishFamily::class,
            \App\Models\FishType::class,
            \App\Models\FishProcessType::class,
            \App\Models\PackageType::class,
            \App\Models\GuanoType::class,
            \App\Models\Formula::class,
            \App\Models\ShippingCategory::class,
            \App\Models\ChargeCategory::class,
            \App\Models\ProductionCategory::class,
            \App\Models\WarehouseBalance::class,
            \App\Models\WarehouseBalanceOperation::class,
            \App\Models\WarehouseTransfer::class,
            \App\Models\WarehouseTransferCategory::class,
            \App\Models\QualityControl::class,
            \App\Models\QualityParameter::class,
            \App\Models\QualityTemplate::class,
            \App\Models\QualitySetting::class,
            \App\Models\SparePartCategory::class,
            \App\Models\SparePart::class,
            \App\Models\SparePartMovement::class,
            \App\Models\SupplierInvoice::class,
            \App\Models\ClientInvoice::class,
            \App\Models\Inventory::class,
            \App\Models\DetailInventory::class,
        ];

        $registry = $this->app->make(\App\Services\Ai\Proactive\ChangeIntelligence\AiChangeModuleRegistry::class);
        $registryModels = method_exists($registry, 'observedModelClasses')
            ? $registry->observedModelClasses()
            : array_values(array_filter(array_map(
                static function (array $meta): ?string {
                    $modelName = (string) ($meta['model_name'] ?? '');
                    if ($modelName === '') {
                        return null;
                    }
                    $class = "App\\Models\\{$modelName}";
                    return (class_exists($class) && is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class))
                        ? $class
                        : null;
                },
                $registry->all()
            )));

        $observedModels = array_values(array_unique(array_merge($observedModels, $registryModels)));

        foreach ($observedModels as $model) {
            $model::observe(ModelChangeObserver::class);
        }

        RateLimiter::for('ai-attachment-upload', function (Request $request) {
            $key = $request->user()?->id ? 'ai_att_up:' . $request->user()->id : 'ai_att_up_ip:' . $request->ip();

            return Limit::perMinute(20)->by($key);
        });

        RateLimiter::for('ai-attachment-read', function (Request $request) {
            $key = $request->user()?->id ? 'ai_att_rd:' . $request->user()->id : 'ai_att_rd_ip:' . $request->ip();

            return Limit::perMinute(120)->by($key);
        });

        RateLimiter::for('ai-voice-read', function (Request $request) {
            $key = $request->user()?->id ? 'ai_voice_rd:' . $request->user()->id : 'ai_voice_rd_ip:' . $request->ip();

            return Limit::perMinute(60)->by($key);
        });

        RateLimiter::for('ai-voice-transcribe', function (Request $request) {
            $key = $request->user()?->id ? 'ai_voice_tr:' . $request->user()->id : 'ai_voice_tr_ip:' . $request->ip();
            $maxPerMinute = max(1, (int) config('ai_voice.requests_per_minute', 10));

            return Limit::perMinute($maxPerMinute)->by($key);
        });
    }
}
