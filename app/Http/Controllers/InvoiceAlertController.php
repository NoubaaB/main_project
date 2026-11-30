<?php

namespace App\Http\Controllers;

use App\Services\InvoiceSettlementService;
use Illuminate\Http\Request;

class InvoiceAlertController extends Controller
{
    public function __construct(
        private ?InvoiceSettlementService $settlementService = null
    ) {
        $this->settlementService ??= app(InvoiceSettlementService::class);
    }

    /**
     * GET /api/invoices/due-alerts
     * Returns overdue and due-today supplier/client invoices scoped to the user's permissions.
     */
    public function dueAlerts(Request $request)
    {
        $summary = $this->settlementService->getDueAlertsSummary($request->user());
        return response()->json($summary, 200);
    }

    /**
     * POST /api/invoices/check-due-alerts
     * Triggers an immediate due-invoice notification sync and returns fresh alerts summary.
     */
    public function checkDueAlerts(Request $request)
    {
        $syncResult = $this->settlementService->syncDueNotifications(true);
        $userSummary = $this->settlementService->getDueAlertsSummary($request->user());

        return response()->json([
            'sync' => $syncResult,
            'created_count' => $syncResult['created_count'] ?? 0,
            'notifications_created' => $syncResult['created_count'] ?? 0,
            'resolved_count' => $syncResult['resolved_count'] ?? 0,
            ...$userSummary,
        ], 200);
    }
}
