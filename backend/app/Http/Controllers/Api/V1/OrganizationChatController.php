<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Support\CreateSupportMessageAction;
use App\Enums\Role;
use App\Events\SupportActivity;
use App\Models\SupportMessage;
use App\Models\SupportMessageAttachment;
use App\Models\SupportTicket;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationChatController
{
    public function unreadCount(Request $request): JsonResponse
    {
        $role = $this->role($request);
        if ($role === Role::Customer) {
            $ticket = $this->customerChat($request);
            $count = $ticket === null ? 0 : $this->unreadCustomerMessages($ticket)->count();
        } else {
            abort_unless($role->canManageTenant(), 403);
            $count = array_sum($this->unreadOrganizationMessages(
                (int) $request->user()->getAuthIdentifier(),
            ));
        }

        return response()->json(['data' => ['count' => $count]]);
    }

    public function customerShow(Request $request): JsonResponse
    {
        $this->requireCustomer($request);
        $ticket = $this->customerChat($request);
        if ($ticket === null) {
            return response()->json(['data' => null]);
        }

        $newMessageIds = $this->unreadCustomerMessages($ticket)->pluck('id')->all();
        if ($newMessageIds !== []) {
            SupportMessage::query()
                ->whereIn('id', $newMessageIds)
                ->whereNull('requester_read_at')
                ->update(['requester_read_at' => now()]);
            SupportActivity::afterCommit(
                $ticket,
                'read',
                'user',
                (int) $request->user()->getAuthIdentifier(),
            );
        }

        return response()->json(['data' => $this->payload($ticket, true, $newMessageIds)]);
    }

    public function customerReply(
        Request $request,
        CreateSupportMessageAction $createMessage,
    ): JsonResponse {
        $this->requireCustomer($request);
        $data = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:5000'],
            'attachments' => ['sometimes', 'array', 'max:5'],
            'attachments.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) app('currentTenant')->getKey();

        $ticket = DB::transaction(function () use ($user, $tenantId, $data, $createMessage): SupportTicket {
            Tenant::query()->lockForUpdate()->findOrFail($tenantId);
            $ticket = $this->customerChatFor($user);
            if ($ticket === null) {
                $ticket = SupportTicket::query()->create([
                    'kind' => 'organization_chat',
                    'requester_type' => 'customer',
                    'requester_user_id' => $user->getKey(),
                    'topic' => 'organization',
                    'subject' => 'Чат с организацией',
                    'status' => 'open',
                ]);
            }

            $createMessage->execute(
                $ticket,
                'user',
                (int) $user->getKey(),
                $data['message'],
                $data['attachments'] ?? [],
            );

            return $ticket;
        });

        return response()->json(['data' => $this->payload($ticket->fresh(), true)], 201);
    }

    public function managerIndex(Request $request): JsonResponse
    {
        $this->requireManager($request);
        $tickets = SupportTicket::query()
            ->where('kind', 'organization_chat')
            ->with(['requester', 'assignedTenantUser'])
            ->latest('updated_at')
            ->limit(200)
            ->get();
        $unread = $this->unreadOrganizationMessages((int) $request->user()->getAuthIdentifier());

        return response()->json([
            'data' => $tickets->map(fn (SupportTicket $ticket): array => [
                ...$this->payload($ticket),
                'customer_name' => $ticket->requester?->name,
                'assigned_to' => $ticket->assignedTenantUser?->name,
                'unread_messages_count' => (int) ($unread[$ticket->getKey()] ?? 0),
            ])->all(),
        ]);
    }

    public function managerShow(Request $request, int $chatId): JsonResponse
    {
        $ticket = $this->managerChat($request, $chatId);
        $actorId = (int) $request->user()->getAuthIdentifier();
        $newMessageIds = [];

        if ($ticket->assigned_tenant_user_id === null) {
            $newMessageIds = SupportMessage::query()
                ->where('ticket_id', $ticket->getKey())
                ->where('sender_type', 'user')
                ->where('sender_user_id', $ticket->requester_user_id)
                ->pluck('id')
                ->all();
        } elseif ((int) $ticket->assigned_tenant_user_id === $actorId) {
            $newMessages = $this->unreadOrganizationMessages($actorId);
            $newMessageIds = SupportMessage::query()
                ->where('ticket_id', $ticket->getKey())
                ->where('sender_type', 'user')
                ->where('sender_user_id', $ticket->requester_user_id)
                ->when(
                    $ticket->tenant_chat_last_read_message_id !== null,
                    fn (Builder $query): Builder => $query->where(
                        'support_messages.id',
                        '>',
                        $ticket->tenant_chat_last_read_message_id,
                    ),
                )
                ->pluck('id')
                ->all();
            if (($newMessages[$ticket->getKey()] ?? 0) > 0) {
                $ticket->tenant_chat_last_read_message_id = (int) max($newMessageIds);
                $ticket->save();
                SupportActivity::afterCommit($ticket, 'read', 'user', $actorId);
            }
        }

        $ticket->load(['requester', 'assignedTenantUser']);

        return response()->json([
            'data' => [
                ...$this->payload($ticket, true, $newMessageIds),
                'customer_name' => $ticket->requester?->name,
                'assigned_to' => $ticket->assignedTenantUser?->name,
            ],
        ]);
    }

    public function claim(Request $request, int $chatId): JsonResponse
    {
        $actor = $this->requireManager($request);
        $result = DB::transaction(function () use ($chatId, $actor): array {
            $ticket = SupportTicket::query()
                ->where('kind', 'organization_chat')
                ->lockForUpdate()
                ->findOrFail($chatId);
            if (
                $ticket->assigned_tenant_user_id !== null
                && (int) $ticket->assigned_tenant_user_id !== (int) $actor->getKey()
            ) {
                return ['conflict' => true];
            }

            $ticket->assigned_tenant_user_id = $actor->getKey();
            $ticket->tenant_chat_last_read_message_id = null;
            $ticket->save();
            SupportActivity::afterCommit($ticket, 'assigned', 'user', (int) $actor->getKey());

            return ['conflict' => false];
        });
        if ($result['conflict']) {
            return response()->json(['message' => 'Этот чат уже взял другой сотрудник.'], 409);
        }

        return response()->json(['data' => ['assigned_to' => $actor->name]]);
    }

    public function managerReply(
        Request $request,
        int $chatId,
        CreateSupportMessageAction $createMessage,
    ): JsonResponse {
        $actor = $this->requireManager($request);
        $ticket = $this->managerChat($request, $chatId);
        abort_unless((int) $ticket->assigned_tenant_user_id === (int) $actor->getKey(), 403);
        $data = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:5000'],
            'attachments' => ['sometimes', 'array', 'max:5'],
            'attachments.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $createMessage->execute(
            $ticket,
            'user',
            (int) $actor->getKey(),
            $data['message'],
            $data['attachments'] ?? [],
        );

        return response()->json(['data' => ['sent' => true]]);
    }

    public function attachment(Request $request, int $attachmentId): StreamedResponse
    {
        $attachment = SupportMessageAttachment::query()->findOrFail($attachmentId);
        $message = SupportMessage::query()->findOrFail($attachment->support_message_id);
        $ticket = SupportTicket::query()
            ->where('kind', 'organization_chat')
            ->findOrFail($message->ticket_id);
        $role = $this->role($request);
        if ($role === Role::Customer) {
            abort_unless((int) $ticket->requester_user_id === (int) $request->user()->getAuthIdentifier(), 404);
        } else {
            abort_unless($role->canManageTenant(), 403);
        }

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

    private function role(Request $request): Role
    {
        return $request->user()->memberships()->firstOrFail()->role;
    }

    private function requireCustomer(Request $request): void
    {
        abort_unless($this->role($request) === Role::Customer, 403);
    }

    private function requireManager(Request $request): User
    {
        abort_unless($this->role($request)->canManageTenant(), 403);

        return $request->user();
    }

    private function customerChat(Request $request): ?SupportTicket
    {
        return $this->customerChatFor($request->user());
    }

    private function customerChatFor(User $user): ?SupportTicket
    {
        return SupportTicket::query()
            ->where('kind', 'organization_chat')
            ->where('requester_user_id', $user->getKey())
            ->first();
    }

    private function managerChat(Request $request, int $chatId): SupportTicket
    {
        $this->requireManager($request);

        return SupportTicket::query()
            ->where('kind', 'organization_chat')
            ->with(['requester', 'assignedTenantUser'])
            ->findOrFail($chatId);
    }

    private function unreadCustomerMessages(SupportTicket $ticket): Builder
    {
        return SupportMessage::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('sender_type', 'user')
            ->where('sender_user_id', '!=', $ticket->requester_user_id)
            ->whereNull('requester_read_at');
    }

    /**
     * @return array<int|string, int>
     */
    private function unreadOrganizationMessages(int $userId): array
    {
        return SupportMessage::query()
            ->select('support_messages.ticket_id')
            ->selectRaw('COUNT(*) AS unread_count')
            ->join('support_tickets', 'support_tickets.id', '=', 'support_messages.ticket_id')
            ->where('support_tickets.kind', 'organization_chat')
            ->where('support_messages.sender_type', 'user')
            ->whereColumn('support_messages.sender_user_id', 'support_tickets.requester_user_id')
            ->where(function (Builder $query) use ($userId): void {
                $query->whereNull('support_tickets.assigned_tenant_user_id')
                    ->orWhere(function (Builder $assigned) use ($userId): void {
                        $assigned->where('support_tickets.assigned_tenant_user_id', $userId)
                            ->where(function (Builder $read): void {
                                $read->whereNull('support_tickets.tenant_chat_last_read_message_id')
                                    ->orWhereColumn(
                                        'support_messages.id',
                                        '>',
                                        'support_tickets.tenant_chat_last_read_message_id',
                                    );
                            });
                    });
            })
            ->groupBy('support_messages.ticket_id')
            ->pluck('unread_count', 'support_messages.ticket_id')
            ->map(static fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * @param  list<int>  $newMessageIds
     */
    private function payload(
        SupportTicket $ticket,
        bool $withMessages = false,
        array $newMessageIds = [],
    ): array {
        $data = [
            'id' => (int) $ticket->getKey(),
            'assigned_tenant_user_id' => $ticket->assigned_tenant_user_id === null
                ? null
                : (int) $ticket->assigned_tenant_user_id,
            'assigned_to' => $ticket->assignedTenantUser?->name,
            'unread_messages_count' => (int) ($ticket->unread_messages_count ?? 0),
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
        ];

        if ($withMessages) {
            $newLookup = array_fill_keys(array_map('intval', $newMessageIds), true);
            $data['messages'] = $ticket->messages()
                ->with(['attachments', 'sender'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (SupportMessage $message): array => [
                    'id' => (int) $message->getKey(),
                    'sender_id' => (int) $message->sender_user_id,
                    'sender_name' => $message->sender?->name ?? 'Пользователь',
                    'body' => $message->body,
                    'created_at' => $message->created_at?->toIso8601String(),
                    'is_new' => isset($newLookup[(int) $message->getKey()]),
                    'attachments' => $message->attachments->map(
                        fn (SupportMessageAttachment $attachment): array => [
                            'id' => (int) $attachment->getKey(),
                            'name' => $attachment->original_name,
                            'mime_type' => $attachment->mime_type,
                            'url' => '/api/v1/organization-chat/attachments/'.$attachment->getKey()
                                .'?tenant='.rawurlencode(app('currentTenant')->slug),
                        ],
                    )->all(),
                ])->all();
        }

        return $data;
    }
}
