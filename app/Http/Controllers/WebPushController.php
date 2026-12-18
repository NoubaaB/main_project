<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Services\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WebPushController extends Controller
{
    protected WebPushService $webPushService;

    public function __construct(WebPushService $webPushService)
    {
        $this->webPushService = $webPushService;
    }

    /**
     * Return VAPID Public Key so frontend can initialize PushManager.
     */
    public function vapidPublicKey(): JsonResponse
    {
        $publicKey = config('webpush.vapid.public_key');

        return response()->json([
            'status'     => true,
            'publicKey'  => $publicKey,
        ]);
    }

    /**
     * Store or update a Web Push subscription for the authenticated user.
     */
    public function subscribe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint'         => 'required|string',
            'keys.p256dh'      => 'required|string',
            'keys.auth'        => 'required|string',
            'content_encoding' => 'nullable|string',
        ]);

        $userId = Auth::id();
        $endpoint = $validated['endpoint'];
        $publicKey = $validated['keys']['p256dh'];
        $authToken = $validated['keys']['auth'];
        $contentEncoding = $validated['content_encoding'] ?? 'aes128gcm';
        $userAgent = $request->userAgent();

        // Update existing device subscription or create new
        $subscription = PushSubscription::updateOrCreate(
            ['endpoint' => $endpoint],
            [
                'user_id'          => $userId,
                'public_key'       => $publicKey,
                'auth_token'       => $authToken,
                'content_encoding' => $contentEncoding,
                'user_agent'       => $userAgent,
            ]
        );

        return response()->json([
            'status'  => true,
            'message' => 'Web push subscription registered successfully.',
            'data'    => [
                'id'         => $subscription->id,
                'created_at' => $subscription->created_at,
            ]
        ]);
    }

    /**
     * Remove a Web Push subscription for the given endpoint.
     */
    public function unsubscribe(Request $request): JsonResponse
    {
        $request->validate([
            'endpoint' => 'required|string',
        ]);

        $userId = Auth::id();
        $endpoint = $request->input('endpoint');

        PushSubscription::where('endpoint', $endpoint)
            ->where('user_id', $userId)
            ->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Web push subscription removed successfully.'
        ]);
    }

    /**
     * Get current user's push notification subscription status.
     */
    public function status(Request $request): JsonResponse
    {
        $userId = (int) Auth::id();
        $currentEndpoint = trim((string) ($request->query('endpoint') ?: $request->header('X-Push-Endpoint', '')));
        $devices = $this->serializeUserDevices($userId, $currentEndpoint);

        return response()->json([
            'status'        => true,
            'is_subscribed' => count($devices) > 0,
            'device_count'  => count($devices),
            'devices'       => $devices,
        ]);
    }

    /**
     * List the authenticated user's registered push devices with safe, masked fields only.
     */
    public function devices(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $currentEndpoint = trim((string) ($request->query('endpoint') ?: $request->header('X-Push-Endpoint', '')));
        $devices = $this->serializeUserDevices((int) $user->id, $currentEndpoint);

        return response()->json([
            'status'       => true,
            'devices'      => $devices,
            'device_count' => count($devices),
        ]);
    }

    /**
     * Revoke a specific push subscription owned by the authenticated user.
     */
    public function revokeDevice(Request $request, PushSubscription $subscription): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        if ((int) $subscription->user_id !== (int) $user->id) {
            return response()->json([
                'status'  => false,
                'message' => 'You do not have permission to revoke this push subscription.',
            ], 403);
        }

        $deletedId = (int) $subscription->id;
        $subscription->delete();

        return response()->json([
            'status'     => true,
            'message'    => 'Device push subscription revoked successfully.',
            'deleted_id' => $deletedId,
        ]);
    }

    /**
     * Send an instant test Web Push notification to current user's subscribed devices.
     */
    public function testNotification(): JsonResponse
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $payload = [
            'title'   => 'Jupiter ERP • Test Push Notification',
            'body'    => "Hello {$user->name}! Web Push notifications are active and ready.",
            'icon'    => '/images/jupiter-logo.png',
            'badge'   => '/favicon.ico',
            'tag'     => 'jupiter-test-' . time(),
            'renotify'=> true,
            'data'    => [
                'model'     => 'System',
                'action'    => 'test',
                'record_id' => 0,
                'url'       => '/',
                'timestamp' => time() * 1000,
            ],
        ];

        $sentCount = $this->webPushService->sendToUser($user->id, $payload);

        return response()->json([
            'status'     => true,
            'message'    => "Test notification dispatched to {$sentCount} device(s).",
            'sent_count' => $sentCount,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function serializeUserDevices(int $userId, string $currentEndpoint = ''): array
    {
        return PushSubscription::query()
            ->where('user_id', $userId)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->map(function (PushSubscription $sub) use ($currentEndpoint): array {
                $endpoint = (string) $sub->endpoint;
                $isCurrent = $currentEndpoint !== '' && hash_equals($currentEndpoint, $endpoint);

                return [
                    'id'               => (int) $sub->id,
                    'endpoint_hint'    => $this->maskEndpoint($endpoint),
                    'user_agent'       => (string) ($sub->user_agent ?? ''),
                    'device_label'     => $this->summarizeUserAgent((string) ($sub->user_agent ?? '')),
                    'content_encoding' => (string) ($sub->content_encoding ?: 'aes128gcm'),
                    'created_at'       => $sub->created_at?->toIso8601String(),
                    'updated_at'       => $sub->updated_at?->toIso8601String(),
                    'is_current'       => $isCurrent,
                ];
            })
            ->values()
            ->all();
    }

    private function maskEndpoint(string $endpoint): string
    {
        $trimmed = trim($endpoint);
        if ($trimmed === '') {
            return 'unknown';
        }

        $host = parse_url($trimmed, PHP_URL_HOST) ?: 'push-endpoint';
        $tail = strlen($trimmed) > 8 ? substr($trimmed, -8) : $trimmed;

        return "{$host}…{$tail}";
    }

    private function summarizeUserAgent(string $ua): string
    {
        if (trim($ua) === '') {
            return 'Unknown Device';
        }

        $browser = 'Browser';
        if (str_contains($ua, 'Edg/')) {
            $browser = 'Edge';
        } elseif (str_contains($ua, 'OPR/') || str_contains($ua, 'Opera')) {
            $browser = 'Opera';
        } elseif (str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/')) {
            $browser = 'Chrome';
        } elseif (str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS/')) {
            $browser = 'Firefox';
        } elseif (str_contains($ua, 'Safari/')) {
            $browser = 'Safari';
        }

        $os = 'Desktop';
        if (str_contains($ua, 'iPhone') || str_contains($ua, 'iPad')) {
            $os = 'iOS';
        } elseif (str_contains($ua, 'Android')) {
            $os = 'Android';
        } elseif (str_contains($ua, 'Windows')) {
            $os = 'Windows';
        } elseif (str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh')) {
            $os = 'macOS';
        } elseif (str_contains($ua, 'Linux')) {
            $os = 'Linux';
        }

        return "{$browser} on {$os}";
    }
}
