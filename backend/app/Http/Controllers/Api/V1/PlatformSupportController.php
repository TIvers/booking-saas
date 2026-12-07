<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\ResolveDisputeAction;
use App\Actions\Support\CreateSupportMessageAction;
use App\Enums\PlatformRole;
use App\Enums\Role;
use App\Events\SupportActivity;
use App\Models\Dispute;
use App\Models\Membership;
use App\Models\PlatformUser;
use App\Models\SupportMessage;
use App\Models\SupportMessageAttachment;
use App\Models\SupportTicket;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PlatformSupportController
{
    public function index(Request $request): JsonResponse
    {
        $query = SupportTicket::query()->withoutGlobalScopes();
        $query->where('kind', '!=', 'organization_chat');
        $status = $request->query('status');
        if (is_string($status) && $status !== '') {
            validator(['status' => $status], ['status' => [Rule::in(['open', 'assigned', 'resolved', 'closed'])]])
                ->validate();
            $query->where('status', $status);
        } else {
            $query->whereIn('status', ['open', 'assigned']);
        }

        $tickets = $query->orderByDesc('created_at')->limit(200)->get();
        $operatorId = (int) $request->user('platform')->getAuthIdentifier();
        $assignedTicketIds = $tickets
            ->filter(fn (SupportTicket $ticket): bool => in_array($ticket->status, ['open', 'assigned'], true)
                && (int) $ticket->assigned_platform_user_id === $operatorId)
            ->pluck('id')
            ->all();
        $unreadCounts = $this->unreadMessageCounts($assignedTicketIds, $operatorId);

        $data = $tickets->map(function (SupportTicket $ticket) use ($unreadCounts): array {
            $tenant = $this->setTenantContext((int) $ticket->tenant_id);
            $ticket->load(['booking.service', 'booking.resource']);
            $latestMessage = SupportMessage::query()
                ->withoutGlobalScopes()
                ->where('ticket_id', $ticket->getKey())
                ->latest()
                ->first();

            return [
                ...$this->ticketPayload($ticket, false),
                'unread_messages_count' => (int) ($unreadCounts[$ticket->getKey()] ?? 0),
                'tenant' => ['id' => (int) $tenant->getKey(), 'name' => $tenant->name, 'slug' => $tenant->slug],
                'latest_message' => $latestMessage?->body,
                'assigned_to' => $ticket->assignedOperator?->name,
            ];
        });

        return response()->json(['data' => $data]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $operatorId = (int) $request->user('platform')->getAuthIdentifier();
        $assignedTicketIds = SupportTicket::query()
            ->withoutGlobalScopes()
            ->where('kind', '!=', 'organization_chat')
            ->whereIn('status', ['open', 'assigned'])
            ->where('assigned_platform_user_id', $operatorId)
            ->pluck('id')
            ->all();
        $unreadMessageCount = array_sum($this->unreadMessageCounts($assignedTicketIds, $operatorId));
        $newTicketCount = SupportTicket::query()
            ->withoutGlobalScopes()
            ->where('kind', '!=', 'organization_chat')
            ->where('status', 'open')
            ->whereNull('assigned_platform_user_id')
            ->count();

        return response()->json([
            'data' => [
                'unread_messages_count' => $unreadMessageCount,
                'new_tickets_count' => $newTicketCount,
            ],
        ]);
    }

    public function show(Request $request, int $ticketId): JsonResponse
    {
        $ticket = $this->findTicket($ticketId);
        $operatorId = (int) $request->user('platform')->getAuthIdentifier();
        $tenant = $this->setTenantContext((int) $ticket->tenant_id);
        if (
            (int) $ticket->assigned_platform_user_id === $operatorId
            && $this->markMessagesReadForOperator($ticket, $operatorId)
        ) {
            SupportActivity::afterCommit($ticket, 'platform_read', 'platform_user', $operatorId);
        }
        $ticket->load(['booking.service', 'booking.resource', 'assignedOperator']);
        $childOwnerChat = SupportTicket::query()
            ->withoutGlobalScopes()
            ->where('source_ticket_id', $ticket->getKey())
            ->where('kind', 'owner_chat')
            ->first();

        return response()->json([
            'data' => [
                ...$this->ticketPayload($ticket, true),
                'tenant' => [
                    'id' => (int) $tenant->getKey(),
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'is_frozen' => $tenant->is_frozen || $tenant->archived_at !== null,
                ],
                'assigned_to' => $ticket->assignedOperator?->name,
                'owner_chat_id' => $childOwnerChat?->getKey(),
            ],
        ]);
    }

    public function claim(Request $request, int $ticketId): JsonResponse
    {
        /** @var PlatformUser $actor */
        $actor = $request->user('platform');
        $result = DB::transaction(function () use ($ticketId, $actor): array {
            $ticket = SupportTicket::query()
                ->withoutGlobalScopes()
                ->where('kind', '!=', 'organization_chat')
                ->lockForUpdate()
                ->findOrFail($ticketId);
            abort_if(in_array($ticket->status, ['resolved', 'closed'], true), 409, 'Обращение уже закрыто.');
            if (
                $ticket->assigned_platform_user_id !== null
                && (int) $ticket->assigned_platform_user_id !== (int) $actor->getKey()
                && $actor->role !== PlatformRole::Superuser
            ) {
                return ['conflict' => true];
            }

            $ticket->assigned_platform_user_id = $actor->getKey();
            if ($ticket->status === 'open') {
                $ticket->status = 'assigned';
            }
            $ticket->save();
            SupportActivity::afterCommit($ticket, 'status', 'platform_user', (int) $actor->getKey());

            return ['conflict' => false, 'status' => $ticket->status];
        });
        if ($result['conflict']) {
            return response()->json(['message' => 'Обращение уже назначено другому оператору.'], 409);
        }

        return response()->json(['data' => ['assigned_to' => $actor->name, 'status' => $result['status']]]);
    }

    public function reply(
        Request $request,
        int $ticketId,
        CreateSupportMessageAction $createMessage,
    ): JsonResponse {
        /** @var PlatformUser $actor */
        $actor = $request->user('platform');
        $ticket = $this->findTicket($ticketId);
        $this->setTenantContext((int) $ticket->tenant_id);
        abort_if(in_array($ticket->status, ['resolved', 'closed'], true), 409, 'Обращение уже закрыто.');
        abort_unless(
            (int) $ticket->assigned_platform_user_id === (int) $actor->getKey()
            || $actor->role === PlatformRole::Superuser,
            403,
        );
        $data = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:5000'],
            'attachments' => ['sometimes', 'array', 'max:5'],
            'attachments.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $createMessage->execute(
            $ticket,
            'platform_user',
            (int) $actor->getKey(),
            $data['message'],
            $data['attachments'] ?? [],
        );

        return response()->json(['data' => ['sent' => true]]);
    }

    public function attachment(int $attachmentId): StreamedResponse
    {
        $attachment = SupportMessageAttachment::query()
            ->withoutGlobalScopes()
            ->findOrFail($attachmentId);
        $message = SupportMessage::query()
            ->withoutGlobalScopes()
            ->findOrFail($attachment->support_message_id);
        $ticket = $this->findTicket((int) $message->ticket_id);
        $this->setTenantContext((int) $ticket->tenant_id);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($attachment->storage_path), 404);

        return $disk->response(
            $attachment->storage_path,
            $attachment->original_name,
            [
                'Content-Type' => $attachment->mime_type,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ],
            'inline',
        );
    }

    public function createOwnerChat(Request $request, int $ticketId): JsonResponse
    {
        /** @var PlatformUser $actor */
        $actor = $request->user('platform');
        $source = SupportTicket::query()
            ->withoutGlobalScopes()
            ->where('kind', '!=', 'organization_chat')
            ->lockForUpdate()
            ->findOrFail($ticketId);
        $this->setTenantContext((int) $source->tenant_id);
        abort_unless($source->requester_type === 'customer' && $source->booking_id !== null, 409);
        abort_unless(
            (int) $source->assigned_platform_user_id === (int) $actor->getKey()
            || $actor->role === PlatformRole::Superuser,
            403,
        );

        $existing = SupportTicket::query()
            ->withoutGlobalScopes()
            ->where('source_ticket_id', $source->getKey())
            ->where('kind', 'owner_chat')
            ->first();
        if ($existing !== null) {
            return response()->json(['data' => ['id' => (int) $existing->getKey(), 'existing' => true]]);
        }

        $tenant = $this->setTenantContext((int) $source->tenant_id);
        $owner = Membership::query()
            ->where('role', Role::Owner->value)
            ->with('user')
            ->firstOrFail()
            ->user;
        $data = $request->validate(['message' => ['required', 'string', 'min:3', 'max:5000']]);

        $ownerTicket = SupportTicket::query()->create([
            'kind' => 'owner_chat',
            'requester_type' => 'organization',
            'requester_user_id' => $owner->getKey(),
            'booking_id' => $source->booking_id,
            'source_ticket_id' => $source->getKey(),
            'topic' => 'booking',
            'subject' => 'Обращение клиента: '.$source->subject,
            'status' => 'assigned',
            'assigned_platform_user_id' => $actor->getKey(),
        ]);
        SupportMessage::query()->create([
            'ticket_id' => $ownerTicket->getKey(),
            'sender_type' => 'platform_user',
            'sender_platform_user_id' => $actor->getKey(),
            'body' => $data['message'],
        ]);
        SupportActivity::afterCommit($ownerTicket, 'message', 'platform_user', (int) $actor->getKey());

        return response()->json([
            'data' => [
                'id' => (int) $ownerTicket->getKey(),
                'tenant_slug' => $tenant->slug,
                'existing' => false,
            ],
        ], 201);
    }

    public function resolve(Request $request, int $ticketId, ResolveDisputeAction $resolveDispute): JsonResponse
    {
        /** @var PlatformUser $actor */
        $actor = $request->user('platform');
        $data = $request->validate([
            'resolution' => ['nullable', 'string', 'min:3', 'max:5000'],
            'decision' => ['nullable', Rule::in(['refund', 'payout'])],
        ]);

        $status = DB::transaction(function () use ($ticketId, $actor, $data, $resolveDispute): string {
            $ticket = SupportTicket::query()
                ->withoutGlobalScopes()
                ->where('kind', '!=', 'organization_chat')
                ->lockForUpdate()
                ->findOrFail($ticketId);
            abort_unless(
                (int) $ticket->assigned_platform_user_id === (int) $actor->getKey()
                || $actor->role === PlatformRole::Superuser,
                403,
            );
            abort_if(in_array($ticket->status, ['resolved', 'closed'], true), 409, 'Обращение уже закрыто.');
            $this->setTenantContext((int) $ticket->tenant_id);

            if ($ticket->linked_dispute_id !== null) {
                abort_unless(isset($data['decision']), 422, 'Для спора необходимо выбрать возврат или выплату.');
                $tenant = $this->setTenantContext((int) $ticket->tenant_id);
                abort_if(
                    $data['decision'] === 'payout' && ($tenant->is_frozen || $tenant->archived_at !== null),
                    409,
                    'Замороженная или архивированная организация не может получить выплату.',
                );
                $dispute = Dispute::query()->lockForUpdate()->findOrFail($ticket->linked_dispute_id);
                $resolveDispute->execute($dispute, $data['decision'], null, (int) $actor->getKey());
            } else {
                abort_unless(isset($data['resolution']), 422, 'Укажите решение по обращению.');
            }

            $ticket->status = 'resolved';
            $ticket->resolution = $data['resolution'] ?? ($data['decision'] === 'refund'
                ? 'Предоплата возвращается клиенту.'
                : 'Предоплата направлена компании.');
            $ticket->resolved_by_platform_user_id = $actor->getKey();
            $ticket->resolved_at = CarbonImmutable::now('UTC');
            $ticket->save();
            SupportActivity::afterCommit($ticket, 'status', 'platform_user', (int) $actor->getKey());

            SupportMessage::query()->create([
                'ticket_id' => $ticket->getKey(),
                'sender_type' => 'platform_user',
                'sender_platform_user_id' => $actor->getKey(),
                'body' => $ticket->resolution,
            ]);

            return $ticket->status;
        });

        return response()->json(['data' => ['status' => $status]]);
    }

    /**
     * @param  list<int|string>  $ticketIds
     * @return array<int|string, int>
     */
    private function unreadMessageCounts(array $ticketIds, int $operatorId): array
    {
        if ($ticketIds === []) {
            return [];
        }

        return SupportMessage::query()
            ->withoutGlobalScopes()
            ->select('ticket_id')
            ->selectRaw('COUNT(*) AS unread_count')
            ->whereIn('ticket_id', $ticketIds)
            ->where('sender_type', 'user')
            ->whereNotExists(function ($query) use ($operatorId): void {
                $query->selectRaw('1')
                    ->from('support_message_platform_reads')
                    ->whereColumn('support_message_platform_reads.support_message_id', 'support_messages.id')
                    ->where('support_message_platform_reads.platform_user_id', $operatorId);
            })
            ->groupBy('ticket_id')
            ->pluck('unread_count', 'ticket_id')
            ->map(static fn ($count): int => (int) $count)
            ->all();
    }

    private function markMessagesReadForOperator(SupportTicket $ticket, int $operatorId): bool
    {
        $messageIds = DB::table('support_messages')
            ->where('tenant_id', $ticket->tenant_id)
            ->where('ticket_id', $ticket->getKey())
            ->where('sender_type', 'user')
            ->whereNotExists(function ($query) use ($operatorId): void {
                $query->selectRaw('1')
                    ->from('support_message_platform_reads')
                    ->whereColumn('support_message_platform_reads.support_message_id', 'support_messages.id')
                    ->where('support_message_platform_reads.platform_user_id', $operatorId);
            })
            ->pluck('id');

        if ($messageIds->isEmpty()) {
            return false;
        }

        $receipts = $messageIds
            ->map(static fn (int|string $messageId): array => [
                'support_message_id' => $messageId,
                'platform_user_id' => $operatorId,
            ])
            ->all();

        return DB::table('support_message_platform_reads')->insertOrIgnore($receipts) > 0;
    }

    private function findTicket(int $ticketId): SupportTicket
    {
        return SupportTicket::query()
            ->withoutGlobalScopes()
            ->where('kind', '!=', 'organization_chat')
            ->findOrFail($ticketId);
    }

    private function setTenantContext(int $tenantId): Tenant
    {
        DB::select("select set_config('app.tenant_id', ?, true)", [(string) $tenantId]);
        $tenant = Tenant::query()->findOrFail($tenantId);
        app()->instance('currentTenant', $tenant);

        return $tenant;
    }

    private function ticketPayload(SupportTicket $ticket, bool $withMessages): array
    {
        $data = [
            'id' => (int) $ticket->getKey(),
            'kind' => $ticket->kind,
            'requester_type' => $ticket->requester_type,
            'requester_name' => $ticket->requester?->name,
            'topic' => $ticket->topic,
            'subject' => $ticket->subject,
            'status' => $ticket->status,
            'linked_dispute_id' => $ticket->linked_dispute_id === null ? null : (int) $ticket->linked_dispute_id,
            'assigned_platform_user_id' => $ticket->assigned_platform_user_id === null
                ? null
                : (int) $ticket->assigned_platform_user_id,
            'booking' => $ticket->booking === null ? null : [
                'id' => (int) $ticket->booking->getKey(),
                'service_name' => $ticket->booking->resource?->name
                    ?? $ticket->booking->service?->name,
            ],
            'resolution' => $ticket->resolution,
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
        ];

        if ($withMessages) {
            $data['messages'] = SupportMessage::query()
                ->withoutGlobalScopes()
                ->where('ticket_id', $ticket->getKey())
                ->orderBy('created_at')
                ->with(['attachments', 'sender', 'platformSender'])
                ->get()
                ->map(function (SupportMessage $message): array {
                    $senderName = $message->sender_type === 'platform_user'
                        ? $message->platformSender?->name
                        : $message->sender?->name;

                    return [
                        'id' => (int) $message->getKey(),
                        'sender_type' => $message->sender_type,
                        'sender_name' => $senderName ?? 'Поддержка',
                        'body' => $message->body,
                        'created_at' => $message->created_at?->toIso8601String(),
                        'attachments' => $message->attachments->map(
                            fn (SupportMessageAttachment $attachment): array => [
                                'id' => (int) $attachment->getKey(),
                                'name' => $attachment->original_name,
                                'mime_type' => $attachment->mime_type,
                                'url' => '/api/v1/platform/support/attachments/'.$attachment->getKey(),
                            ],
                        )->all(),
                    ];
                })
                ->all();
        }

        return $data;
    }
}
