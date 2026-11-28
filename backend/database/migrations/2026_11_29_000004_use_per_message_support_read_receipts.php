<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_messages', function (Blueprint $table): void {
            $table->timestampTz('requester_read_at')->nullable()->useCurrent();
        });

        DB::table('support_messages as messages')
            ->join('support_tickets as tickets', function ($join): void {
                $join->on('tickets.id', '=', 'messages.ticket_id')
                    ->on('tickets.tenant_id', '=', 'messages.tenant_id');
            })
            ->where('messages.sender_type', 'platform_user')
            ->where(function ($query): void {
                $query->whereNull('tickets.requester_last_read_at')
                    ->orWhereColumn(
                        'messages.created_at',
                        '>',
                        'tickets.requester_last_read_at',
                    );
            })
            ->update(['requester_read_at' => null]);

        Schema::table('support_messages', function (Blueprint $table): void {
            $table->dropIndex('support_messages_unread_idx');
            $table->index(
                ['tenant_id', 'ticket_id', 'sender_type', 'requester_read_at'],
                'support_messages_unread_idx',
            );
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropColumn('requester_last_read_at');
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->timestampTz('requester_last_read_at')->nullable()->useCurrent();
        });

        Schema::table('support_messages', function (Blueprint $table): void {
            $table->dropIndex('support_messages_unread_idx');
            $table->index(
                ['tenant_id', 'ticket_id', 'sender_type', 'created_at'],
                'support_messages_unread_idx',
            );
            $table->dropColumn('requester_read_at');
        });
    }
};
