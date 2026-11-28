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
