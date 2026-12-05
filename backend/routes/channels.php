<?php

use App\Enums\Role;
use App\Models\PlatformUser;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('support.user.{userId}', function (User $user, int $userId): bool {
    return (int) $user->getAuthIdentifier() === $userId;
}, ['guards' => ['sanctum']]);

Broadcast::channel('organization-chat.user.{userId}', function (User $user, int $userId): bool {
    return (int) $user->getAuthIdentifier() === $userId;
}, ['guards' => ['sanctum']]);

Broadcast::channel('organization-chat.tenant.{tenantId}', function (User $user, int $tenantId): bool {
    $membership = $user->memberships()->first();

    return $membership !== null
        && (int) $membership->tenant_id === $tenantId
        && $membership->role->canManageTenant();
}, ['guards' => ['sanctum']]);

Broadcast::channel('organization-chat.thread.{ticketId}', function (User $user, int $ticketId): bool {
    $membership = $user->memberships()->first();
    if ($membership === null) {
        return false;
    }

    $ticket = SupportTicket::query()->whereKey($ticketId)->where('kind', 'organization_chat');
    if ($membership->role === Role::Customer) {
        return $ticket->where('requester_user_id', $user->getAuthIdentifier())->exists();
    }

    return $membership->role->canManageTenant() && $ticket->exists();
}, ['guards' => ['sanctum']]);

Broadcast::channel('support.ticket.{ticketId}', function (User|PlatformUser $user, int $ticketId): bool {
    if ($user instanceof PlatformUser) {
        return $user->disabled_at === null
            && SupportTicket::query()->withoutGlobalScopes()->whereKey($ticketId)->exists();
    }

    $membership = $user->memberships()->first();
    if ($membership === null) {
        return false;
    }

    $ticket = SupportTicket::query()->whereKey($ticketId);
    if ($membership->role === Role::Customer) {
        return $ticket->where('requester_type', 'customer')
            ->where('kind', '!=', 'organization_chat')
            ->where('requester_user_id', $user->getAuthIdentifier())
            ->exists();
    }

    if ($membership->role->canManageTenant()) {
        return $ticket->where(function ($query) use ($user): void {
            $query->where(function ($organizationTickets) use ($user): void {
                $organizationTickets->where('requester_type', 'organization')
                    ->where('requester_user_id', $user->getAuthIdentifier())
                    ->where('kind', '!=', 'owner_chat');
            })->orWhere(function ($ownerChats) use ($user): void {
                $ownerChats->where('kind', 'owner_chat')
                    ->where('requester_user_id', $user->getAuthIdentifier());
            });
        })->exists();
    }

    return false;
}, ['guards' => ['sanctum', 'platform']]);

Broadcast::channel('platform.support.queue', function (PlatformUser $user): bool {
    return $user->disabled_at === null;
}, ['guards' => ['platform']]);
