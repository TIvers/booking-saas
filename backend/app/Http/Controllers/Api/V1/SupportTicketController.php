<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Models\Booking;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SupportTicketController
{
    public function index(Request $request): JsonResponse
    {
        $role = $this->role($request);
        $query = SupportTicket::query()->with('booking.service');

        if ($role === Role::Customer) {
            $query->where('requester_type', 'customer')
                ->where('requester_user_id', $request->user()->getAuthIdentifier());
        } else {
            abort_unless($role->canManageTenant(), 403);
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
        }

        return response()->json([
            'data' => $query->latest()->limit(100)->get()->map(fn (SupportTicket $ticket): array => $this->payload($ticket)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $role = $this->role($request);
        abort_unless($role === Role::Customer || $role->canManageTenant(), 403);

        $data = $request->validate([
            'topic' => ['required', Rule::in(['booking', 'payment', 'organization', 'other'])],
            'subject' => ['required', 'string', 'min:3', 'max:180'],
            'message' => ['required', 'string', 'min:3', 'max:5000'],
            'booking_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $booking = null;
        if (isset($data['booking_id'])) {
            $booking = Booking::query()->findOrFail($data['booking_id']);
            if ($role === Role::Customer) {
                abort_unless((int) $booking->customer_id === (int) $request->user()->getAuthIdentifier(), 404);
            }
        }

        $ticket = SupportTicket::query()->create([
            'kind' => 'request',
            'requester_type' => $role === Role::Customer ? 'customer' : 'organization',
            'requester_user_id' => $request->user()->getAuthIdentifier(),
            'booking_id' => $booking?->getKey(),
            'topic' => $data['topic'],
            'subject' => $data['subject'],
            'status' => 'open',
        ]);
        $this->createUserMessage($ticket, $request, $data['message']);

        return response()->json(['data' => $this->payload($ticket->load('booking.service'))], 201);
    }

    public function show(Request $request, int $ticketId): JsonResponse
    {
        $ticket = $this->visibleTicket($request, $ticketId);
        $ticket->load(['booking.service', 'messages.sender', 'messages.platformSender']);

        return response()->json(['data' => $this->payload($ticket, true)]);
    }

    public function reply(Request $request, int $ticketId): JsonResponse
    {
        $ticket = $this->visibleTicket($request, $ticketId);
        $data = $request->validate([
            'message' => ['required', 'string', 'min:1', 'max:5000'],
        ]);

        if (in_array($ticket->status, ['resolved', 'closed'], true)) {
            $ticket->status = $ticket->assigned_platform_user_id === null ? 'open' : 'assigned';
            $ticket->resolution = null;
            $ticket->resolved_by_platform_user_id = null;
            $ticket->resolved_at = null;
            $ticket->save();
        }

        $this->createUserMessage($ticket, $request, $data['message']);

        return response()->json(['data' => $this->payload($ticket->fresh()->load('booking.service'), true)]);
    }

    private function role(Request $request): Role
    {
        $membership = $request->user()->memberships()->firstOrFail();

        return $membership->role;
    }

    private function visibleTicket(Request $request, int $ticketId): SupportTicket
    {
        $role = $this->role($request);
        $query = SupportTicket::query()->whereKey($ticketId);

        if ($role === Role::Customer) {
            $query->where('requester_type', 'customer')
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

    private function createUserMessage(SupportTicket $ticket, Request $request, string $message): void
    {
        SupportMessage::query()->create([
            'ticket_id' => $ticket->getKey(),
            'sender_type' => 'user',
            'sender_user_id' => $request->user()->getAuthIdentifier(),
            'body' => $message,
        ]);
    }

    private function payload(SupportTicket $ticket, bool $withMessages = false): array
    {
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
                'service_name' => $ticket->booking->service?->name,
            ],
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
        ];

        if ($withMessages) {
            $payload['messages'] = $ticket->messages->map(fn (SupportMessage $message): array => [
                'id' => (int) $message->getKey(),
                'sender_type' => $message->sender_type,
                'sender_name' => $message->sender?->name ?? $message->platformSender?->name ?? 'Поддержка',
                'body' => $message->body,
                'created_at' => $message->created_at?->toIso8601String(),
            ])->all();
        }

        return $payload;
    }
}
