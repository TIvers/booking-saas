<?php

declare(strict_types=1);

use App\Events\SupportActivity;
use Illuminate\Broadcasting\PrivateChannel;

it('broadcasts support activity without including message contents', function () {
    $activity = new SupportActivity(
        ticketId: 17,
        requesterId: 23,
        activity: 'message',
        senderType: 'platform_user',
        senderId: 4,
        tenantId: 8,
    );

    expect($activity->broadcastWith())->toBe([
        'ticket_id' => 17,
        'tenant_id' => 8,
        'activity' => 'message',
        'sender_type' => 'platform_user',
        'sender_id' => 4,
    ])->and($activity->broadcastOn())->toHaveCount(3)
        ->and($activity->broadcastOn()[0])->toBeInstanceOf(PrivateChannel::class);
});

it('broadcasts read receipts only to the requester notification channel', function () {
    $activity = new SupportActivity(
        ticketId: 17,
        requesterId: 23,
        activity: 'read',
        senderType: 'user',
        senderId: 23,
        tenantId: 8,
    );

    expect($activity->broadcastOn())->toHaveCount(1)
        ->and($activity->broadcastOn()[0]->name)->toBe('private-support.user.23');
});

it('broadcasts operator read receipts to the platform queue only', function () {
    $activity = new SupportActivity(
        ticketId: 17,
        requesterId: 23,
        activity: 'platform_read',
        senderType: 'platform_user',
        senderId: 4,
        tenantId: 8,
    );

    expect($activity->broadcastOn())->toHaveCount(1)
        ->and($activity->broadcastOn()[0]->name)->toBe('private-platform.support.queue');
});

it('broadcasts assigned organization chats only to the client and assigned employee', function () {
    $activity = new SupportActivity(
        ticketId: 17,
        requesterId: 23,
        activity: 'message',
        senderType: 'user',
        senderId: 23,
        tenantId: 8,
        ticketKind: 'organization_chat',
        assignedTenantUserId: 42,
    );

    expect(collect($activity->broadcastOn())->pluck('name')->all())->toBe([
        'private-organization-chat.thread.17',
        'private-organization-chat.user.23',
        'private-organization-chat.user.42',
    ]);
});

it('notifies the organization queue for unassigned customer chats', function () {
    $activity = new SupportActivity(
        ticketId: 17,
        requesterId: 23,
        activity: 'message',
        senderType: 'user',
        senderId: 23,
        tenantId: 8,
        ticketKind: 'organization_chat',
    );

    expect(collect($activity->broadcastOn())->pluck('name')->all())->toBe([
        'private-organization-chat.thread.17',
        'private-organization-chat.user.23',
        'private-organization-chat.tenant.8',
    ]);
});
