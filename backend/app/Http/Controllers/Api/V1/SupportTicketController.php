<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Support\CreateSupportMessageAction;
use App\Enums\Role;
use App\Events\SupportActivity;
use App\Models\Booking;
use App\Models\SupportMessage;
use App\Models\SupportMessageAttachment;
use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportTicketController
{
    private const ATTACHMENT_VALIDATION = [
        'attachments' => ['sometimes', 'array', 'max:5'],
        'attachments.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
    ];

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->visibleTicketsQuery($request)
                ->with(['booking.service', 'booking.resource'])
                ->withCount('unreadMessages')
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (SupportTicket $ticket): array => $this->payload($ticket)),
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $count = $this->visibleTicketsQuery($request)
            ->withCount('unreadMessages')
            ->get()
            ->sum('unread_messages_count');

        return response()->json(['data' => ['count' => (int) $count]]);
    }

    public function store(Request $request, CreateSupportMessageAction $createMessage): JsonResponse
    {
        $role = $this->role($request);
        abort_unless($role === Role::Customer || $role->canManageTenant(), 403);

        $data = $request->validate([
            'topic' => ['required', Rule::in(['booking', 'payment', 'organization', 'other'])],
            'subject' => ['required', 'string', 'min:3', 'max:180'],
            'message' => ['required', 'string', 'min:3', 'max:5000'],
            'booking_id' => ['nullable', 'integer', 'min:1'],
            ...self::ATTACHMENT_VALIDATION,
        ]);

        $booking = null;
        if (isset($data['booking_id'])) {
            $booking = Booking::query()->findOrFail($data['booking_id']);
            if ($role === Role::Customer) {
                abort_unless((int) $booking->customer_id === (int) $request->user()->getAuthIdentifier(), 404);
            }
        }

        $ticket = DB::transaction(function () use ($data, $booking, $request, $role, $createMessage): SupportTicket {
            $ticket = SupportTicket::query()->create([
                'kind' => 'request',
                'requester_type' => $role === Role::Customer ? 'customer' : 'organization',
                'requester_user_id' => $request->user()->getAuthIdentifier(),
                'booking_id' => $booking?->getKey(),
                'topic' => $data['topic'],
                'subject' => $data['subject'],
                'status' => 'open',
            ]);
            $createMessage->execute(
                $ticket,
                'user',
                (int) $request->user()->getAuthIdentifier(),
                $data['message'],
                $data['attachments'] ?? [],
            );

            return $ticket;
        });

        return response()->json([
            'data' => $this->payload($ticket->load(['booking.service', 'booking.resource'])),
        ], 201);
    }

    public function show(Request $request, int $ticketId): JsonResponse
    {
        $ticket = $this->visibleTicket($request, $ticketId);
        $newMessageIds = DB::table('support_messages')
            ->where('tenant_id', $ticket->tenant_id)
            ->where('ticket_id', $ticket->getKey())
            ->where('sender_type', 'platform_user')
            ->whereNull('requester_read_at')
            ->pluck('id')
            ->all();

        if ($newMessageIds !== []) {
            DB::table('support_messages')
                ->where('tenant_id', $ticket->tenant_id)
                ->where('ticket_id', $ticket->getKey())
                ->whereIn('id', $newMessageIds)
                ->whereNull('requester_read_at')
                ->update(['requester_read_at' => now()]);
        }
        SupportActivity::afterCommit(
            $ticket,
            'read',
            'user',
            (int) $request->user()->getAuthIdentifier(),
        );
        $ticket->load(['booking.service', 'booking.resource']);

        return response()->json(['data' => $this->payload($ticket, true, $newMessageIds)]);
    }

    public function reply(
        Request $request,
        int $ticketId,
        CreateSupportMessageAction $createMessage,
    ): JsonResponse {
        $ticket = $this->visibleTicket($request, $ticketId);
        $data = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:5000'],
            ...self::ATTACHMENT_VALIDATION,
        ]);

        DB::transaction(function () use ($ticket, $request, $data, $createMessage): void {
            if (in_array($ticket->status, ['resolved', 'closed'], true)) {
                $ticket->status = $ticket->assigned_platform_user_id === null ? 'open' : 'assigned';
                $ticket->resolution = null;
                $ticket->resolved_by_platform_user_id = null;
                $ticket->resolved_at = null;
                $ticket->save();
            }

            $createMessage->execute(
                $ticket,
                'user',
                (int) $request->user()->getAuthIdentifier(),
                $data['message'],
                $data['attachments'] ?? [],
            );
        });

        return response()->json([
            'data' => $this->payload($ticket->fresh()->load(['booking.service', 'booking.resource']), true),
        ]);
    }

    public function attachment(Request $request, int $attachmentId): StreamedResponse
    {
        $attachment = SupportMessageAttachment::query()->findOrFail($attachmentId);
        $this->visibleTicket($request, (int) $attachment->message->ticket_id);

        return $this->fileResponse($attachment);
    }

    private function role(Request $request): Role
    {
        $membership = $request->user()->memberships()->firstOrFail();

        return $membership->role;
    }

    private function visibleTicketsQuery(Request $request): Builder
    {
        $role = $this->role($request);
        $query = SupportTicket::query();

        if ($role === Role::Customer) {
            return $query->where('requester_type', 'customer')
                ->where('kind', '!=', 'organization_chat')
                ->where('requester_user_id', $request->user()->getAuthIdentifier());
        }

        abort_unless($role->canManageTenant(), 403);

        return $query->where(function ($tickets) use ($request): void {
            $tickets->where(function ($organizationTickets) use ($request): void {
                $organizationTickets->where('requester_type', 'organization')
                    ->where('requester_user_id', $request->user()->getAuthIdentifier())
                    ->where('kind', '!=', 'owner_chat');
            })->orWhere(function ($ownerChats) use ($request): void {
                $ownerChats->where('kind', 'owner_chat')
                    ->where('requester_user_id', $request->user()->getAuthIdentifier());
            });
        });
    }

    private function visibleTicket(Request $request, int $ticketId): SupportTicket
    {
        $role = $this->role($request);
        $query = SupportTicket::query()->whereKey($ticketId);

        if ($role === Role::Customer) {
            $query->where('requester_type', 'customer')
                ->where('kind', '!=', 'organization_chat')
                ->where('requester_user_id', $request->user()->getAuthIdentifier());
        } elseif ($role->canManageTenant()) {
            $query->where(function ($tickets) use ($request): void {
                $tickets->where(function ($organizationTickets) use ($request): void {
                    $organizationTickets->where('requester_type', 'organization')
                        ->where('requester_user_id', $request->user()->getAuthIdentifier())
                        ->where('kind', '!=', 'owner_chat');
                })->orWhere(function ($ownerChats) use ($request): void {
                    $ownerChats->where('kind', 'owner_chat')
                        ->where('requester_user_id', $request->user()->getAuthIdentifier());
                });
            });
        } else {
            abort(403);
        }

        return $query->firstOrFail();
    }

    private function payload(
        SupportTicket $ticket,
        bool $withMessages = false,
        array $newMessageIds = [],
    ): array {
        $payload = [
            'id' => (int) $ticket->getKey(),
            'kind' => $ticket->kind,
            'requester_type' => $ticket->requester_type,
            'topic' => $ticket->topic,
            'subject' => $ticket->subject,
            'status' => $ticket->status,
            'resolution' => $ticket->resolution,
            'booking' => $ticket->booking === null ? null : [
                'id' => (int) $ticket->booking->getKey(),
                'service_name' => $ticket->booking->resource?->name
                    ?? $ticket->booking->service?->name,
            ],
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
            'unread_messages_count' => (int) ($ticket->unread_messages_count ?? 0),
        ];

        if ($withMessages) {
            $newMessageLookup = array_fill_keys(array_map('intval', $newMessageIds), true);
            $payload['messages'] = $ticket->messages()
                ->with(['attachments', 'sender', 'platformSender'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (SupportMessage $message): array => [
                    'id' => (int) $message->getKey(),
                    'sender_type' => $message->sender_type,
                    'sender_name' => $message->sender?->name ?? $message->platformSender?->name ?? 'Поддержка',
                    'body' => $message->body,
                    'created_at' => $message->created_at?->toIso8601String(),
                    'is_new' => isset($newMessageLookup[(int) $message->getKey()]),
                    'attachments' => $message->attachments->map(fn (SupportMessageAttachment $attachment): array => [
                        'id' => (int) $attachment->getKey(),
                        'name' => $attachment->original_name,
                        'mime_type' => $attachment->mime_type,
                        'url' => '/api/v1/support/attachments/'.$attachment->getKey()
                            .'?tenant='.rawurlencode(app('currentTenant')->slug),
                    ])->all(),
                ])->all();
        }

        return $payload;
    }

    private function fileResponse(SupportMessageAttachment $attachment): StreamedResponse
    {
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
}
