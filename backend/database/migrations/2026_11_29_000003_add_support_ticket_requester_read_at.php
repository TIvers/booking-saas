<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->timestampTz('requester_last_read_at')->nullable()->useCurrent();
        });

        Schema::table('support_messages', function (Blueprint $table): void {
            $table->index(
                ['tenant_id', 'ticket_id', 'sender_type', 'created_at'],
                'support_messages_unread_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('support_messages', function (Blueprint $table): void {
            $table->dropIndex('support_messages_unread_idx');
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropColumn('requester_last_read_at');
        });
    }
};
