<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserNotificationController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->memberships()->where('role', Role::Customer->value)->exists(), 403);

        $notifications = UserNotification::query()
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->latest('created_at')
            ->limit(100)
            ->get(['id', 'booking_id', 'message', 'created_at']);

        return response()->json(['data' => $notifications]);
    }
}
