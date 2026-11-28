<?php

declare(strict_types=1);

use App\Enums\PlatformRole;
use App\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\BookingFixtures;

uses(DatabaseMigrations::class);

it('counts new tickets for every operator and unread messages only for the assignee', function () {
    $fixtures = BookingFixtures::bookable();
    $headers = ['X-Tenant' => (string) $fixtures['tenant']->getKey()];
    $createTicket = fn (string $subject): array => $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson('/api/v1/support/tickets', [
            'topic' => 'organization',
            'subject' => $subject,
            'message' => 'Please help with this question.',
        ])
        ->assertCreated()
        ->json('data');

    $firstTicket = $createTicket('First operator ticket');
    $secondTicket = $createTicket('Second operator ticket');
    $firstOperator = PlatformUser::query()->create([
        'name' => 'First operator',
        'username' => 'first-operator',
        'password' => 'a-strong-password',
        'role' => PlatformRole::Operator,
    ]);
    $secondOperator = PlatformUser::query()->create([
        'name' => 'Second operator',
        'username' => 'second-operator',
        'password' => 'a-strong-password',
        'role' => PlatformRole::Operator,
    ]);

    foreach ([$firstOperator, $secondOperator] as $operator) {
        $this->actingAs($operator, 'platform')
            ->getJson('/api/v1/platform/support/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread_messages_count', 0)
            ->assertJsonPath('data.new_tickets_count', 2);
    }

    $this->actingAs($firstOperator, 'platform')
        ->postJson('/api/v1/platform/support/tickets/'.$firstTicket['id'].'/claim')
        ->assertOk();

    $this->actingAs($firstOperator, 'platform')
        ->getJson('/api/v1/platform/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.unread_messages_count', 1)
        ->assertJsonPath('data.new_tickets_count', 1);
    $ticketRows = $this->actingAs($firstOperator, 'platform')
        ->getJson('/api/v1/platform/support/tickets')
        ->assertOk()
        ->json('data');
    $firstTicketRow = collect($ticketRows)->firstWhere('id', $firstTicket['id']);
    expect($firstTicketRow['unread_messages_count'])->toBe(1);
    $this->actingAs($secondOperator, 'platform')
        ->getJson('/api/v1/platform/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.unread_messages_count', 0)
        ->assertJsonPath('data.new_tickets_count', 1);
    $this->actingAs($secondOperator, 'platform')
        ->getJson('/api/v1/platform/support/tickets/'.$firstTicket['id'])
        ->assertOk();
    $this->actingAs($firstOperator, 'platform')
        ->getJson('/api/v1/platform/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.unread_messages_count', 1);

    $this->actingAs($firstOperator, 'platform')
        ->getJson('/api/v1/platform/support/tickets/'.$firstTicket['id'])
        ->assertOk();
    $this->actingAs($firstOperator, 'platform')
        ->getJson('/api/v1/platform/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.unread_messages_count', 0);

    $this->actingAs($fixtures['owner'])
        ->withHeaders($headers)
        ->postJson('/api/v1/support/tickets/'.$firstTicket['id'].'/messages', [
            'message' => 'I have a new update.',
        ])
        ->assertOk();

    $this->actingAs($firstOperator, 'platform')
        ->getJson('/api/v1/platform/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.unread_messages_count', 1);
    $this->actingAs($secondOperator, 'platform')
        ->postJson('/api/v1/platform/support/tickets/'.$secondTicket['id'].'/claim')
        ->assertOk();
    $this->actingAs($secondOperator, 'platform')
        ->getJson('/api/v1/platform/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.unread_messages_count', 1)
        ->assertJsonPath('data.new_tickets_count', 0);
    $this->actingAs($firstOperator, 'platform')
        ->getJson('/api/v1/platform/support/unread-count')
        ->assertOk()
        ->assertJsonPath('data.unread_messages_count', 1)
        ->assertJsonPath('data.new_tickets_count', 0);
});
