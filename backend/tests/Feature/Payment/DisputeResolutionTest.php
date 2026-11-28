<?php

declare(strict_types=1);

use App\Actions\Payment\ResolveDisputeAction;
use App\Enums\DisputeStatus;
use App\Enums\PaymentAccountStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Enums\PlatformRole;
use App\Jobs\ProcessPaymentPayout;
use App\Models\Dispute;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\Payout;
use App\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\TenantFixtures;

uses(DatabaseMigrations::class);

it('resolves a dispute before releasing its payment for payout', function () {
    Queue::fake();
    $fixtures = BookingFixtures::bookable();
    $booking = $this->actingAs($fixtures['customer'])
        ->withHeader('X-Tenant', (string) $fixtures['tenant']->getKey())
        ->postJson('/api/v1/bookings', [
            'staff_id' => $fixtures['staff']->getKey(),
            'service_id' => $fixtures['service']->getKey(),
            'starts_at' => $fixtures['starts_at']->toIso8601String(),
        ])
        ->assertCreated()
        ->json('data');

    TenantFixtures::activate($fixtures['tenant']);
    $account = PaymentAccount::query()->create([
        'legal_entity_type' => 'individual',
        'recipient_id' => 'recipient-test',
        'payout_token' => 'payout-token-test',
        'status' => PaymentAccountStatus::Active,
    ]);
    $payment = Payment::query()->create([
        'booking_id' => $booking['id'],
        'payment_account_id' => $account->getKey(),
        'provider' => 'yookassa',
        'idempotency_key' => 'dispute-payment-test',
        'status' => PaymentStatus::Disputed,
        'amount_cents' => 1000,
        'platform_fee_cents' => 100,
        'currency' => 'RUB',
    ]);
    $dispute = Dispute::query()->create([
        'payment_id' => $payment->getKey(),
        'opened_by' => $fixtures['customer']->getKey(),
        'reason' => 'The service was not provided.',
        'status' => DisputeStatus::Open,
    ]);
    $platformUser = PlatformUser::query()->create([
        'name' => 'Platform operator',
        'username' => 'dispute-operator',
        'email' => 'dispute-operator@example.test',
        'password' => 'a-strong-password',
        'role' => PlatformRole::Operator,
    ]);

    app(ResolveDisputeAction::class)->execute(
        $dispute,
        'payout',
        null,
        (int) $platformUser->getKey(),
    );

    expect($dispute->refresh()->status)->toBe(DisputeStatus::Resolved)
        ->and($payment->refresh()->status)->toBe(PaymentStatus::Released)
        ->and(Payout::query()->where('payment_id', $payment->getKey())->firstOrFail()->status)
        ->toBe(PayoutStatus::Pending);
    Queue::assertPushed(ProcessPaymentPayout::class);
});
