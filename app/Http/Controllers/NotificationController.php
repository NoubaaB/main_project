<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Services\Charges\ChargeReminderPermissionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class NotificationController extends Controller
{
    private ChargeReminderPermissionGuard $chargeReminderGuard;

    public function __construct(?ChargeReminderPermissionGuard $chargeReminderGuard = null)
    {
        $this->chargeReminderGuard = $chargeReminderGuard ?? app(ChargeReminderPermissionGuard::class);
    }

    /**
     * Get paginated notifications for the authenticated user.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $perPage = $request->input('per_page', 50);

        $notifications = Notification::forUser($user->id)
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $hasChargePermission = $user !== null
            && $this->chargeReminderGuard->hasExplicitPermission($user, 'charges.view');

        if (!$hasChargePermission) {
            $notifications->getCollection()->transform(function (Notification $notif) {
                if ($notif->type === 'charge_reminder') {
                    $notif->data = [
                        'redacted' => true,
                        'permission_denied' => true,
                    ];
                    $notif->setAttribute('permission_denied', true);
                }

                return $notif;
            });
        }

        return response()->json($notifications);
    }

    /**
     * Show a single notification owned by the authenticated user with fresh explicit permission recheck.
     */
    public function show(Request $request, int $id)
    {
        $user = $request->user();
        $notification = Notification::where('id', $id)
            ->where('user_id', Auth::id())
            ->first();

        if ($notification === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Notification not found.',
            ], 404);
        }

        if ($notification->type === 'charge_reminder') {
            if ($user === null || !$this->chargeReminderGuard->hasExplicitPermission($user, 'charges.view')) {
                return response()->json([
                    'ok' => false,
                    'permission_denied' => true,
                    'required_permission' => 'charges.view',
                    'message' => 'You do not have explicit permission (charges.view) to view this charge reminder notification.',
                ], 403);
            }
        }

        return response()->json([
            'ok' => true,
            'notification' => $notification,
        ]);
    }

    /**
     * Get unread notification count.
     */
    public function unreadCount()
    {
        $count = Notification::forUser(Auth::id())
            ->unread()
            ->count();

        return response()->json(['count' => $count]);
    }

    /**
     * Mark a single notification as read.
     */
    public function markAsRead($id)
    {
        $notification = Notification::where('id', $id)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        $notification->markAsRead();

        return response()->json(['success' => true]);
    }

    /**
     * Mark all notifications as read for the authenticated user.
     */
    public function markAllAsRead()
    {
        Notification::forUser(Auth::id())
            ->unread()
            ->update(['read_at' => now()]);

        return response()->json(['success' => true]);
    }
}
