<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Models\Membership;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserNotificationController
{
    public function index(Request $request): JsonResponse
    {
        $this->membership($request);
        $notifications = UserNotification::query()
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->latest('created_at')
            ->latest('id')
            ->limit(100)
            ->get(['id', 'booking_id', 'message', 'created_at', 'read_at']);

        return response()->json(['data' => $notifications]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $this->membership($request);
        $count = UserNotification::query()
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->whereNull('read_at')
            ->count();

        return response()->json(['data' => ['count' => $count]]);
    }

    public function markRead(Request $request, int $notificationId): JsonResponse
    {
        $this->membership($request);
        $notification = UserNotification::query()
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->findOrFail($notificationId);
        $notification->update(['read_at' => now()]);

        return response()->json(['data' => ['read' => true]]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $this->membership($request);
        $updated = UserNotification::query()
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['data' => ['updated' => $updated]]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $membership = $this->membership($request);

        return response()->json(['data' => [
            'browser_toasts_enabled' => $membership->browser_toasts_enabled,
            'telegram_notifications_enabled' => $membership->telegram_notifications_enabled,
        ]]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $membership = $this->membership($request);
        $isOrganizationMember = \in_array(
            $membership->role,
            [Role::Owner, Role::Manager, Role::Staff],
            true,
        );
        $rules = ['browser_toasts_enabled' => ['required', 'boolean']];
        if ($isOrganizationMember) {
            $rules['telegram_notifications_enabled'] = ['required', 'boolean'];
        }

        $data = $request->validate($rules);
        $membership->browser_toasts_enabled = $data['browser_toasts_enabled'];
        if ($isOrganizationMember) {
            $membership->telegram_notifications_enabled = $data['telegram_notifications_enabled'];
        }
        $membership->save();

        return response()->json(['data' => [
            'browser_toasts_enabled' => $membership->browser_toasts_enabled,
            'telegram_notifications_enabled' => $membership->telegram_notifications_enabled,
        ]]);
    }

    private function membership(Request $request): Membership
    {
        return Membership::query()
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->firstOrFail();
    }
}
