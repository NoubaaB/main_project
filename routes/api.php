<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Broadcast;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\TruckController;
use App\Http\Controllers\ChargeController;
use App\Http\Controllers\ChargeReminderController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierInvoiceController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\SejourRateController;
use App\Http\Controllers\ShippingController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\Ai\AiAssistantController;
use App\Http\Controllers\Ai\AiBusinessKnowledgeController;
use App\Http\Controllers\Ai\AiExportController;
use App\Http\Controllers\Ai\AiDataEntryController;
use App\Http\Controllers\Ai\AiMutationFoundationController;
use App\Http\Controllers\Ai\AiTriggerController;
use App\Http\Controllers\Ai\AiVoiceController;
use App\Http\Controllers\Api\AiProactiveController;

#region non-authentication routes
Route::controller(AuthController::class)->group(function () {
    //register route
    Route::post("register", "register");
    //login route
    Route::post("login", "login");
    //public password recovery routes
    Route::post("auth/forgot-password", "forgotPassword");
    Route::post("auth/reset-password/validate", "validateResetToken");
    Route::post("auth/reset-password", "resetPassword");
});

// Public company logos & branding/support endpoints (no auth required – used by login & reset pages)
Route::get("public/company-logos", [App\Http\Controllers\CompanySettingController::class, "publicLogos"]);
Route::get("public/company-branding", [App\Http\Controllers\CompanySettingController::class, "publicLogos"]);

// Public application version info endpoint
Route::get("version", function () {
    $versionFile = base_path('version.json');
    $versionData = file_exists($versionFile) ? json_decode(file_get_contents($versionFile), true) : [];
    if (!is_array($versionData)) {
        $versionData = [];
    }

    return response()->json([
        'success' => true,
        'app_name' => config('app.name', 'Jupiter'),
        'version' => $versionData['version'] ?? '1.0.1',
        'build' => $versionData['build'] ?? 1,
        'build_time' => $versionData['build_time'] ?? null,
    ]);
});
#endregion 


#region authentication routes
Route::middleware(["auth:sanctum"])->group(
    function () {
        // Broadcasting auth (Sanctum-authenticated, validated, robust)
        Route::match(['get', 'post'], 'broadcasting/auth', [App\Http\Controllers\BroadcastAuthController::class, 'authenticate']);
        Route::match(['get', 'post'], 'broadcasting/user-auth', [App\Http\Controllers\BroadcastAuthController::class, 'authenticateUser']);
        #region auth routes
        Route::get("me", [AuthController::class, "me"]); //get auth user with
        Route::post("truck", [TruckController::class, "store"])->middleware('check.permission:charges.create|shippings.create|warehouse_transfers.create|settings.manage');
        Route::post("supplier", [SupplierController::class, "store"])->middleware('check.permission:charges.create|settings.manage|spare_parts.create');
        Route::post("ship", [App\Http\Controllers\ShipController::class, "store"])->middleware('check.permission:charges.create|production.create|shippings.create|settings.manage');
        Route::post("logout", [AuthController::class, "logout"]);
        Route::post("update", [AuthController::class, "update"]);

        // ══════════════════════════════════════════════
        //  USER & ROLE MANAGEMENT (super_admin + users.manage)
        // ══════════════════════════════════════════════
        Route::middleware('super_admin')->group(function () {
            Route::get('admin/users', [App\Http\Controllers\UserManagementController::class, 'index']);
            Route::post('admin/users', [App\Http\Controllers\UserManagementController::class, 'store']);
            Route::put('admin/users/{user}', [App\Http\Controllers\UserManagementController::class, 'update']);
            Route::patch('admin/users/{user}/toggle-active', [App\Http\Controllers\UserManagementController::class, 'toggleActive']);
            Route::get('admin/roles', [App\Http\Controllers\RoleController::class, 'index']);
            Route::post('admin/roles', [App\Http\Controllers\RoleController::class, 'store']);
            Route::put('admin/roles/{role}', [App\Http\Controllers\RoleController::class, 'update']);
            Route::delete('admin/roles/{role}', [App\Http\Controllers\RoleController::class, 'destroy']);
        });

        // ══════════════════════════════════════════════
        //  MAIL CONFIGURATION & ACCOUNT RECOVERY (strict is_super_admin)
        // ══════════════════════════════════════════════
        Route::get('admin/mail-settings', [App\Http\Controllers\MailRecoveryController::class, 'index']);
        Route::put('admin/mail-settings', [App\Http\Controllers\MailRecoveryController::class, 'update']);
        Route::post('admin/mail-settings/test', [App\Http\Controllers\MailRecoveryController::class, 'test']);
        Route::post('admin/mail-settings/diagnostics', [App\Http\Controllers\MailRecoveryController::class, 'diagnose']);
        Route::post('admin/mail-settings/diagnose', [App\Http\Controllers\MailRecoveryController::class, 'diagnose']);
        Route::get('admin/mail-settings/preview', [App\Http\Controllers\MailRecoveryController::class, 'previewResetEmail']);
        Route::get('admin/mail-settings/preview-reset-email', [App\Http\Controllers\MailRecoveryController::class, 'previewResetEmail']);
        Route::patch('admin/users/{user}/toggle-recovery', [App\Http\Controllers\MailRecoveryController::class, 'toggleRecovery']);
        Route::patch('admin/users/{user}/recovery-limit', [App\Http\Controllers\MailRecoveryController::class, 'updateRecoveryLimit']);
        Route::post('admin/users/{user}/send-password-reset', [App\Http\Controllers\MailRecoveryController::class, 'sendUserPasswordReset']);
        Route::post('admin/users/{user}/generate-reset-link', [App\Http\Controllers\MailRecoveryController::class, 'generateResetLink']);

        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        //  CHARGE ROUTES
        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        Route::get("charges/get_charges", [ChargeController::class, "get_charges"])->middleware('check.permission:charges.view');
        Route::get("charge/{charge}", [ChargeController::class, "show"])->middleware('check.permission:charges.view');
        Route::post("charge", [ChargeController::class, "store"])->middleware('check.permission:charges.create');
        Route::post("charge/bulk-update", [ChargeController::class, "bulkUpdate"])->middleware('check.permission:charges.edit');
        Route::put("charge/{charge}", [ChargeController::class, "update"])->middleware('check.permission:charges.edit');
        Route::delete("charge", [ChargeController::class, "destroy"])->middleware('check.permission:charges.delete');
        Route::post("charge/check-tracking-number", [ChargeController::class, "checkTrackingNumberUniqueness"]);
        Route::post("charge/check-onp-tracking-number", [ChargeController::class, "checkOnpTrackingNumberUniqueness"]);
        Route::get("charges/production-charges", [ChargeController::class, "get_production_charges"]);

        // Charge Reminders (Stage 8A — strict ChargeReminderPermissionGuard with zero Super Admin bypass)
        Route::get("charge-reminders", [ChargeReminderController::class, "index"]);
        Route::post("charge-reminders", [ChargeReminderController::class, "store"]);
        Route::post("charge-reminders/proposals/{proposalUuid}/confirm", [ChargeReminderController::class, "confirmProposal"]);
        Route::post("charge-reminders/proposals/{proposalUuid}/cancel", [ChargeReminderController::class, "cancelProposal"]);
        Route::post("charge-reminders/{reminder}/cancel", [ChargeReminderController::class, "cancel"])->whereNumber('reminder');
        Route::delete("charge-reminders/{reminder}", [ChargeReminderController::class, "cancel"])->whereNumber('reminder');

        // Quality Control (Legacy routes — KEEP exact middlewares unchanged!)
        Route::get("quality-control/{production}", [App\Http\Controllers\QualityControlController::class, "show"])->middleware('check.permission:quality_control.view|production.view');
        Route::post("quality-control", [App\Http\Controllers\QualityControlController::class, "store"])->middleware('check.permission:quality_control.create');
        Route::put("quality-control/{qualityControl}", [App\Http\Controllers\QualityControlController::class, "update"])->middleware('check.permission:quality_control.edit');
        Route::delete("quality-control/{qualityControl}", [App\Http\Controllers\QualityControlController::class, "destroy"])->middleware('check.permission:quality_control.delete');
        Route::post("quality-control/{qualityControl}/approve", [App\Http\Controllers\QualityControlController::class, "approve"])->middleware('check.permission:quality_control.edit|quality_control.manage');

        // Quality Control Hub & Multi-Source Endpoints
        Route::get("quality-controls/by-source/{sourceType}/{sourceId}", [App\Http\Controllers\QualityControlController::class, "bySource"])->whereNumber('sourceId');
        Route::get("quality-controls/source-options/{sourceType}", [App\Http\Controllers\QualityControlController::class, "sourceOptions"])->middleware('check.permission:quality_control.create|quality_control.edit');
        Route::get("quality-controls", [App\Http\Controllers\QualityControlController::class, "index"])->middleware('check.permission:quality_control.view|production.view');
        Route::post("quality-controls/bulk-approve", [App\Http\Controllers\QualityControlController::class, "bulkApprove"])->middleware('check.permission:quality_control.edit|quality_control.manage');
        Route::post("quality-controls/bulk-delete", [App\Http\Controllers\QualityControlController::class, "bulkDelete"])->middleware('check.permission:quality_control.delete');
        Route::get("quality-controls/{qualityControl}", [App\Http\Controllers\QualityControlController::class, "showRecord"])->whereNumber('qualityControl')->middleware('check.permission:quality_control.view|production.view');

        // Quality Management in Parameters (Parameters, Templates, Policy Settings)
        Route::get("quality-parameters", [App\Http\Controllers\QualityParameterController::class, "index"])->middleware('check.permission:quality_control.view|production.view|charges.view|shippings.view|settings.quality|settings.manage');
        Route::post("quality-parameters/reorder", [App\Http\Controllers\QualityParameterController::class, "reorder"])->middleware('check.permission:settings.quality|settings.manage');
        Route::post("quality-parameters", [App\Http\Controllers\QualityParameterController::class, "store"])->middleware('check.permission:settings.quality|settings.manage');
        Route::put("quality-parameters/{qualityParameter}", [App\Http\Controllers\QualityParameterController::class, "update"])->whereNumber('qualityParameter')->middleware('check.permission:settings.quality|settings.manage');
        Route::match(['patch', 'post'], "quality-parameters/{qualityParameter}/toggle-active", [App\Http\Controllers\QualityParameterController::class, "toggleActive"])->whereNumber('qualityParameter')->middleware('check.permission:settings.quality|settings.manage');
        Route::delete("quality-parameters/{qualityParameter}", [App\Http\Controllers\QualityParameterController::class, "destroy"])->whereNumber('qualityParameter')->middleware('check.permission:settings.quality|settings.manage');

        Route::get("quality-templates", [App\Http\Controllers\QualityTemplateController::class, "index"])->middleware('check.permission:quality_control.view|production.view|charges.view|shippings.view|settings.quality|settings.manage');
        Route::post("quality-templates", [App\Http\Controllers\QualityTemplateController::class, "store"])->middleware('check.permission:settings.quality|settings.manage');
        Route::put("quality-templates/{qualityTemplate}", [App\Http\Controllers\QualityTemplateController::class, "update"])->whereNumber('qualityTemplate')->middleware('check.permission:settings.quality|settings.manage');
        Route::delete("quality-templates/{qualityTemplate}", [App\Http\Controllers\QualityTemplateController::class, "destroy"])->whereNumber('qualityTemplate')->middleware('check.permission:settings.quality|settings.manage');

        Route::get("quality-settings", [App\Http\Controllers\QualitySettingController::class, "index"])->middleware('check.permission:quality_control.view|production.view|charges.view|shippings.view|settings.quality|settings.manage');
        Route::put("quality-settings", [App\Http\Controllers\QualitySettingController::class, "update"])->middleware('check.permission:settings.quality|settings.manage');
        Route::post("quality-settings/reset", [App\Http\Controllers\QualitySettingController::class, "reset"])->middleware('check.permission:settings.quality|settings.manage');

        // Charge Categories
        Route::get("charge-categories", [App\Http\Controllers\ChargeCategoryController::class, "index"])->middleware('check.permission:charges.view|settings.charges|settings.manage|dashboard.view');
        Route::post("charge-categories", [App\Http\Controllers\ChargeCategoryController::class, "store"])->middleware('check.permission:settings.charges|settings.manage');
        Route::put("charge-categories/{chargeCategory}", [App\Http\Controllers\ChargeCategoryController::class, "update"])->middleware('check.permission:settings.charges|settings.manage');
        Route::delete("charge-categories/{chargeCategory}", [App\Http\Controllers\ChargeCategoryController::class, "destroy"])->middleware('check.permission:settings.charges|settings.manage');

        // Detail Charge Categories
        Route::get("detail-charge-categories", [App\Http\Controllers\DetailChargeCategoryController::class, "index"])->middleware('check.permission:charges.view|settings.charges|settings.manage|dashboard.view|settings.cost_configuration');
        Route::post("detail-charge-categories", [App\Http\Controllers\DetailChargeCategoryController::class, "store"])->middleware('check.permission:settings.charges|settings.manage');
        Route::put("detail-charge-categories/{id}", [App\Http\Controllers\DetailChargeCategoryController::class, "update"])->middleware('check.permission:settings.charges|settings.manage');
        Route::delete("detail-charge-categories/{id}", [App\Http\Controllers\DetailChargeCategoryController::class, "destroy"])->middleware('check.permission:settings.charges|settings.manage');

        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        //  SHIPPING ROUTES
        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        Route::get("shippings/get_shippings", [ShippingController::class, "get_shippings"])->middleware('check.permission:shippings.view');
        Route::get("shipping/{shipping}", [ShippingController::class, "show"])->middleware('check.permission:shippings.view');
        Route::post("shipping", [ShippingController::class, "store"])->middleware('check.permission:shippings.create');
        Route::post("shipping/bulk-update", [ShippingController::class, "bulkUpdate"])->middleware('check.permission:shippings.edit');
        Route::put("shipping/{shipping}", [ShippingController::class, "update"])->middleware('check.permission:shippings.edit');
        Route::delete("shipping", [ShippingController::class, "destroy"])->middleware('check.permission:shippings.delete');
        Route::post("shipping/check-tracking-number", [ShippingController::class, "checkShippingTrackingNumberUniqueness"]);

        // Shipping Categories
        Route::get("shipping-categories", [App\Http\Controllers\ShippingCategoryController::class, "index"])->middleware('check.permission:shippings.view|settings.shippings|settings.manage|dashboard.view');
        Route::post("shipping-categories", [App\Http\Controllers\ShippingCategoryController::class, "store"])->middleware('check.permission:settings.shippings|settings.manage');
        Route::put("shipping-categories/{shippingCategory}", [App\Http\Controllers\ShippingCategoryController::class, "update"])->middleware('check.permission:settings.shippings|settings.manage');
        Route::delete("shipping-categories/{shippingCategory}", [App\Http\Controllers\ShippingCategoryController::class, "destroy"])->middleware('check.permission:settings.shippings|settings.manage');

        // Detail Shipping Categories
        Route::get("detail-shipping-categories", [App\Http\Controllers\DetailShippingCategoryController::class, "index"])->middleware('check.permission:shippings.view|settings.shippings|settings.manage|dashboard.view');
        Route::post("detail-shipping-categories", [App\Http\Controllers\DetailShippingCategoryController::class, "store"])->middleware('check.permission:settings.shippings|settings.manage');
        Route::put("detail-shipping-categories/{id}", [App\Http\Controllers\DetailShippingCategoryController::class, "update"])->middleware('check.permission:settings.shippings|settings.manage');
        Route::delete("detail-shipping-categories/{id}", [App\Http\Controllers\DetailShippingCategoryController::class, "destroy"])->middleware('check.permission:settings.shippings|settings.manage');

        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        //  PRODUCTION ROUTES
        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        Route::get("productions/analytics", [App\Http\Controllers\ProductionController::class, "analytics"])->middleware('check.permission:production.view');
        Route::get("productions/packaging-statistics", [App\Http\Controllers\ProductionController::class, "packagingStatistics"])->middleware('check.permission:production.view');
        Route::get("productions", [App\Http\Controllers\ProductionController::class, "index"])->middleware('check.permission:production.view');
        Route::post("productions/recalculate-secondary-packaging", [App\Http\Controllers\ProductionController::class, "recalculateSecondaryPackaging"])->middleware('check.permission:production.edit');
        Route::post("productions/bulk-update", [App\Http\Controllers\ProductionController::class, "bulkUpdate"])->middleware('check.permission:production.edit');
        Route::get("productions/{production}", [App\Http\Controllers\ProductionController::class, "show"])->whereNumber('production')->middleware('check.permission:production.view');
        Route::post("productions", [App\Http\Controllers\ProductionController::class, "store"])->middleware('check.permission:production.create');
        Route::put("productions/{production}", [App\Http\Controllers\ProductionController::class, "update"])->whereNumber('production')->middleware('check.permission:production.edit');
        Route::delete("productions", [App\Http\Controllers\ProductionController::class, "destroy"])->middleware('check.permission:production.delete');
        Route::post("productions/check-production-tracking-number", [App\Http\Controllers\ProductionController::class, "checkProductionTrackingNumberUniqueness"]);
        Route::post("productions/check-reception-tracking-number", [App\Http\Controllers\ProductionController::class, "checkReceptionTrackingNumberUniqueness"]);
        Route::post("productions/check-onp-tracking-number", [App\Http\Controllers\ProductionController::class, "checkOnpTrackingNumberUniqueness"]);

        // Production Categories
        Route::get("production-categories", [App\Http\Controllers\ProductionCategoryController::class, "index"])->middleware('check.permission:production.view|settings.production|settings.manage|dashboard.view');
        Route::post("production-categories", [App\Http\Controllers\ProductionCategoryController::class, "store"])->middleware('check.permission:settings.production|settings.manage');
        Route::put("production-categories/{productionCategory}", [App\Http\Controllers\ProductionCategoryController::class, "update"])->middleware('check.permission:settings.production|settings.manage');
        Route::delete("production-categories/{productionCategory}", [App\Http\Controllers\ProductionCategoryController::class, "destroy"])->middleware('check.permission:settings.production|settings.manage');

        // Detail Production Categories
        Route::get("detail-production-categories", [App\Http\Controllers\DetailProductionCategoryController::class, "index"])->middleware('check.permission:production.view|settings.production|settings.manage|dashboard.view|settings.cost_configuration');
        Route::post("detail-production-categories", [App\Http\Controllers\DetailProductionCategoryController::class, "store"])->middleware('check.permission:settings.production|settings.manage');
        Route::put("detail-production-categories/{id}", [App\Http\Controllers\DetailProductionCategoryController::class, "update"])->middleware('check.permission:settings.production|settings.manage');
        Route::delete("detail-production-categories/{id}", [App\Http\Controllers\DetailProductionCategoryController::class, "destroy"])->middleware('check.permission:settings.production|settings.manage');

        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        //  WAREHOUSE ROUTES
        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        Route::get("warehouses/hub/inventory-markers", [WarehouseController::class, "warehouseHubInventoryMarkers"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/hub/overview", [WarehouseController::class, "warehouseHubOverview"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/hub/article-balances", [WarehouseController::class, "warehouseHubArticleBalances"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/hub/balance-timeline/{balance}", [WarehouseController::class, "warehouseHubBalanceTimeline"])->whereNumber('balance')->middleware('check.permission:warehouses.view');
        Route::get("warehouses/hub/statistics", [WarehouseController::class, "warehouseHubStatistics"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/hub/article-wap-history", [WarehouseController::class, "warehouseHubArticleWapHistory"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/hub/wap-analytics/filters", [WarehouseController::class, "warehouseHubWapAnalyticsFilters"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/hub/wap-analytics", [WarehouseController::class, "warehouseHubWapAnalytics"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/recalculate/inventory-days", [WarehouseController::class, "inventoryDays"])->middleware('check.permission:warehouses.view');
        Route::post("warehouses/recalculate/preview", [WarehouseController::class, "previewRecalculation"])->middleware('check.permission:warehouses.view');
        Route::post("warehouses/recalculate", [WarehouseController::class, "executeRecalculation"])->middleware('check.permission:warehouses.edit');
        Route::get("warehouses/hierarchical-stock", [WarehouseController::class, "hierarchicalStock"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/partner-chambers-summary", [WarehouseController::class, "partnerChambersSummary"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/lot-articles/{balance}/operations", [WarehouseController::class, "lotArticleOperations"])->whereNumber('balance')->middleware('check.permission:warehouses.view');
        Route::get("warehouses/{warehouse}/lots", [WarehouseController::class, "chamberLots"])->whereNumber('warehouse')->middleware('check.permission:warehouses.view');
        Route::get("warehouses/dashboard-data", [WarehouseController::class, "dashboardData"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/stock-par-lot", [WarehouseController::class, "stockParLot"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/lot-traceability/{lotNumber}", [WarehouseController::class, "lotTraceability"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/traceability-lots", [WarehouseController::class, "traceabilityLots"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/traceability/search-vouchers", [WarehouseController::class, "searchTraceabilityVouchers"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/traceability/voucher-articles", [WarehouseController::class, "traceabilityVoucherArticles"])->middleware('check.permission:warehouses.view');
        Route::post("warehouses/traceability/pedigree-timeline", [WarehouseController::class, "traceabilityPedigreeTimeline"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/stock-movements-journal", [WarehouseController::class, "stockMovementsJournal"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/analytics", [WarehouseController::class, "analytics"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/chambers-overview", [WarehouseController::class, "chambersOverview"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/species-overview", [WarehouseController::class, "speciesOverview"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/available-balances", [WarehouseController::class, "availableBalances"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/with-stock", [WarehouseController::class, "warehousesWithStock"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/articles", [WarehouseController::class, "warehouseArticles"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses/balances-for-transfer", [WarehouseController::class, "warehouseBalancesForTransfer"])->middleware('check.permission:warehouses.view');
        Route::get("warehouses", [WarehouseController::class, "index"])->middleware('check.permission:warehouses.view');
        Route::post("warehouses", [WarehouseController::class, "store"])->middleware('check.permission:warehouses.create');
        Route::put("warehouses/{warehouse}", [WarehouseController::class, "update"])->middleware('check.permission:warehouses.edit');
        Route::delete("warehouses/{warehouse}", [WarehouseController::class, "destroy"])->middleware('check.permission:warehouses.delete');

        // Warehouse Categories
        Route::get("warehouse-categories", [App\Http\Controllers\WarehouseCategoryController::class, "index"])->middleware('check.permission:warehouses.view|settings.warehouses|settings.manage|settings.charges|settings.production|settings.shippings|charges.view|production.view|shippings.view');
        Route::post("warehouse-categories", [App\Http\Controllers\WarehouseCategoryController::class, "store"])->middleware('check.permission:settings.warehouses|settings.manage');
        Route::put("warehouse-categories/{id}", [App\Http\Controllers\WarehouseCategoryController::class, "update"])->middleware('check.permission:settings.warehouses|settings.manage');
        Route::delete("warehouse-categories/{id}", [App\Http\Controllers\WarehouseCategoryController::class, "destroy"])->middleware('check.permission:settings.warehouses|settings.manage');

        // GraphQL Endpoint (Warehouse & Unified Graph)
        Route::match(['get', 'post'], "graphql", [App\Http\Controllers\GraphQLController::class, "handle"]);

        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        //  INVENTORY ROUTES
        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        Route::get("inventories/get_inventories", [InventoryController::class, "get_inventories"])->middleware('check.permission:inventory.view');
        Route::get("inventory/preview-reset", [InventoryController::class, "previewReset"])->middleware('check.permission:inventory.view');
        Route::get("inventory/stock-resets", [InventoryController::class, "getStockResets"])->middleware('check.permission:inventory.view');
        Route::post("inventory/reset-stock", [InventoryController::class, "resetWarehouseStock"])->middleware('check.permission:inventory.create');
        Route::post("inventory/stock-resets/{id}/undo", [InventoryController::class, "undoStockReset"])->middleware('check.permission:inventory.delete');
        Route::get("inventory/{inventory}", [InventoryController::class, "show"])->middleware('check.permission:inventory.view');
        Route::post("inventory", [InventoryController::class, "store"])->middleware('check.permission:inventory.create');
        Route::post("inventory/check-tracking-number", [InventoryController::class, "checkTrackingNumberUniqueness"])->middleware('check.permission:inventory.create');
        Route::put("inventory/{inventory}", [InventoryController::class, "update"])->middleware('check.permission:inventory.edit');
        Route::delete("inventory", [InventoryController::class, "destroy"])->middleware('check.permission:inventory.delete');

        // Detail Inventory Categories
        Route::get("detail-inventory-categories", [App\Http\Controllers\DetailInventoryCategoryController::class, "index"])->middleware('check.permission:inventory.view|settings.inventory_categories|settings.manage');
        Route::post("detail-inventory-categories", [App\Http\Controllers\DetailInventoryCategoryController::class, "store"])->middleware('check.permission:settings.inventory_categories|settings.manage');
        Route::put("detail-inventory-categories/{id}", [App\Http\Controllers\DetailInventoryCategoryController::class, "update"])->middleware('check.permission:settings.inventory_categories|settings.manage');
        Route::delete("detail-inventory-categories/{id}", [App\Http\Controllers\DetailInventoryCategoryController::class, "destroy"])->middleware('check.permission:settings.inventory_categories|settings.manage');

        // Workforce Fortnight Activities & Payments
        Route::get('/workforces/{workforce}/fortnight-activities', [App\Http\Controllers\FortnightActivityController::class, 'index'])->middleware('check.permission:workforce.view|workforce.fortnight');
        Route::post('/workforce-payments/toggle', [\App\Http\Controllers\WorkforcePaymentController::class, 'toggle'])->middleware('check.permission:workforce.edit|workforce.fortnight');
        Route::post('/workforce-payments/bulk-toggle', [\App\Http\Controllers\WorkforcePaymentController::class, 'bulkToggle'])->middleware('check.permission:workforce.edit|workforce.fortnight');

        // Sejour Rates
        Route::get("warehouses/{warehouse}/sejour-rates", [SejourRateController::class, "index"])->middleware('check.permission:warehouses.view|warehouses.sejour_rates|warehouses.storage_invoices');
        Route::post("warehouses/{warehouse}/sejour-rates", [SejourRateController::class, "store"])->middleware('check.permission:warehouses.sejour_rates');
        Route::put("warehouses/sejour-rates/{id}", [SejourRateController::class, "update"])->middleware('check.permission:warehouses.sejour_rates');
        Route::delete("warehouses/sejour-rates/{id}", [SejourRateController::class, "destroy"])->middleware('check.permission:warehouses.sejour_rates');

        // Storage Invoices (Facture de Stockage)
        Route::get("storage-invoices", [App\Http\Controllers\StorageInvoiceController::class, "index"])->middleware('check.permission:warehouses.storage_invoices|warehouses.view');
        Route::get("storage-invoices/preview", [App\Http\Controllers\StorageInvoiceController::class, "preview"])->middleware('check.permission:warehouses.storage_invoices|warehouses.view');
        Route::post("storage-invoices/generate", [App\Http\Controllers\StorageInvoiceController::class, "generate"])->middleware('check.permission:warehouses.storage_invoices');
        Route::get("storage-invoices/{id}", [App\Http\Controllers\StorageInvoiceController::class, "show"])->middleware('check.permission:warehouses.storage_invoices|warehouses.view');
        Route::delete("storage-invoices/{id}", [App\Http\Controllers\StorageInvoiceController::class, "destroy"])->middleware('check.permission:warehouses.storage_invoices');
        Route::post("storage-invoices/{id}/increment-print-counter", [App\Http\Controllers\StorageInvoiceController::class, "incrementPrintCounter"])->middleware('check.permission:warehouses.storage_invoices');

        // â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• 
        //  SUPPLIER INVOICE ROUTES
        // â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• â• 
        // Supplier Invoices & Payment Orders
        Route::get("supplier_invoice", [SupplierInvoiceController::class, "index"])->middleware('check.permission:supplier_invoices.view');
        Route::get("supplier_invoice/supplier-invoices-by-ids", [SupplierInvoiceController::class, "supplierInvoicesByIds"])->middleware('check.permission:supplier_invoices.view');
        Route::get("supplier_invoice/check-tracking-number", [SupplierInvoiceController::class, "checkTrackingNumber"])->middleware('check.permission:supplier_invoices.view');
        Route::post("supplier_invoice", [SupplierInvoiceController::class, "store"])->middleware('check.permission:supplier_invoices.create');
        Route::post("supplier_invoice/increment-print-counter", [SupplierInvoiceController::class, "incrementPrintCounter"])->middleware('check.permission:supplier_invoices.view');
        Route::delete("supplier_invoice", [SupplierInvoiceController::class, "destroy"])->middleware('check.permission:supplier_invoices.delete');
        Route::get("supplier_invoice/next-tracking-number", [SupplierInvoiceController::class, "nextTrackingNumber"]);

        // Supplier Payment Orders (Ordres de Paiement / Virement Fournisseurs)
        Route::get("supplier-payment-orders/next-number", [App\Http\Controllers\SupplierPaymentOrderController::class, "nextOrderNumber"])->middleware('check.permission:supplier_invoices.view|supplier_invoices.settlement|supplier_invoices.create');
        Route::get("supplier-payment-orders/by-ids", [App\Http\Controllers\SupplierPaymentOrderController::class, "byIds"])->middleware('check.permission:supplier_invoices.view|supplier_invoices.settlement|supplier_invoices.create');
        Route::match(["patch", "post"], "supplier-payment-orders/bulk-status", [App\Http\Controllers\SupplierPaymentOrderController::class, "bulkUpdateStatus"])->middleware('check.permission:supplier_invoices.edit|supplier_invoices.create|supplier_invoices.settlement');
        Route::get("supplier-payment-orders", [App\Http\Controllers\SupplierPaymentOrderController::class, "index"])->middleware('check.permission:supplier_invoices.view|supplier_invoices.settlement|supplier_invoices.create');
        Route::get("supplier-payment-orders/{supplierPaymentOrder}", [App\Http\Controllers\SupplierPaymentOrderController::class, "show"])->middleware('check.permission:supplier_invoices.view|supplier_invoices.settlement|supplier_invoices.create');
        Route::post("supplier-payment-orders/batch", [App\Http\Controllers\SupplierPaymentOrderController::class, "batchStore"])->middleware('check.permission:supplier_invoices.create|supplier_invoices.settlement');
        Route::post("supplier-payment-orders", [App\Http\Controllers\SupplierPaymentOrderController::class, "store"])->middleware('check.permission:supplier_invoices.create|supplier_invoices.settlement');
        Route::put("supplier-payment-orders/{supplierPaymentOrder}", [App\Http\Controllers\SupplierPaymentOrderController::class, "update"])->middleware('check.permission:supplier_invoices.edit|supplier_invoices.create|supplier_invoices.settlement');
        Route::match(["patch", "post"], "supplier-payment-orders/{supplierPaymentOrder}/status", [App\Http\Controllers\SupplierPaymentOrderController::class, "updateStatus"])->middleware('check.permission:supplier_invoices.edit|supplier_invoices.create|supplier_invoices.settlement');
        Route::post("supplier-payment-orders/{supplierPaymentOrder}/increment-print-counter", [App\Http\Controllers\SupplierPaymentOrderController::class, "incrementPrintCounter"])->middleware('check.permission:supplier_invoices.view|supplier_invoices.settlement|supplier_invoices.create');
        Route::delete("supplier-payment-orders/{supplierPaymentOrder}", [App\Http\Controllers\SupplierPaymentOrderController::class, "destroySingle"])->middleware('check.permission:supplier_invoices.delete');
        Route::delete("supplier-payment-orders", [App\Http\Controllers\SupplierPaymentOrderController::class, "destroy"])->middleware('check.permission:supplier_invoices.delete');

        // Due Invoices Alerts & Settlement Checks
        Route::get("invoices/due-alerts", [App\Http\Controllers\InvoiceAlertController::class, "dueAlerts"]);
        Route::post("invoices/check-due-alerts", [App\Http\Controllers\InvoiceAlertController::class, "checkDueAlerts"]);

        // Supplier Payments
        Route::get("supplier_payments/balance", [\App\Http\Controllers\SupplierPaymentController::class, "supplierBalance"]);
        Route::get("supplier_payments/year-summary", [\App\Http\Controllers\SupplierPaymentController::class, "yearSummary"]);
        Route::get("supplier_payments", [\App\Http\Controllers\SupplierPaymentController::class, "index"]);
        Route::post("supplier_payments", [\App\Http\Controllers\SupplierPaymentController::class, "store"]);
        Route::put("supplier_payments/{supplierPayment}", [\App\Http\Controllers\SupplierPaymentController::class, "update"]);
        Route::delete("supplier_payments", [\App\Http\Controllers\SupplierPaymentController::class, "destroy"]);

        // Fiscal Year Closings
        Route::get("fiscal_year_closings", [\App\Http\Controllers\FiscalYearClosingController::class, "index"]);
        Route::post("fiscal_year_closings", [\App\Http\Controllers\FiscalYearClosingController::class, "close"]);
        Route::put("fiscal_year_closings/{fiscalYearClosing}/reopen", [\App\Http\Controllers\FiscalYearClosingController::class, "reopen"]);
        Route::get("fiscal_year_closings/{fiscalYearClosing}", [\App\Http\Controllers\FiscalYearClosingController::class, "show"]);

        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        //  CLIENT INVOICE ROUTES
        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        Route::get("client_invoice", [\App\Http\Controllers\ClientInvoiceController::class, "index"])->middleware('check.permission:client_invoices.view');
        Route::get("client_invoice/check-tracking-number", [\App\Http\Controllers\ClientInvoiceController::class, "checkTrackingNumber"])->middleware('check.permission:client_invoices.view');
        Route::get("client_invoice/next-tracking-number", [\App\Http\Controllers\ClientInvoiceController::class, "nextTrackingNumber"])->middleware('check.permission:client_invoices.view');
        Route::get("client_invoice/client-invoices-by-ids", [\App\Http\Controllers\ClientInvoiceController::class, "clientInvoicesByIds"])->middleware('check.permission:client_invoices.view');
        Route::post("client_invoice", [\App\Http\Controllers\ClientInvoiceController::class, "store"])->middleware('check.permission:client_invoices.create');
        Route::post("client_invoice/increment-print-counter", [\App\Http\Controllers\ClientInvoiceController::class, "incrementPrintCounter"])->middleware('check.permission:client_invoices.view');
        Route::delete("client_invoice", [\App\Http\Controllers\ClientInvoiceController::class, "destroy"])->middleware('check.permission:client_invoices.delete');

        // Client Payments
        Route::get("client_payments/balance", [\App\Http\Controllers\ClientPaymentController::class, "clientBalance"]);
        Route::get("client_payments/year-summary", [\App\Http\Controllers\ClientPaymentController::class, "yearSummary"]);
        Route::get("client_payments", [\App\Http\Controllers\ClientPaymentController::class, "index"]);
        Route::post("client_payments", [\App\Http\Controllers\ClientPaymentController::class, "store"]);
        Route::put("client_payments/{clientPayment}", [\App\Http\Controllers\ClientPaymentController::class, "update"]);
        Route::delete("client_payments", [\App\Http\Controllers\ClientPaymentController::class, "destroy"]);

        // Client Fiscal Year Closings
        Route::get("client_fiscal_year_closings", [\App\Http\Controllers\ClientFiscalYearClosingController::class, "index"]);
        Route::post("client_fiscal_year_closings", [\App\Http\Controllers\ClientFiscalYearClosingController::class, "store"]);
        Route::put("client_fiscal_year_closings/{clientFiscalYearClosing}/reopen", [\App\Http\Controllers\ClientFiscalYearClosingController::class, "reopen"]);

        // Le Rapport à Nouveau (Accounting carry-forward for Suppliers & Clients)
        Route::get("rapport-a-nouveau", [\App\Http\Controllers\RapportANouveauController::class, "index"]);
        Route::post("rapport-a-nouveau/set-mode", [\App\Http\Controllers\RapportANouveauController::class, "setMode"]);
        Route::post("rapport-a-nouveau/recalculate", [\App\Http\Controllers\RapportANouveauController::class, "recalculateAutomatic"]);
        Route::post("rapport-a-nouveau", [\App\Http\Controllers\RapportANouveauController::class, "store"]);
        Route::match(["patch", "post"], "rapport-a-nouveau/{rapportANouveau}/mode", [\App\Http\Controllers\RapportANouveauController::class, "updateMode"]);
        Route::delete("rapport-a-nouveau/{rapportANouveau}", [\App\Http\Controllers\RapportANouveauController::class, "destroy"]);

        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        //  FISH MANAGEMENT ROUTES
        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        Route::get("fish-families", [App\Http\Controllers\FishFamilyController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.fish|settings.manage');
        Route::post("fish-families", [App\Http\Controllers\FishFamilyController::class, "store"])->middleware('check.permission:settings.fish|settings.manage');
        Route::put("fish-families/{id}", [App\Http\Controllers\FishFamilyController::class, "update"])->middleware('check.permission:settings.fish|settings.manage');
        Route::delete("fish-families/{id}", [App\Http\Controllers\FishFamilyController::class, "destroy"])->middleware('check.permission:settings.fish|settings.manage');

        Route::get("fish-types", [App\Http\Controllers\FishTypeController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.fish|settings.manage');
        Route::post("fish-types", [App\Http\Controllers\FishTypeController::class, "store"])->middleware('check.permission:settings.fish|settings.manage');
        Route::put("fish-types/{id}", [App\Http\Controllers\FishTypeController::class, "update"])->middleware('check.permission:settings.fish|settings.manage');
        Route::delete("fish-types/{id}", [App\Http\Controllers\FishTypeController::class, "destroy"])->middleware('check.permission:settings.fish|settings.manage');

        Route::get("fish-types/{fishType}/waps", [App\Http\Controllers\FishTypeWapController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.fish|settings.manage');
        Route::post("fish-types/{fishType}/waps", [App\Http\Controllers\FishTypeWapController::class, "store"])->middleware('check.permission:settings.fish|settings.manage');
        Route::put("fish-type-waps/{id}", [App\Http\Controllers\FishTypeWapController::class, "update"])->middleware('check.permission:settings.fish|settings.manage');
        Route::delete("fish-type-waps/{id}", [App\Http\Controllers\FishTypeWapController::class, "destroy"])->middleware('check.permission:settings.fish|settings.manage');

        Route::get("fish-type-prices", [App\Http\Controllers\FishTypePriceController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.fish|settings.manage');
        Route::get("fish-type-prices/resolve", [App\Http\Controllers\FishTypePriceController::class, "resolve"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.fish|settings.manage');
        Route::get("fish-types/{fishType}/prices", [App\Http\Controllers\FishTypePriceController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.fish|settings.manage');
        Route::post("fish-type-prices", [App\Http\Controllers\FishTypePriceController::class, "store"])->middleware('check.permission:settings.fish|settings.manage');
        Route::post("fish-types/{fishType}/prices", [App\Http\Controllers\FishTypePriceController::class, "store"])->middleware('check.permission:settings.fish|settings.manage');
        Route::put("fish-type-prices/{fishTypePrice}", [App\Http\Controllers\FishTypePriceController::class, "update"])->middleware('check.permission:settings.fish|settings.manage');
        Route::delete("fish-type-prices/{fishTypePrice}", [App\Http\Controllers\FishTypePriceController::class, "destroy"])->middleware('check.permission:settings.fish|settings.manage');

        Route::get("fish-process-types", [App\Http\Controllers\FishProcessTypeController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.fish|settings.manage');
        Route::post("fish-process-types", [App\Http\Controllers\FishProcessTypeController::class, "store"])->middleware('check.permission:settings.fish|settings.manage');
        Route::put("fish-process-types/{id}", [App\Http\Controllers\FishProcessTypeController::class, "update"])->middleware('check.permission:settings.fish|settings.manage');
        Route::delete("fish-process-types/{id}", [App\Http\Controllers\FishProcessTypeController::class, "destroy"])->middleware('check.permission:settings.fish|settings.manage');

        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        //  WORKFORCE ROUTES
        // â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
        Route::get("corporals", [App\Http\Controllers\CorporalController::class, "index"])->middleware('check.permission:workforce.view|workforce.corporals');
        Route::post("corporals", [App\Http\Controllers\CorporalController::class, "store"])->middleware('check.permission:workforce.create|workforce.corporals');
        Route::match(["put", "patch"], "corporals/{corporal}", [App\Http\Controllers\CorporalController::class, "update"])->middleware('check.permission:workforce.edit|workforce.corporals');
        Route::delete("corporals/{corporal}", [App\Http\Controllers\CorporalController::class, "destroy"])->middleware('check.permission:workforce.delete|workforce.corporals');

        Route::get("sections", [App\Http\Controllers\SectionController::class, "index"])->middleware('check.permission:workforce.view|workforce.sections|spare_parts.view');
        Route::post("sections", [App\Http\Controllers\SectionController::class, "store"])->middleware('check.permission:workforce.create|workforce.sections');
        Route::match(["put", "patch"], "sections/{section}", [App\Http\Controllers\SectionController::class, "update"])->middleware('check.permission:workforce.edit|workforce.sections');
        Route::delete("sections/{section}", [App\Http\Controllers\SectionController::class, "destroy"])->middleware('check.permission:workforce.delete|workforce.sections');
        Route::post("sections/{section}/corporals", [App\Http\Controllers\SectionController::class, "attachCorporals"])->middleware('check.permission:workforce.edit|workforce.sections');
        Route::delete("sections/{section}/corporals/{corporal}", [App\Http\Controllers\SectionController::class, "detachCorporal"])->middleware('check.permission:workforce.edit|workforce.sections');

        Route::get("workforces", [App\Http\Controllers\WorkforceController::class, "index"])->middleware('check.permission:workforce.view|spare_parts.view');
        Route::post("workforces", [App\Http\Controllers\WorkforceController::class, "store"])->middleware('check.permission:workforce.create');
        Route::match(["put", "patch"], "workforces/{workforce}", [App\Http\Controllers\WorkforceController::class, "update"])->middleware('check.permission:workforce.edit');
        Route::delete("workforces/{workforce}", [App\Http\Controllers\WorkforceController::class, "destroy"])->middleware('check.permission:workforce.delete');

        Route::get("teams", [App\Http\Controllers\TeamController::class, "index"])->middleware('check.permission:workforce.view|workforce.teams');
        Route::get("teams/{team}", [App\Http\Controllers\TeamController::class, "show"])->middleware('check.permission:workforce.view|workforce.teams');
        Route::post("teams", [App\Http\Controllers\TeamController::class, "store"])->middleware('check.permission:workforce.create|workforce.teams');
        Route::match(["put", "patch"], "teams/{team}", [App\Http\Controllers\TeamController::class, "update"])->middleware('check.permission:workforce.edit|workforce.teams');
        Route::delete("teams/{team}", [App\Http\Controllers\TeamController::class, "destroy"])->middleware('check.permission:workforce.delete|workforce.teams');

        // Workforce Absence & Movement Tracking Routes
        Route::get("workforce-movements/absences", [App\Http\Controllers\WorkforceMovementController::class, "getAbsences"])->middleware('check.permission:workforce.view|workforce.absence');
        Route::get("workforce-absence-settings", [App\Http\Controllers\WorkforceMovementController::class, "getSetting"])->middleware('check.permission:workforce.view|workforce.absence');
        Route::post("workforce-absence-settings", [App\Http\Controllers\WorkforceMovementController::class, "saveSetting"])->middleware('check.permission:workforce.absence|workforce.edit');
        Route::post("workforce-movements/{workforce}/motif", [App\Http\Controllers\WorkforceMovementController::class, "recordMotif"])->middleware('check.permission:workforce.absence|workforce.edit');
        Route::post("workforce-movements/{workforce}/leave-company", [App\Http\Controllers\WorkforceMovementController::class, "leaveCompany"])->middleware('check.permission:workforce.absence|workforce.edit');
        Route::post("workforce-movements/{workforce}/return-to-work", [App\Http\Controllers\WorkforceMovementController::class, "returnToWork"])->middleware('check.permission:workforce.absence|workforce.edit');
        Route::get("workforce-movements/{workforce}/history", [App\Http\Controllers\WorkforceMovementController::class, "getHistory"])->middleware('check.permission:workforce.view|workforce.absence');
        Route::get("workforce-statistics/movements", [App\Http\Controllers\WorkforceMovementController::class, "getStatisticsMovements"])->middleware('check.permission:workforce.view|workforce.statistics');
        Route::get("fortnight-activities/activities-by-date", [App\Http\Controllers\FortnightActivityController::class, "activitiesByDate"])->middleware('check.permission:workforce.view|workforce.fortnight');
        Route::get("fortnight-activities/daily-totals", [App\Http\Controllers\FortnightActivityController::class, "dailyTotals"])->middleware('check.permission:workforce.view|workforce.fortnight');
        Route::get("fortnight-activities/summary", [App\Http\Controllers\FortnightActivityController::class, "summary"])->middleware('check.permission:workforce.view|workforce.fortnight');
        Route::get("fortnight-activities/breakdown", [App\Http\Controllers\FortnightActivityController::class, "breakdown"])->middleware('check.permission:workforce.view|workforce.fortnight');
        Route::get("fortnight-activities/export", [App\Http\Controllers\FortnightActivityController::class, "export"])->middleware('check.permission:workforce.view|workforce.fortnight');
        Route::get("fortnight-activities/statistics", [App\Http\Controllers\FortnightActivityController::class, "statistics"])->middleware('check.permission:workforce.view|workforce.fortnight|workforce.statistics');
        Route::post("fortnight-activities/bulk-delete", [App\Http\Controllers\FortnightActivityController::class, "bulkDeleteByDate"])->middleware('check.permission:workforce.delete|workforce.fortnight');
        Route::get("fortnight-activities", [App\Http\Controllers\FortnightActivityController::class, "index"])->middleware('check.permission:workforce.view|workforce.fortnight');
        Route::post("fortnight-activities", [App\Http\Controllers\FortnightActivityController::class, "store"])->middleware('check.permission:workforce.create|workforce.fortnight');
        Route::put("fortnight-activities/{fortnightActivity}", [App\Http\Controllers\FortnightActivityController::class, "update"])->middleware('check.permission:workforce.edit|workforce.fortnight');
        Route::delete("fortnight-activities/{fortnightActivity}", [App\Http\Controllers\FortnightActivityController::class, "destroy"])->middleware('check.permission:workforce.delete|workforce.fortnight');

        // Fortnight Settings
        Route::get("fortnight-settings", [App\Http\Controllers\FortnightSettingController::class, "index"])->middleware('check.permission:workforce.view|workforce.fortnight|settings.fortnight|settings.manage');
        Route::post("fortnight-settings", [App\Http\Controllers\FortnightSettingController::class, "store"])->middleware('check.permission:settings.fortnight|settings.manage');
        Route::put("fortnight-settings/{id}", [App\Http\Controllers\FortnightSettingController::class, "update"])->middleware('check.permission:settings.fortnight|settings.manage');
        Route::delete("fortnight-settings/{id}", [App\Http\Controllers\FortnightSettingController::class, "destroy"])->middleware('check.permission:settings.fortnight|settings.manage');

        // Static Charges
        Route::get("static-charges", [App\Http\Controllers\StaticChargeController::class, "index"])->middleware('check.permission:charges.view|dashboard.view|settings.static_charges|settings.manage');
        Route::post("static-charges", [App\Http\Controllers\StaticChargeController::class, "store"])->middleware('check.permission:settings.static_charges|settings.manage');
        Route::put("static-charges/{id}", [App\Http\Controllers\StaticChargeController::class, "update"])->middleware('check.permission:settings.static_charges|settings.manage');
        Route::delete("static-charges/{id}", [App\Http\Controllers\StaticChargeController::class, "destroy"])->middleware('check.permission:settings.static_charges|settings.manage');

        // Ships
        Route::post("ships", [App\Http\Controllers\ShipController::class, "store"])->middleware('check.permission:charges.create|production.create|shippings.create|settings.manage');

        // Clients & Plafond
        Route::get("clients/{client}/check-plafond", [App\Http\Controllers\ClientController::class, "checkPlafond"]);
        Route::apiResource("clients", App\Http\Controllers\ClientController::class);

        // Suppliers & Plafond
        Route::get("suppliers/{supplier}/check-plafond", [SupplierController::class, "checkPlafond"]);
        Route::apiResource("suppliers", SupplierController::class);

        // ═══════════════════════════════════════════
        //  WAREHOUSE TRANSFER ROUTES
        // ═══════════════════════════════════════════
        Route::get("warehouse-transfer-categories", [App\Http\Controllers\WarehouseTransferCategoryController::class, "index"])->middleware('check.permission:warehouse_transfers.view|settings.transfer_categories|settings.manage');
        Route::post("warehouse-transfer-categories", [App\Http\Controllers\WarehouseTransferCategoryController::class, "store"])->middleware('check.permission:settings.transfer_categories|settings.manage');
        Route::put("warehouse-transfer-categories/{id}", [App\Http\Controllers\WarehouseTransferCategoryController::class, "update"])->middleware('check.permission:settings.transfer_categories|settings.manage');
        Route::delete("warehouse-transfer-categories/{id}", [App\Http\Controllers\WarehouseTransferCategoryController::class, "destroy"])->middleware('check.permission:settings.transfer_categories|settings.manage');

        Route::get("warehouse-transfers/get_transfers", [App\Http\Controllers\WarehouseTransferController::class, "get_transfers"])->middleware('check.permission:warehouse_transfers.view');
        Route::get("warehouse-transfer/{warehouseTransfer}", [App\Http\Controllers\WarehouseTransferController::class, "show"])->middleware('check.permission:warehouse_transfers.view');
        Route::post("warehouse-transfer", [App\Http\Controllers\WarehouseTransferController::class, "store"])->middleware('check.permission:warehouse_transfers.create');
        Route::post("warehouse-transfer/check-tracking-number", [App\Http\Controllers\WarehouseTransferController::class, "checkTrackingNumberUniqueness"])->middleware('check.permission:warehouse_transfers.create');
        Route::put("warehouse-transfer/{warehouseTransfer}", [App\Http\Controllers\WarehouseTransferController::class, "update"])->middleware('check.permission:warehouse_transfers.edit');
        Route::delete("warehouse-transfer", [App\Http\Controllers\WarehouseTransferController::class, "destroy"])->middleware('check.permission:warehouse_transfers.delete');
        #endregion
    
        #region Guano Types
        Route::get("guano-types", [App\Http\Controllers\GuanoTypeController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|dashboard.view|settings.guano|settings.manage');
        Route::post("guano-types", [App\Http\Controllers\GuanoTypeController::class, "store"])->middleware('check.permission:settings.guano|settings.manage');
        Route::put("guano-types/{guanoType}", [App\Http\Controllers\GuanoTypeController::class, "update"])->middleware('check.permission:settings.guano|settings.manage');
        Route::delete("guano-types/{guanoType}", [App\Http\Controllers\GuanoTypeController::class, "destroy"])->middleware('check.permission:settings.guano|settings.manage');

        Route::get("guano-type-prices", [App\Http\Controllers\GuanoTypePriceController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.guano|settings.manage');
        Route::get("guano-type-prices/resolve", [App\Http\Controllers\GuanoTypePriceController::class, "resolve"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.guano|settings.manage');
        Route::get("guano-types/{guanoType}/prices", [App\Http\Controllers\GuanoTypePriceController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|warehouse_transfers.view|dashboard.view|settings.guano|settings.manage');
        Route::post("guano-type-prices", [App\Http\Controllers\GuanoTypePriceController::class, "store"])->middleware('check.permission:settings.guano|settings.manage');
        Route::post("guano-types/{guanoType}/prices", [App\Http\Controllers\GuanoTypePriceController::class, "store"])->middleware('check.permission:settings.guano|settings.manage');
        Route::put("guano-type-prices/{guanoTypePrice}", [App\Http\Controllers\GuanoTypePriceController::class, "update"])->middleware('check.permission:settings.guano|settings.manage');
        Route::delete("guano-type-prices/{guanoTypePrice}", [App\Http\Controllers\GuanoTypePriceController::class, "destroy"])->middleware('check.permission:settings.guano|settings.manage');
        #endregion
    
        #region Package Types
        Route::get("package-types", [App\Http\Controllers\PackageTypeController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|dashboard.view|settings.packages|settings.manage');
        Route::post("package-types", [App\Http\Controllers\PackageTypeController::class, "store"])->middleware('check.permission:settings.packages|settings.manage');
        Route::put("package-types/{packageType}", [App\Http\Controllers\PackageTypeController::class, "update"])->middleware('check.permission:settings.packages|settings.manage');
        Route::delete("package-types/{packageType}", [App\Http\Controllers\PackageTypeController::class, "destroy"])->middleware('check.permission:settings.packages|settings.manage');

        Route::get("package-secondary-configs", [App\Http\Controllers\PackageSecondaryConfigController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|dashboard.view|settings.packages|settings.manage');
        Route::post("package-secondary-configs", [App\Http\Controllers\PackageSecondaryConfigController::class, "store"])->middleware('check.permission:settings.packages|settings.manage');
        Route::put("package-secondary-configs/{id}", [App\Http\Controllers\PackageSecondaryConfigController::class, "update"])->middleware('check.permission:settings.packages|settings.manage');
        Route::delete("package-secondary-configs/{id}", [App\Http\Controllers\PackageSecondaryConfigController::class, "destroy"])->middleware('check.permission:settings.packages|settings.manage');
        Route::get("package-secondary-configs/active", [App\Http\Controllers\PackageSecondaryConfigController::class, "getActiveConfig"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|dashboard.view|settings.packages|settings.manage');

        Route::get("package-type-prices", [App\Http\Controllers\PackageTypePriceController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|dashboard.view|settings.packages|settings.manage');
        Route::get("package-type-prices/resolve", [App\Http\Controllers\PackageTypePriceController::class, "resolve"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|dashboard.view|settings.packages|settings.manage');
        Route::get("package-types/{packageType}/prices", [App\Http\Controllers\PackageTypePriceController::class, "index"])->middleware('check.permission:charges.view|production.view|shippings.view|warehouses.view|inventory.view|dashboard.view|settings.packages|settings.manage');
        Route::post("package-type-prices", [App\Http\Controllers\PackageTypePriceController::class, "store"])->middleware('check.permission:settings.packages|settings.manage');
        Route::post("package-types/{packageType}/prices", [App\Http\Controllers\PackageTypePriceController::class, "store"])->middleware('check.permission:settings.packages|settings.manage');
        Route::put("package-type-prices/{packageTypePrice}", [App\Http\Controllers\PackageTypePriceController::class, "update"])->middleware('check.permission:settings.packages|settings.manage');
        Route::delete("package-type-prices/{packageTypePrice}", [App\Http\Controllers\PackageTypePriceController::class, "destroy"])->middleware('check.permission:settings.packages|settings.manage');
        #endregion
    
        #region Bank Names
        Route::get("bank-names", [App\Http\Controllers\BankNameController::class, "index"])->middleware('check.permission:supplier_invoices.view|client_invoices.view|order_transfers.view|settings.banks|settings.manage');
        Route::post("bank-names", [App\Http\Controllers\BankNameController::class, "store"])->middleware('check.permission:settings.banks|settings.manage');
        Route::put("bank-names/{bankName}", [App\Http\Controllers\BankNameController::class, "update"])->middleware('check.permission:settings.banks|settings.manage');
        Route::delete("bank-names/{bankName}", [App\Http\Controllers\BankNameController::class, "destroy"])->middleware('check.permission:settings.banks|settings.manage');
        #endregion
    
        // ═══════════════════════════════════════════
        //  ORDER TRANSFER ROUTES
        // ═══════════════════════════════════════════
        Route::get("order-transfers/analytics", [App\Http\Controllers\OrderTransferController::class, "analytics"])->middleware('check.permission:order_transfers.view');
        Route::get("order-transfers", [App\Http\Controllers\OrderTransferController::class, "index"])->middleware('check.permission:order_transfers.view');
        Route::get("order-transfers/{orderTransfer}", [App\Http\Controllers\OrderTransferController::class, "show"])->middleware('check.permission:order_transfers.view');
        Route::post("order-transfers", [App\Http\Controllers\OrderTransferController::class, "store"])->middleware('check.permission:order_transfers.create');
        Route::put("order-transfers/{orderTransfer}", [App\Http\Controllers\OrderTransferController::class, "update"])->middleware('check.permission:order_transfers.edit');
        Route::delete("order-transfers", [App\Http\Controllers\OrderTransferController::class, "destroy"])->middleware('check.permission:order_transfers.delete');

        // ═══════════════════════════════════════════
        //  COMPANY SETTINGS ROUTES
        // ═══════════════════════════════════════════
        Route::get("company-settings", [App\Http\Controllers\CompanySettingController::class, "index"]);
        Route::put("company-settings", [App\Http\Controllers\CompanySettingController::class, "update"])->middleware('check.permission:settings.company|settings.manage');
        Route::post("company-settings/upload-logo", [App\Http\Controllers\CompanySettingController::class, "uploadLogo"])->middleware('check.permission:settings.company|settings.manage');
        Route::delete("company-settings/logo/{type}", [App\Http\Controllers\CompanySettingController::class, "deleteLogo"])->middleware('check.permission:settings.company|settings.manage');

        // ═══════════════════════════════════════════
        //  INVOICE LAYOUT SETTINGS ROUTES
        // ═══════════════════════════════════════════
        Route::get("invoice-layout-settings", [App\Http\Controllers\InvoiceLayoutSettingController::class, "index"])->middleware('check.permission:supplier_invoices.view|client_invoices.view|warehouses.storage_invoices|settings.company|settings.manage');
        Route::get("invoice-layout-settings/{type}", [App\Http\Controllers\InvoiceLayoutSettingController::class, "show"])->middleware('check.permission:supplier_invoices.view|client_invoices.view|warehouses.storage_invoices|settings.company|settings.manage');
        Route::put("invoice-layout-settings/{type}", [App\Http\Controllers\InvoiceLayoutSettingController::class, "update"])->middleware('check.permission:settings.company|settings.manage');
        Route::post("invoice-layout-settings/{type}/reset", [App\Http\Controllers\InvoiceLayoutSettingController::class, "reset"])->middleware('check.permission:settings.company|settings.manage');

        // ═══════════════════════════════════════════
        //  CUSTOM CHART ROUTES
        // ═══════════════════════════════════════════
        Route::get("custom-charts", [App\Http\Controllers\CustomChartController::class, "index"])->middleware('check.permission:dashboard.view|settings.charts|settings.manage');
        Route::post("custom-charts", [App\Http\Controllers\CustomChartController::class, "store"])->middleware('check.permission:settings.charts|settings.manage');
        Route::post("custom-charts/preview", [App\Http\Controllers\CustomChartController::class, "preview"])->middleware('check.permission:settings.charts|settings.manage');
        Route::post("custom-charts/reorder", [App\Http\Controllers\CustomChartController::class, "reorder"])->middleware('check.permission:settings.charts|settings.manage');
        Route::get("custom-charts/{customChart}", [App\Http\Controllers\CustomChartController::class, "show"])->middleware('check.permission:dashboard.view|settings.charts|settings.manage');
        Route::put("custom-charts/{customChart}", [App\Http\Controllers\CustomChartController::class, "update"])->middleware('check.permission:settings.charts|settings.manage');
        Route::delete("custom-charts/{customChart}", [App\Http\Controllers\CustomChartController::class, "destroy"])->middleware('check.permission:settings.charts|settings.manage');
        Route::get("custom-charts/{customChart}/data", [App\Http\Controllers\CustomChartController::class, "chartData"])->middleware('check.permission:dashboard.view|settings.charts|settings.manage');
        Route::post("custom-charts/{customChart}/duplicate", [App\Http\Controllers\CustomChartController::class, "duplicate"])->middleware('check.permission:settings.charts|settings.manage');
        Route::post("custom-charts/{customChart}/toggle-active", [App\Http\Controllers\CustomChartController::class, "toggleActive"])->middleware('check.permission:settings.charts|settings.manage');

        // ═══════════════════════════════════════════
        //  NOTIFICATION ROUTES
        // ═══════════════════════════════════════════
        Route::get("notifications", [App\Http\Controllers\NotificationController::class, "index"]);
        Route::get("notifications/unread-count", [App\Http\Controllers\NotificationController::class, "unreadCount"]);
        Route::get("notifications/{id}", [App\Http\Controllers\NotificationController::class, "show"])->whereNumber('id');
        Route::put("notifications/read-all", [App\Http\Controllers\NotificationController::class, "markAllAsRead"]);
        Route::put("notifications/{id}/read", [App\Http\Controllers\NotificationController::class, "markAsRead"]);

        // ═══════════════════════════════════════════
        //  WEB PUSH NOTIFICATION ROUTES
        // ═══════════════════════════════════════════
        Route::get("webpush/vapid-public-key", [App\Http\Controllers\WebPushController::class, "vapidPublicKey"]);
        Route::get("webpush/status", [App\Http\Controllers\WebPushController::class, "status"]);
        Route::get("webpush/devices", [App\Http\Controllers\WebPushController::class, "devices"]);
        Route::delete("webpush/devices/{subscription}", [App\Http\Controllers\WebPushController::class, "revokeDevice"])->whereNumber('subscription');
        Route::post("webpush/subscribe", [App\Http\Controllers\WebPushController::class, "subscribe"]);
        Route::post("webpush/unsubscribe", [App\Http\Controllers\WebPushController::class, "unsubscribe"]);
        Route::post("webpush/test", [App\Http\Controllers\WebPushController::class, "testNotification"]);

        // ═══════════════════════════════════════════
        //  AUDIT LOG ROUTES
        // ═══════════════════════════════════════════
        Route::get("audit-logs", [App\Http\Controllers\AuditLogController::class, "index"])->middleware('check.permission:users.manage');

        // ═══════════════════════════════════════════
        //  USER STATISTICS ROUTES
        // ═══════════════════════════════════════════
        Route::get("user-statistics", [App\Http\Controllers\UserStatisticsController::class, "index"])->middleware('check.permission:user_statistics.view|users.manage');
        // ═══════════════════════════════════════════
        //  JUPITER DASHBOARD ROUTES
        // ═══════════════════════════════════════════
        Route::get("jupiter-dashboard/chart-data", [App\Http\Controllers\JupiterDashboardController::class, "chartData"]);
        Route::get("jupiter-dashboard/filter-options", [App\Http\Controllers\JupiterDashboardController::class, "filterOptions"]);

        // ═══════════════════════════════════════════
        //  RECORD ISSUE ROUTES
        // ═══════════════════════════════════════════
        Route::get("record-issues", [App\Http\Controllers\RecordIssueController::class, "index"]);
        Route::get("record-issues/open", [App\Http\Controllers\RecordIssueController::class, "openIssues"]);
        Route::get("record-issues/unresolved-summary", [App\Http\Controllers\RecordIssueController::class, "unresolvedSummary"]);
        Route::get("record-issues/unresolved", [App\Http\Controllers\RecordIssueController::class, "unresolved"]);
        Route::get("record-issues/counts", [App\Http\Controllers\RecordIssueController::class, "openCounts"]);
        Route::post("record-issues/batch-counts", [App\Http\Controllers\RecordIssueController::class, "batchCounts"]);
        Route::post("record-issues", [App\Http\Controllers\RecordIssueController::class, "store"]);
        Route::put("record-issues/{recordIssue}", [App\Http\Controllers\RecordIssueController::class, "update"]);
        Route::post("record-issues/{recordIssue}/resolve", [App\Http\Controllers\RecordIssueController::class, "resolve"]);
        Route::delete("record-issues/{recordIssue}", [App\Http\Controllers\RecordIssueController::class, "destroy"]);

        // ═══════════════════════════════════════════
        //  COST CONFIGURATION ROUTES
        // ═══════════════════════════════════════════
        Route::get("cost-configurations/categories-and-sources", [App\Http\Controllers\CostConfigurationController::class, "categoriesAndSources"])->middleware('check.permission:charges.view|production.view|dashboard.view|settings.cost_configuration|settings.manage');
        Route::post("cost-configurations/evaluate", [App\Http\Controllers\CostConfigurationController::class, "evaluate"])->middleware('check.permission:charges.view|production.view|dashboard.view|settings.cost_configuration|settings.manage');
        Route::get("cost-configurations", [App\Http\Controllers\CostConfigurationController::class, "index"])->middleware('check.permission:charges.view|production.view|dashboard.view|settings.cost_configuration|settings.manage');
        Route::get("cost-configurations/{costConfiguration}", [App\Http\Controllers\CostConfigurationController::class, "show"])->middleware('check.permission:charges.view|production.view|dashboard.view|settings.cost_configuration|settings.manage');
        Route::post("cost-configurations", [App\Http\Controllers\CostConfigurationController::class, "store"])->middleware('check.permission:settings.cost_configuration|settings.manage');
        Route::match(["put", "patch"], "cost-configurations/{costConfiguration}", [App\Http\Controllers\CostConfigurationController::class, "update"])->middleware('check.permission:settings.cost_configuration|settings.manage');
        Route::delete("cost-configurations/{costConfiguration}", [App\Http\Controllers\CostConfigurationController::class, "destroy"])->middleware('check.permission:settings.cost_configuration|settings.manage');

        // ═══════════════════════════════════════════
        //  SPARE PARTS STOREKEEPER ROUTES
        // ═══════════════════════════════════════════
        Route::get("spare-part-categories", [App\Http\Controllers\SparePartController::class, "categoriesIndex"])->middleware('check.permission:spare_parts.view');
        Route::post("spare-part-categories", [App\Http\Controllers\SparePartController::class, "categoriesStore"])->middleware('check.permission:spare_parts.create');
        Route::post("spare-part-categories/bulk-delete", [App\Http\Controllers\SparePartController::class, "categoriesBulkDestroy"])->middleware('check.permission:spare_parts.delete');
        Route::put("spare-part-categories/{category}", [App\Http\Controllers\SparePartController::class, "categoriesUpdate"])->whereNumber('category')->middleware('check.permission:spare_parts.edit');
        Route::delete("spare-part-categories/{category}", [App\Http\Controllers\SparePartController::class, "categoriesDestroy"])->whereNumber('category')->middleware('check.permission:spare_parts.delete');

        Route::get("spare-part-movements", [App\Http\Controllers\SparePartController::class, "movementsIndex"])->middleware('check.permission:spare_parts.view');

        Route::get("spare-parts/summary", [App\Http\Controllers\SparePartController::class, "summary"])->middleware('check.permission:spare_parts.view');
        Route::get("spare-parts/next-reference", [App\Http\Controllers\SparePartController::class, "nextReference"])->middleware('check.permission:spare_parts.view');
        Route::post("spare-parts/bulk-delete", [App\Http\Controllers\SparePartController::class, "bulkDestroy"])->middleware('check.permission:spare_parts.delete');
        Route::get("spare-parts", [App\Http\Controllers\SparePartController::class, "index"])->middleware('check.permission:spare_parts.view');
        Route::get("spare-parts/{sparePart}", [App\Http\Controllers\SparePartController::class, "show"])->whereNumber('sparePart')->middleware('check.permission:spare_parts.view');
        Route::post("spare-parts", [App\Http\Controllers\SparePartController::class, "store"])->middleware('check.permission:spare_parts.create');
        Route::put("spare-parts/{sparePart}", [App\Http\Controllers\SparePartController::class, "update"])->whereNumber('sparePart')->middleware('check.permission:spare_parts.edit');
        Route::delete("spare-parts/{sparePart}", [App\Http\Controllers\SparePartController::class, "destroy"])->whereNumber('sparePart')->middleware('check.permission:spare_parts.delete');

        Route::post("spare-parts/{sparePart}/stock-in", [App\Http\Controllers\SparePartController::class, "stockIn"])->whereNumber('sparePart')->middleware('check.permission:spare_parts.stock_in');
        Route::post("spare-parts/{sparePart}/stock-out", [App\Http\Controllers\SparePartController::class, "stockOut"])->whereNumber('sparePart')->middleware('check.permission:spare_parts.stock_out');
        Route::post("spare-parts/{sparePart}/adjust", [App\Http\Controllers\SparePartController::class, "adjust"])->whereNumber('sparePart')->middleware('check.permission:spare_parts.edit|spare_parts.stock_in|spare_parts.stock_out');

        // ═══════════════════════════════════════════
        //  HOME DASHBOARD OVERVIEW ROUTE
        // ═══════════════════════════════════════════
        Route::get("home/overview", [App\Http\Controllers\HomeController::class, "overview"]);

        // ═══════════════════════════════════════════
        //  AI MUTATION SAFETY FOUNDATION & STAGE 4B/4D PILOT ROUTES
        // ═══════════════════════════════════════════
        Route::prefix('ai/mutations')->group(function () {
            Route::get('status', [AiMutationFoundationController::class, 'status'])
                ->middleware('throttle:ai-attachment-read');
            Route::get('proposals', [AiMutationFoundationController::class, 'index'])
                ->middleware('throttle:ai-attachment-read');
            Route::post('spare-parts/proposals', [AiMutationFoundationController::class, 'proposeSpareParts'])
                ->middleware('throttle:ai-attachment-upload');
            Route::post('charges/proposals', [AiMutationFoundationController::class, 'proposeCharges'])
                ->middleware('throttle:ai-attachment-upload');
            Route::post('production/proposals', [AiMutationFoundationController::class, 'proposeProduction'])
                ->middleware('throttle:ai-attachment-upload');
            Route::post('shippings/proposals', [AiMutationFoundationController::class, 'proposeShippings'])
                ->middleware('throttle:ai-attachment-upload');
            Route::post('trash/proposals', [AiMutationFoundationController::class, 'proposeTrash'])
                ->middleware('throttle:ai-attachment-upload');
            Route::get('proposals/{uuid}', [AiMutationFoundationController::class, 'show'])
                ->middleware('throttle:ai-attachment-read');
            Route::post('proposals/{uuid}/confirm', [AiMutationFoundationController::class, 'confirm'])
                ->middleware('throttle:ai-attachment-upload');
            Route::post('proposals/{uuid}/cancel', [AiMutationFoundationController::class, 'cancel'])
                ->middleware('throttle:ai-attachment-upload');
            Route::post('proposals/{uuid}/execute', [AiMutationFoundationController::class, 'execute'])
                ->middleware('throttle:ai-attachment-upload');
            Route::post('proposals/{uuid}/rollback', [AiMutationFoundationController::class, 'rollback'])
                ->middleware('throttle:ai-attachment-upload');
            Route::get('audit', [AiMutationFoundationController::class, 'auditLogs'])
                ->middleware('throttle:ai-attachment-read');
        });

        // ═══════════════════════════════════════════
        //  STAGE 5A AI DATA ENTRY ENGINE ROUTES
        // ═══════════════════════════════════════════
        Route::prefix('ai/data-entry')->group(function () {
            Route::get('tables', [AiDataEntryController::class, 'tables'])
                ->middleware('throttle:ai-attachment-read');
            Route::post('batches/propose', [AiDataEntryController::class, 'propose'])
                ->middleware('throttle:ai-attachment-upload');
            Route::get('batches/{batch}', [AiDataEntryController::class, 'show'])
                ->middleware('throttle:ai-attachment-read');
            Route::post('batches/{batch}/resume', [AiDataEntryController::class, 'resume'])
                ->middleware('throttle:ai-attachment-upload');
            Route::post('batches/{batch}/rollback', [AiDataEntryController::class, 'rollback'])
                ->middleware('throttle:ai-attachment-upload');
        });

        // ═══════════════════════════════════════════
        //  BUSINESS KNOWLEDGE & RULES CENTER ROUTES
        // ═══════════════════════════════════════════
        Route::prefix('ai/business-knowledge')->group(function () {
            Route::get('capabilities', [AiBusinessKnowledgeController::class, 'capabilities']);
            Route::get('sources', [AiBusinessKnowledgeController::class, 'sources']);

            Route::get('rules', [AiBusinessKnowledgeController::class, 'indexRules']);
            Route::post('rules', [AiBusinessKnowledgeController::class, 'storeRule']);
            Route::get('rules/{rule}', [AiBusinessKnowledgeController::class, 'showRule'])->whereNumber('rule');
            Route::post('rules/{rule}/versions', [AiBusinessKnowledgeController::class, 'storeVersion'])->whereNumber('rule');
            Route::post('rules/{rule}/rollback', [AiBusinessKnowledgeController::class, 'rollbackRule'])->whereNumber('rule');
            Route::post('rules/{rule}/archive', [AiBusinessKnowledgeController::class, 'archiveRule'])->whereNumber('rule');

            Route::put('versions/{version}', [AiBusinessKnowledgeController::class, 'updateVersion'])->whereNumber('version');
            Route::post('versions/{version}/submit', [AiBusinessKnowledgeController::class, 'submitVersion'])->whereNumber('version');
            Route::post('versions/{version}/approve', [AiBusinessKnowledgeController::class, 'approveVersion'])->whereNumber('version');
            Route::post('versions/{version}/reject', [AiBusinessKnowledgeController::class, 'rejectVersion'])->whereNumber('version');
            Route::post('versions/{version}/tests', [AiBusinessKnowledgeController::class, 'saveVersionTests'])->whereNumber('version');
            Route::post('versions/{version}/run-tests', [AiBusinessKnowledgeController::class, 'runVersionTests'])->whereNumber('version');
            Route::post('versions/{version}/preview-period', [AiBusinessKnowledgeController::class, 'previewPeriod'])->whereNumber('version');

            Route::get('notes', [AiBusinessKnowledgeController::class, 'indexNotes']);
            Route::post('notes', [AiBusinessKnowledgeController::class, 'storeNote']);
            Route::put('notes/{note}', [AiBusinessKnowledgeController::class, 'updateNote'])->whereNumber('note');
            Route::post('notes/{note}/submit', [AiBusinessKnowledgeController::class, 'submitNote'])->whereNumber('note');
            Route::post('notes/{note}/approve', [AiBusinessKnowledgeController::class, 'approveNote'])->whereNumber('note');
            Route::post('notes/{note}/reject', [AiBusinessKnowledgeController::class, 'rejectNote'])->whereNumber('note');
            Route::post('notes/{note}/archive', [AiBusinessKnowledgeController::class, 'archiveNote'])->whereNumber('note');

            Route::get('usage-logs', [AiBusinessKnowledgeController::class, 'usageLogs']);
        });

        // ═══════════════════════════════════════════
        //  AI SEGMENT CAPABILITIES (FRESH DB, ZERO BYPASS)
        // ═══════════════════════════════════════════
        Route::get('ai/segments/capabilities', [AiAssistantController::class, 'segmentCapabilities']);

        // ═══════════════════════════════════════════
        //  AI CHAT SEGMENT ROUTES (EXPLICIT ZERO-BYPASS RBAC)
        // ═══════════════════════════════════════════
        Route::prefix('ai')->middleware(['check.ai.segment:chat'])->group(function () {
            // Models Discovery & On-Demand Loading
            Route::get('models', [AiAssistantController::class, 'models']);
            Route::post('models/load', [AiAssistantController::class, 'loadModel']);
            Route::post('models/unload', [AiAssistantController::class, 'unloadModel']);

            // Authorized Routes Inspection
            Route::get('routes', [AiAssistantController::class, 'routes']);

            // Native Agent Tools & Execution Audit Trail
            Route::get('tools', [AiAssistantController::class, 'tools']);
            Route::get('tool-calls', [AiAssistantController::class, 'toolCalls']);

            // Multimodal Attachments (strict owner-scoped + rate limited)
            Route::post('attachments', [AiAssistantController::class, 'uploadAttachment'])
                ->middleware('throttle:ai-attachment-upload');
            Route::get('attachments/{uuid}', [AiAssistantController::class, 'showAttachment'])
                ->middleware('throttle:ai-attachment-read');
            Route::get('attachments/{uuid}/preview', [AiAssistantController::class, 'previewAttachment'])
                ->middleware('throttle:ai-attachment-read');
            Route::get('attachments/{uuid}/download', [AiAssistantController::class, 'downloadAttachment'])
                ->middleware('throttle:ai-attachment-read');
            Route::delete('attachments/{uuid}', [AiAssistantController::class, 'deleteAttachment'])
                ->middleware('throttle:ai-attachment-read');

            // Server-Side Tabular Exports (strict owner + live RBAC + rate limited)
            Route::get('exports/{uuid}/download', [AiExportController::class, 'download'])
                ->middleware('throttle:ai-attachment-read');

            // CoT SSE Streaming & Synchronous Chat
            Route::post('chat/stream', [AiAssistantController::class, 'chatStream']);
            Route::post('chat', [AiAssistantController::class, 'chat']);

            // Private Voice-to-Text (Stateless LAN ASR)
            Route::get('voice/capabilities', [AiVoiceController::class, 'capabilities'])
                ->middleware('throttle:ai-voice-read');
            Route::post('voice/transcribe', [AiVoiceController::class, 'transcribe'])
                ->middleware('throttle:ai-voice-transcribe');
            Route::post('transcribe', [AiVoiceController::class, 'transcribe'])
                ->middleware('throttle:ai-voice-transcribe');

            // Role-Gated Unlimited CRUD Execution
            Route::post('actions/execute', [AiAssistantController::class, 'executeAction']);

            // Conversations Management
            Route::get('conversations', [AiAssistantController::class, 'conversations']);
            Route::post('conversations', [AiAssistantController::class, 'createConversation']);
            Route::delete('conversations', [AiAssistantController::class, 'clearConversations']);
            Route::delete('conversations/{id}', [AiAssistantController::class, 'deleteConversation'])->whereNumber('id');
            Route::get('conversations/{id}/messages', [AiAssistantController::class, 'conversationMessages'])->whereNumber('id');

            // Messages Feedback & Deletion (Single + Multi-Select Bulk)
            Route::post('messages/bulk-delete', [AiAssistantController::class, 'bulkDeleteMessages']);
            Route::post('messages/{id}/feedback', [AiAssistantController::class, 'messageFeedback'])->whereNumber('id');
            Route::delete('messages/{id}', [AiAssistantController::class, 'deleteMessage'])->whereNumber('id');
        });

        // ═══════════════════════════════════════════
        //  AI TRIGGERS SEGMENT ROUTES (EXPLICIT ZERO-BYPASS RBAC)
        // ═══════════════════════════════════════════
        Route::prefix('ai/triggers')->group(function () {
            Route::get('/', [AiTriggerController::class, 'index'])
                ->middleware(['check.ai.segment:triggers.view']);
            Route::get('/{id}/logs', [AiTriggerController::class, 'logs'])
                ->whereNumber('id')
                ->middleware(['check.ai.segment:triggers.view']);
            Route::post('/', [AiTriggerController::class, 'store'])
                ->middleware(['check.ai.segment:triggers.create']);
            Route::patch('/{id}', [AiTriggerController::class, 'update'])
                ->whereNumber('id')
                ->middleware(['check.ai.segment:triggers.edit']);
            Route::post('/{id}/evaluate', [AiTriggerController::class, 'evaluate'])
                ->whereNumber('id')
                ->middleware(['check.ai.segment:triggers.edit']);
            Route::delete('/{id}', [AiTriggerController::class, 'destroy'])
                ->whereNumber('id')
                ->middleware(['check.ai.segment:triggers.delete']);
        });

        // ═══════════════════════════════════════════
        //  AI PROACTIVE / ALERTS SEGMENT ROUTES (EXPLICIT ZERO-BYPASS RBAC)
        // ═══════════════════════════════════════════
        Route::prefix('ai/proactive')->group(function () {
            Route::middleware(['check.ai.segment:proactive.view'])->group(function () {
                Route::get('alerts', [AiProactiveController::class, 'alerts']);
                Route::get('alerts/{alertUuid}', [AiProactiveController::class, 'showAlert'])
                    ->where('alertUuid', '[A-Za-z0-9\-]+');
                Route::post('alerts/{alert}/read', [AiProactiveController::class, 'markRead'])->whereNumber('alert');
                Route::post('alerts/{alert}/dismiss', [AiProactiveController::class, 'dismiss'])->whereNumber('alert');
                Route::post('alerts/{alert}/prepare-proposal', [AiProactiveController::class, 'prepareProposal'])->whereNumber('alert');
                Route::get('preferences', [AiProactiveController::class, 'preferences']);
                Route::put('preferences', [AiProactiveController::class, 'updatePreferences']);
                Route::get('observability', [AiProactiveController::class, 'observability']);
                Route::get('reports', [AiProactiveController::class, 'reports']);
                Route::get('reports/{report}/export', [AiProactiveController::class, 'exportReport'])->whereNumber('report');
            });

            Route::middleware(['check.ai.segment:proactive.run'])->group(function () {
                Route::post('run', [AiProactiveController::class, 'runMonitors']);
                Route::post('reports/daily', [AiProactiveController::class, 'generateDailyReport']);
            });
        });
    }
);
#endregion
