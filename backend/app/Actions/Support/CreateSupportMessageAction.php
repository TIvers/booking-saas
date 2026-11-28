<?php

declare(strict_types=1);

namespace App\Actions\Support;

use App\Events\SupportActivity;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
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
                $message = SupportMessage::query()->create([
                    'ticket_id' => $ticket->getKey(),
                    'sender_type' => $senderType,
                    $senderColumn => $senderId,
                    'body' => $body,
                ]);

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

                return $message->load('attachments');
            });

            SupportActivity::afterCommit($ticket, 'message', $senderType, $senderId);

            return $message;
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }
    }
}
