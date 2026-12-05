<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\SupportTicket;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class SupportActivity implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public int $ticketId,
        public int $requesterId,
        public string $activity,
        public string $senderType,
        public int $senderId,
        public int $tenantId,
        public string $ticketKind = 'request',
        public ?int $assignedTenantUserId = null,
    ) {}

    public static function afterCommit(
        SupportTicket $ticket,
        string $activity,
        string $senderType,
        int $senderId,
    ): void {
        DB::afterCommit(function () use ($ticket, $activity, $senderType, $senderId): void {
            try {
                broadcast(new self(
                    (int) $ticket->getKey(),
                    (int) $ticket->requester_user_id,
                    $activity,
                    $senderType,
                    $senderId,
                    (int) $ticket->tenant_id,
                    $ticket->kind,
                    $ticket->assigned_tenant_user_id === null
                        ? null
                        : (int) $ticket->assigned_tenant_user_id,
                ));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function broadcastOn(): array
    {
        if ($this->ticketKind === 'organization_chat') {
            $channels = [
                new PrivateChannel('organization-chat.thread.'.$this->ticketId),
                new PrivateChannel('organization-chat.user.'.$this->requesterId),
            ];
            if ($this->activity === 'assigned' || $this->assignedTenantUserId === null) {
                $channels[] = new PrivateChannel('organization-chat.tenant.'.$this->tenantId);
            } elseif ($this->assignedTenantUserId !== null) {
                $channels[] = new PrivateChannel('organization-chat.user.'.$this->assignedTenantUserId);
            }

            return $channels;
        }

        if ($this->activity === 'read') {
            return [new PrivateChannel('support.user.'.$this->requesterId)];
        }

        if ($this->activity === 'platform_read') {
            return [new PrivateChannel('platform.support.queue')];
        }

        return [
            new PrivateChannel('support.ticket.'.$this->ticketId),
            new PrivateChannel('support.user.'.$this->requesterId),
            new PrivateChannel('platform.support.queue'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'support.activity';
    }

    public function broadcastWith(): array
    {
        return [
            'ticket_id' => $this->ticketId,
            'tenant_id' => $this->tenantId,
            'activity' => $this->activity,
            'sender_type' => $this->senderType,
            'sender_id' => $this->senderId,
        ];
    }
}
