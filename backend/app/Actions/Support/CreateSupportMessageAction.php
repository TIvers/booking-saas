<?php

declare(strict_types=1);

namespace App\Actions\Support;

use App\Events\SupportActivity;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Services\UserNotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class CreateSupportMessageAction
{
    /**
     * @param  list<UploadedFile>  $attachments
     */
    public function execute(
        SupportTicket $ticket,
        string $senderType,
        int $senderId,
        string $body,
        array $attachments = [],
    ): SupportMessage {
        $storedPaths = [];

        try {
            $message = DB::transaction(function () use (
                $ticket,
                $senderType,
                $senderId,
                $body,
                $attachments,
                &$storedPaths,
            ): SupportMessage {
                $senderColumn = $senderType === 'platform_user'
                    ? 'sender_platform_user_id'
                    : 'sender_user_id';
                $messageData = [
                    'ticket_id' => $ticket->getKey(),
                    'sender_type' => $senderType,
                    $senderColumn => $senderId,
                    'body' => $body,
                ];
                if (
                    $ticket->kind === 'organization_chat'
                    && $senderType === 'user'
                    && $senderId !== (int) $ticket->requester_user_id
                ) {
                    $messageData['requester_read_at'] = null;
                }
                $message = SupportMessage::query()->create($messageData);

                foreach ($attachments as $file) {
                    $path = $file->store('support/'.app('currentTenant')->getKey(), 'local');
                    if ($path === false) {
                        throw new RuntimeException('Failed to store support message attachment.');
                    }

                    $storedPaths[] = $path;
                    $message->attachments()->create([
                        'storage_path' => $path,
                        'original_name' => mb_substr(
                            basename($file->getClientOriginalName()),
                            0,
                            255,
                        ),
                        'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                        'size_bytes' => (int) $file->getSize(),
                    ]);
                }

                if ($ticket->kind === 'organization_chat') {
                    $ticket->touch();
                }

                return $message->load('attachments');
            });

            if (
                $ticket->kind === 'organization_chat'
                && $senderType === 'user'
                && $senderId === (int) $ticket->requester_user_id
            ) {
                app(UserNotificationService::class)->customerChatMessage(
                    $ticket,
                    $senderId,
                    $body,
                );
            }

            SupportActivity::afterCommit($ticket, 'message', $senderType, $senderId);

            return $message;
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }
    }
}
