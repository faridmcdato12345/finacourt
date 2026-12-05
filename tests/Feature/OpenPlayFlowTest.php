<?php

namespace Tests\Feature;

use App\Bookings\CreateBooking;
use App\Enums\BookingStatus;
use App\Enums\OpenPlayParticipantStatus;
use App\Enums\OpenPlaySkillLevel;
use App\Enums\OpenPlayStatus;
use App\Enums\OpenPlayVisibility;
use App\Enums\OwnerSettlementEntryType;
use App\Enums\PaymentMode;
use App\Enums\PaymentStatus;
use App\Enums\RefundRequestStatus;
use App\Models\CourtResource;
use App\Models\Membership;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\Models\OwnerSettlementEntry;
use App\Models\OperatingHour;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\PlatformServiceFeeRule;
use App\Models\Sport;
use App\Models\User;
use App\Models\Venue;
use App\Payments\Contracts\WebhookPaymentProvider;
use App\Payments\Exceptions\InvalidWebhookSignature;
use App\Payments\HostedCheckout;
use App\Payments\PaymentProviderRegistry;
use App\Payments\RecordExternalRefund;
use App\Payments\VerifiedPaymentEvent;
use App\Settlements\OwnerBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OpenPlayFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_open_play_index_accepts_the_organization_relationship_query(): void
    {
        [$organization, , $resource, $owner] = $this->setupInventory();
        $this->createSession($resource);

        $this->owner($owner, $organization)
            ->get(route('owner.open-plays.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Owner/OpenPlays/Index')
                ->has('sessions', 1));
    }

    public function test_owner_can_create_for_own_court_but_not_another_tenant_and_input_is_validated(): void
    {
        [$organization, , $resource, $owner] = $this->setupInventory('Own Open Play Courts');
        [, , $otherResource] = $this->setupInventory('Other Open Play Courts');

        $this->owner($owner, $organization)
            ->post(route('owner.open-plays.store'), $this->sessionData($resource, ['capacity' => 0, 'price_per_player' => '0']))
            ->assertSessionHasErrors(['capacity', 'price_per_player']);

        $this->owner($owner, $organization)
            ->post(route('owner.open-plays.store'), $this->sessionData($resource, ['start_time' => '10:00', 'end_time' => '09:00']))
            ->assertSessionHasErrors('end_time');

        $this->owner($owner, $organization)
            ->post(route('owner.open-plays.store'), $this->sessionData($otherResource))
            ->assertNotFound();

        $this->owner($owner, $organization)
            ->post(route('owner.open-plays.store'), $this->sessionData($resource))
            ->assertRedirect();

        $session = OpenPlay::query()->sole();
        $this->assertSame($organization->getKey(), $session->organization_id);
        $this->assertSame($resource->getKey(), $session->resource_id);
        $this->assertSame(OpenPlayStatus::Published, $session->status);
        $this->assertSame('150.00', $session->price_per_player);
    }

    public function test_published_open_play_uses_the_authoritative_court_conflict_engine(): void
    {
        [$organization, , $resource, $owner] = $this->setupInventory();
        $session = $this->createSession($resource);

        $this->owner($owner, $organization)
            ->post(route('owner.open-plays.store'), $this->sessionData($resource, ['start_time' => '09:30', 'end_time' => '10:30']))
            ->assertSessionHasErrors('session');

        $this->owner($owner, $organization)
            ->post(route('owner.open-plays.store'), $this->sessionData($resource, ['start_time' => '10:00', 'end_time' => '11:00']))
            ->assertRedirect();

        app(CreateBooking::class)->handle($organization->getKey(), $owner, [
            'resource_id' => $resource->getKey(),
            'booking_date' => $this->futureDate(),
            'start_time' => '12:00',
            'end_time' => '13:00',
            'status' => BookingStatus::Confirmed->value,
            'source' => 'manual',
            'hold_minutes' => null,
            'customer_name' => 'Existing player',
            'customer_email' => null,
            'customer_phone' => null,
            'notes' => null,
        ]);
        $this->owner($owner, $organization)
            ->post(route('owner.open-plays.store'), $this->sessionData($resource, ['start_time' => '12:30', 'end_time' => '13:30']))
            ->assertSessionHasErrors('session');

        $this->expectException(ValidationException::class);
        app(CreateBooking::class)->handle($organization->getKey(), $owner, [
            'resource_id' => $resource->getKey(),
            'booking_date' => $this->futureDate(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'status' => BookingStatus::Confirmed->value,
            'source' => 'manual',
            'hold_minutes' => null,
            'customer_name' => 'Conflicting player',
            'customer_email' => null,
            'customer_phone' => null,
            'notes' => null,
        ]);

    }

    public function test_published_session_allows_safe_copy_edits_but_blocks_inventory_and_price_changes(): void
    {
        [$organization, , $resource, $owner] = $this->setupInventory();
        $session = $this->createSession($resource);

        $this->owner($owner, $organization)
            ->put(route('owner.open-plays.update', $session), $this->sessionData($resource, [
                'title' => 'Updated community rally',
                'capacity' => 4,
                'publish_now' => false,
            ]))->assertSessionHasNoErrors();
        $this->assertSame('Updated community rally', $session->refresh()->title);

        $this->owner($owner, $organization)
            ->put(route('owner.open-plays.update', $session), $this->sessionData($resource, [
                'title' => 'Updated community rally',
                'capacity' => 4,
                'price_per_player' => '151.00',
                'publish_now' => false,
            ]))
            ->assertSessionHasErrors('session');
        $this->assertSame('150.00', $session->refresh()->price_per_player);
    }

    public function test_paymongo_open_play_checkout_uses_server_snapshot_and_signed_webhook_confirms(): void
    {
        $this->enablePayMongo();
        Http::fake([
            'https://api.paymongo.test/v2/checkout_sessions' => Http::response([
                'data' => [
                    'id' => 'cs_open_play_123',
                    'attributes' => ['checkout_url' => 'https://checkout.paymongo.test/cs_open_play_123'],
                ],
            ]),
        ]);
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource);
        $player = User::factory()->create();

        $this->actingAs($player)
            ->post(route('player.open-plays.join', $session->reference), ['amount' => '0.01'])
            ->assertRedirect('https://checkout.paymongo.test/cs_open_play_123');

        $participant = OpenPlayParticipant::query()->sole();
        $payment = $participant->payment()->firstOrFail();
        Http::assertSent(function ($request) use ($session, $payment): bool {
            $body = $request->data();

            return $request->hasHeader('Idempotency-Key', $payment->reference)
                && data_get($body, 'data.attributes.line_items.0.amount') === 15000
                && data_get($body, 'data.attributes.metadata.payment_reference') === $payment->reference
                && data_get($body, 'data.attributes.metadata.open_play_reference') === $session->reference
                && data_get($body, 'data.attributes.success_url') === route('player.open-plays.payment.return', $session->reference)
                && data_get($body, 'data.attributes.cancel_url') === route('player.open-plays.show', $session->reference);
        });

        $payload = [
            'data' => [
                'id' => 'evt_open_play_paid',
                'type' => 'event',
                'attributes' => [
                    'type' => 'checkout_session.payment.paid',
                    'livemode' => false,
                    'created_at' => now('UTC')->timestamp,
                    'data' => [
                        'id' => 'cs_open_play_123',
                        'type' => 'checkout_session',
                        'attributes' => [
                            'reference_number' => $payment->reference,
                            'metadata' => ['payment_reference' => $payment->reference, 'open_play_reference' => $session->reference],
                            'line_items' => [[
                                'name' => $session->title,
                                'amount' => 15000,
                                'currency' => 'PHP',
                                'quantity' => 1,
                            ]],
                            'payments' => [[
                                'id' => 'pay_open_play_123',
                                'type' => 'payment',
                                'attributes' => [
                                    'amount' => 15000,
                                    'fee' => 0,
                                    'net_amount' => 15000,
                                    'currency' => 'PHP',
                                    'status' => 'paid',
                                    'source' => ['type' => 'gcash'],
                                ],
                            ]],
                        ],
                    ],
                ],
            ],
        ];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) now('UTC')->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$raw, 'whsk_test_open_play');

        $this->call('POST', route('webhooks.payments', 'paymongo'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_PAYMONGO_SIGNATURE' => "t={$timestamp},te={$signature},li=",
        ], $raw)->assertOk()->assertJsonPath('result', 'processed');

        $this->assertSame(OpenPlayParticipantStatus::Confirmed, $participant->refresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    public function test_open_play_checkout_return_reconciles_a_paid_paymongo_session_and_retry_reuses_its_original_checkout(): void
    {
        $this->enablePayMongo();
        $checkoutPaid = false;
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource);
        $player = User::factory()->create();

        Http::fake([
            'https://api.paymongo.test/v2/checkout_sessions' => Http::response([
                'data' => [
                    'id' => 'cs_open_play_resume_123',
                    'attributes' => ['checkout_url' => 'https://checkout.paymongo.test/cs_open_play_resume_123'],
                ],
            ]),
            'https://api.paymongo.test/v1/checkout_sessions/cs_open_play_resume_123' => function () use (&$payment, &$checkoutPaid) {
                $amountCentavos = $payment instanceof Payment
                    ? (int) round((float) $payment->amount * 100)
                    : 0;

                return Http::response([
                    'data' => [
                        'id' => 'cs_open_play_resume_123',
                        'attributes' => [
                            'reference_number' => $payment->reference,
                            'metadata' => ['payment_reference' => $payment->reference],
                            'livemode' => false,
                            'checkout_url' => 'https://checkout.paymongo.test/cs_open_play_resume_123',
                            'payments' => $checkoutPaid ? [[
                                'id' => 'pay_open_play_resume_123',
                                'attributes' => [
                                    'amount' => $amountCentavos,
                                    'currency' => 'PHP',
                                    'status' => 'paid',
                                ],
                            ]] : [],
                        ],
                    ],
                ]);
            },
        ]);

        $this->actingAs($player)
            ->post(route('player.open-plays.join', $session->reference))
            ->assertRedirect('https://checkout.paymongo.test/cs_open_play_resume_123');

        $participant = OpenPlayParticipant::query()->sole();
        $payment = $participant->payment()->firstOrFail();
        $this->assertSame('paymongo', $payment->provider);
        $this->assertSame('cs_open_play_resume_123', $payment->provider_reference);

        $this->actingAs($player)
            ->post(route('player.open-plays.checkout', $session->reference))
            ->assertRedirect('https://checkout.paymongo.test/cs_open_play_resume_123');

        $checkoutPaid = true;

        $this->actingAs($player)
            ->get(route('player.open-plays.payment.return', $session->reference))
            ->assertRedirect(route('player.open-plays.show', $session->reference));

        $this->assertSame(OpenPlayParticipantStatus::Confirmed, $participant->refresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    public function test_join_holds_capacity_and_verified_idempotent_webhook_confirms_and_creates_owner_earnings(): void
    {
        $provider = $this->installProvider();
        [$organization, , $resource, $owner] = $this->setupInventory();
        PlatformServiceFeeRule::factory()->create([
            'percentage_basis_points' => 500,
            'created_by_user_id' => User::factory(),
        ]);
        $session = $this->createSession($resource);
        $player = User::factory()->create();

        $this->actingAs($player)
            ->post(route('player.open-plays.join', $session->reference))
            ->assertRedirectContains('payments.example.test/open-play/');

        $participant = OpenPlayParticipant::query()->sole();
        $payment = $participant->payment()->firstOrFail();
        $this->assertSame(OpenPlayParticipantStatus::PendingPayment, $participant->status);
        $this->assertSame('150.00', $participant->amount);
        $this->assertSame('7.50', $participant->service_fee);
        $this->assertSame('157.50', $participant->total_paid);
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame(0, $session->confirmedCount());
        $this->assertSame(1, $session->occupiedCount());

        $this->actingAs($player)
            ->get(route('player.open-plays.payment.return', $session->reference))
            ->assertRedirect(route('player.open-plays.show', $session->reference));
        $this->assertSame(OpenPlayParticipantStatus::PendingPayment, $participant->refresh()->status);

        $event = $this->event($payment, PaymentStatus::Paid, 'open-play-paid-once');
        $this->postWebhook($provider, $event)->assertOk()->assertJsonPath('result', 'processed');
        $this->postWebhook($provider, $event)->assertOk()->assertJsonPath('result', 'duplicate');

        $this->assertSame(OpenPlayParticipantStatus::Confirmed, $participant->refresh()->status);
        $this->assertSame(PaymentStatus::Paid, $participant->payment_status);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertDatabaseHas('owner_settlement_entries', [
            'organization_id' => $organization->getKey(),
            'payment_id' => $payment->getKey(),
            'open_play_participant_id' => $participant->getKey(),
            'type' => OwnerSettlementEntryType::OpenPlayPayment->value,
            'amount' => '150.00',
        ]);
        $this->assertSame(1, $payment->settlementEntries()->where('type', OwnerSettlementEntryType::OpenPlayPayment)->count());
        $this->assertDatabaseHas('notification_deliveries', [
            'recipient_user_id' => $player->getKey(),
            'event_type' => 'booking.confirmed',
        ]);
        $this->assertDatabaseHas('notification_deliveries', [
            'recipient_user_id' => $owner->getKey(),
            'event_type' => 'booking.confirmed',
        ]);
    }

    public function test_open_play_online_earnings_become_available_only_after_the_session_has_ended(): void
    {
        $provider = $this->installProvider();
        [$organization, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource);
        $player = User::factory()->create();

        $this->actingAs($player)->post(route('player.open-plays.join', $session->reference));
        $participant = OpenPlayParticipant::query()->sole();
        $payment = $participant->payment()->firstOrFail();
        $this->postWebhook($provider, $this->event($payment, PaymentStatus::Paid, 'open-play-settlement-paid'))->assertOk();

        $entry = OwnerSettlementEntry::query()->where('payment_id', $payment->getKey())->sole();
        $this->assertSame(15000, app(OwnerBalanceService::class)->balances($organization->getKey())['pending']);

        $session->update(['ends_at' => now('UTC')->subDay()]);
        $entry->update(['available_at' => now('UTC')->subMinute()]);

        $this->assertSame(15000, app(OwnerBalanceService::class)->balances($organization->getKey())['available']);
    }

    public function test_owner_can_record_pay_at_venue_payment_or_release_an_unpaid_open_play_spot(): void
    {
        [$organization, , $resource, $owner] = $this->setupInventory();
        PlatformServiceFeeRule::factory()->fixed('25.00')->create();
        $paidSession = $this->createSession($resource);
        $paidPlayer = User::factory()->create();

        $this->actingAs($paidPlayer)
            ->post(route('player.open-plays.join', $paidSession->reference), ['payment_option' => 'pay_at_venue'])
            ->assertRedirect(route('player.open-plays.show', $paidSession->reference));

        $paidParticipant = OpenPlayParticipant::query()->where('open_play_id', $paidSession->getKey())->sole();
        $this->assertSame(OpenPlayParticipantStatus::Confirmed, $paidParticipant->status);
        $this->assertSame(PaymentStatus::Pending, $paidParticipant->payment_status);
        $pendingVenuePayment = $paidParticipant->payment()->firstOrFail();
        $this->assertSame(PaymentMode::PayAtVenue, $pendingVenuePayment->mode);
        $this->assertSame('0.00', $paidParticipant->service_fee);
        $this->assertSame('150.00', $paidParticipant->total_paid);
        $this->assertSame('0.00', $pendingVenuePayment->platform_service_fee_amount);
        $this->assertSame('150.00', $pendingVenuePayment->amount);

        $this->actingAs($paidPlayer)
            ->get(route('player.open-plays.show', $paidSession->reference))
            ->assertOk()
            ->assertSee('Your spot is reserved')
            ->assertSee('Pay ₱150.00 at')
            ->assertSee('No FinACourt service fee applies')
            ->assertSee('data-open-play-venue-payment-watch', false)
            ->assertDontSee('Service fee');

        $this->owner($owner, $organization)
            ->patch(route('owner.open-plays.participants.payment', [$paidSession, $paidParticipant]), [
                'status' => PaymentStatus::Paid->value,
                'note' => 'Cash received at the desk.',
            ])->assertRedirect();

        $this->assertSame(PaymentStatus::Paid, $paidParticipant->refresh()->payment_status);
        $this->assertSame(0, OwnerSettlementEntry::query()->where('payment_id', $paidParticipant->payment()->firstOrFail()->getKey())->count());

        $this->actingAs($paidPlayer)
            ->get(route('player.open-plays.show', $paidSession->reference))
            ->assertOk()
            ->assertSee('Payment recorded')
            ->assertSee('recorded your venue payment')
            ->assertSee('Paid at venue')
            ->assertDontSee('data-open-play-venue-payment-watch', false)
            ->assertDontSee('The venue will record payment after you pay there.');

        $unpaidSession = $this->createSession($resource, [], '11:00', '12:00');
        $unpaidPlayer = User::factory()->create();
        $this->actingAs($unpaidPlayer)
            ->post(route('player.open-plays.join', $unpaidSession->reference), ['payment_option' => 'pay_at_venue'])
            ->assertRedirect();
        $unpaidParticipant = OpenPlayParticipant::query()->where('open_play_id', $unpaidSession->getKey())->sole();

        $this->owner($owner, $organization)
            ->patch(route('owner.open-plays.participants.payment', [$unpaidSession, $unpaidParticipant]), [
                'status' => PaymentStatus::Failed->value,
            ])->assertRedirect();

        $this->assertSame(OpenPlayParticipantStatus::Expired, $unpaidParticipant->refresh()->status);
        $this->assertSame(PaymentStatus::Failed, $unpaidParticipant->payment_status);
    }

    public function test_open_play_loyalty_awards_one_online_checked_in_completed_session_per_venue_day_and_reverses_refunds(): void
    {
        $provider = $this->installProvider();
        [, $venue, $resource, $owner] = $this->setupInventory();
        $venue->update([
            'open_play_loyalty_active' => true,
            'open_play_loyalty_terms_version' => 1,
            'open_play_loyalty_stamps_required' => 5,
            'open_play_loyalty_discount_percent' => '10.00',
            'open_play_loyalty_discount_cap' => '100.00',
        ]);
        $session = $this->createSession($resource, [
            'loyalty_eligible' => true,
            'loyalty_terms_version' => 1,
            'loyalty_stamps_required' => 5,
            'loyalty_discount_percent' => '10.00',
            'loyalty_discount_cap' => '100.00',
        ]);
        $player = User::factory()->create();

        $this->actingAs($player)->post(route('player.open-plays.join', $session->reference));
        $participant = OpenPlayParticipant::query()->sole();
        $payment = $participant->payment()->firstOrFail();
        $this->postWebhook($provider, $this->event($payment, PaymentStatus::Paid, 'open-play-loyalty-paid'))->assertOk();

        $session->update([
            'starts_at' => now('UTC')->subHours(2),
            'ends_at' => now('UTC')->subHour(),
        ]);
        $this->owner($owner, $venue->organization)
            ->patch(route('owner.open-plays.participants.attendance', [$session, $participant]), ['status' => 'checked_in'])
            ->assertRedirect();
        $this->owner($owner, $venue->organization)
            ->post(route('owner.open-plays.complete', $session))
            ->assertRedirect();

        $this->assertDatabaseCount('open_play_loyalty_stamps', 1);

        $sameDaySecondSession = $this->createSession($resource, [
            'loyalty_eligible' => true,
            'loyalty_terms_version' => 1,
            'loyalty_stamps_required' => 5,
            'loyalty_discount_percent' => '10.00',
            'loyalty_discount_cap' => '100.00',
        ], '11:00', '12:00');
        $this->actingAs($player)->post(route('player.open-plays.join', $sameDaySecondSession->reference));
        $secondParticipant = OpenPlayParticipant::query()->where('open_play_id', $sameDaySecondSession->getKey())->sole();
        $secondPayment = $secondParticipant->payment()->firstOrFail();
        $this->postWebhook($provider, $this->event($secondPayment, PaymentStatus::Paid, 'open-play-second-loyalty-paid'))->assertOk();
        $sameDaySecondSession->update([
            'starts_at' => now('UTC')->subHours(4),
            'ends_at' => now('UTC')->subHours(3),
        ]);
        $this->owner($owner, $venue->organization)
            ->patch(route('owner.open-plays.participants.attendance', [$sameDaySecondSession, $secondParticipant]), ['status' => 'checked_in']);
        $this->owner($owner, $venue->organization)
            ->post(route('owner.open-plays.complete', $sameDaySecondSession));

        $this->assertDatabaseCount('open_play_loyalty_stamps', 1);

        $admin = User::factory()->platformAdmin()->create();
        app(RecordExternalRefund::class)->handle($payment, $admin, 'refund-open-play-loyalty');
        $this->assertNotNull(
            \Illuminate\Support\Facades\DB::table('open_play_loyalty_stamps')
                ->where('open_play_participant_id', $participant->getKey())
                ->value('reversed_at'),
        );
    }

    public function test_my_open_plays_separates_played_sessions_and_shows_open_play_loyalty_progress(): void
    {
        [, $venue, $resource] = $this->setupInventory();
        $venue->update([
            'open_play_loyalty_active' => true,
            'open_play_loyalty_stamps_required' => 5,
            'open_play_loyalty_discount_percent' => '10.00',
            'open_play_loyalty_discount_cap' => '100.00',
        ]);
        $player = User::factory()->create();
        $session = $this->createSession($resource, [
            'title' => 'Completed community rally',
            'starts_at' => now('UTC')->subHours(3),
            'ends_at' => now('UTC')->subHours(),
            'status' => OpenPlayStatus::Completed,
            'completed_at' => now('UTC')->subMinute(),
            'loyalty_eligible' => true,
            'loyalty_terms_version' => 1,
            'loyalty_stamps_required' => 5,
            'loyalty_discount_percent' => '10.00',
            'loyalty_discount_cap' => '100.00',
        ]);
        $participant = $session->participants()->create([
            'user_id' => $player->getKey(),
            'status' => OpenPlayParticipantStatus::CheckedIn,
            'payment_status' => PaymentStatus::Paid,
            'amount' => '150.00',
            'service_fee' => '5.00',
            'total_paid' => '155.00',
            'currency' => 'PHP',
            'joined_at' => now('UTC')->subDay(),
            'checked_in_at' => now('UTC')->subHours(2),
        ]);
        \Illuminate\Support\Facades\DB::table('open_play_loyalty_stamps')->insert([
            'venue_id' => $venue->getKey(),
            'player_user_id' => $player->getKey(),
            'open_play_participant_id' => $participant->getKey(),
            'local_play_date' => now('Asia/Manila')->subDay()->toDateString(),
            'terms_version' => 1,
            'stamps_required' => 5,
            'discount_percent' => '10.00',
            'discount_cap' => '100.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($player)
            ->get(route('player.open-plays.index'))
            ->assertOk()
            ->assertSee('Your group-play rewards')
            ->assertSee($venue->name)
            ->assertSee('1 stamp earned')
            ->assertSee('Played Open Plays')
            ->assertSee('Completed community rally')
            ->assertSee('Loyalty stamp earned');
    }

    public function test_active_holds_prevent_overselling_and_failed_or_expired_payments_release_spots(): void
    {
        $provider = $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource, ['capacity' => 2]);
        $players = User::factory()->count(3)->create();

        foreach ($players->take(2) as $player) {
            $this->actingAs($player)->post(route('player.open-plays.join', $session->reference))->assertRedirect();
        }

        $this->assertSame(0, $session->confirmedCount());
        $this->assertSame(2, $session->occupiedCount());
        $this->assertSame(OpenPlayStatus::Full, $session->refresh()->status);
        $this->actingAs($players[2])->post(route('player.open-plays.join', $session->reference))->assertSessionHasErrors('open_play');
        $this->assertDatabaseCount('open_play_participants', 2);

        $first = OpenPlayParticipant::query()->where('user_id', $players[0]->getKey())->firstOrFail();
        $payment = $first->payment()->firstOrFail();
        $this->postWebhook($provider, $this->event($payment, PaymentStatus::Failed, 'open-play-failed'))
            ->assertOk()->assertJsonPath('result', 'processed');
        $this->assertSame(OpenPlayParticipantStatus::Expired, $first->refresh()->status);
        $this->assertSame(OpenPlayStatus::Published, $session->refresh()->status);

        $second = OpenPlayParticipant::query()->where('user_id', $players[1]->getKey())->firstOrFail();
        $second->update(['slot_hold_expires_at' => now('UTC')->subSecond()]);
        $this->artisan('open-plays:expire-holds')->assertSuccessful();
        $this->assertSame(OpenPlayParticipantStatus::Expired, $second->refresh()->status);
        $this->assertSame(PaymentStatus::Cancelled, $second->payment()->firstOrFail()->status);
        $this->assertSame(0, $session->occupiedCount());
    }

    public function test_player_cancellation_uses_cutoff_and_external_refund_truthfully(): void
    {
        $provider = $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource);
        $player = User::factory()->create();
        $this->actingAs($player)->post(route('player.open-plays.join', $session->reference));
        $participant = OpenPlayParticipant::query()->sole();
        $payment = $participant->payment()->firstOrFail();
        $this->postWebhook($provider, $this->event($payment, PaymentStatus::Paid, 'paid-before-cancel'));

        $this->actingAs($player)
            ->patch(route('player.open-plays.cancel', $session->reference), ['reason' => 'Schedule changed'])
            ->assertRedirect();
        $this->assertTrue($participant->refresh()->refund_eligible);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertTrue($payment->requires_review);
        $this->assertNull($payment->refunded_at);

        $admin = User::factory()->platformAdmin()->create();
        app(RecordExternalRefund::class)->handle($payment, $admin, 'refund-provider-123');
        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
        $this->assertDatabaseHas('owner_settlement_entries', [
            'payment_id' => $payment->getKey(),
            'type' => OwnerSettlementEntryType::RefundAdjustment->value,
            'amount' => '-150.00',
        ]);
        $this->assertDatabaseHas('notification_deliveries', [
            'recipient_user_id' => $player->getKey(),
            'event_type' => 'payment.refunded',
        ]);
    }

    public function test_late_paid_webhook_requires_review_and_blocks_another_checkout_until_refunded(): void
    {
        $provider = $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource);
        $player = User::factory()->create();
        $this->actingAs($player)->post(route('player.open-plays.join', $session->reference));
        $participant = OpenPlayParticipant::query()->sole();
        $payment = $participant->payment()->firstOrFail();
        $participant->update(['slot_hold_expires_at' => now('UTC')->subSecond()]);
        $this->artisan('open-plays:expire-holds')->assertSuccessful();

        $this->postWebhook($provider, $this->event($payment, PaymentStatus::Paid, 'late-open-play-payment'))
            ->assertOk()
            ->assertJsonPath('result', 'review');

        $this->assertSame(OpenPlayParticipantStatus::Expired, $participant->refresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertTrue($payment->requires_review);
        $this->assertDatabaseMissing('owner_settlement_entries', ['payment_id' => $payment->getKey()]);
        $this->actingAs($player)->get(route('player.open-plays.index'))
            ->assertOk()
            ->assertSee($session->title);
        $this->actingAs($player)->get(route('player.open-plays.show', $session->reference))
            ->assertOk()
            ->assertSee('under review');
        $this->actingAs($player)->post(route('player.open-plays.join', $session->reference))
            ->assertSessionHasErrors('open_play');
        $this->assertDatabaseCount('payments', 1);

        app(RecordExternalRefund::class)->handle($payment, User::factory()->platformAdmin()->create(), 'late-refund-123');
        $this->actingAs($player)->post(route('player.open-plays.join', $session->reference))->assertRedirect();
        $this->assertDatabaseCount('open_play_participants', 1);
        $this->assertDatabaseCount('payments', 2);
        $this->assertSame(OpenPlayParticipantStatus::PendingPayment, $participant->refresh()->status);
    }

    public function test_late_payment_from_an_older_checkout_cannot_confirm_or_refund_a_newer_spot(): void
    {
        $provider = $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource);
        $player = User::factory()->create();
        $this->actingAs($player)->post(route('player.open-plays.join', $session->reference));
        $participant = OpenPlayParticipant::query()->sole();
        $olderPayment = $participant->payment()->firstOrFail();
        $participant->update(['slot_hold_expires_at' => now('UTC')->subSecond()]);
        $this->artisan('open-plays:expire-holds')->assertSuccessful();

        $this->actingAs($player)->post(route('player.open-plays.join', $session->reference))->assertRedirect();
        $newerPayment = $participant->refresh()->payment()->firstOrFail();
        $this->assertNotSame($olderPayment->getKey(), $newerPayment->getKey());

        $this->postWebhook($provider, $this->event($olderPayment, PaymentStatus::Paid, 'older-attempt-paid'))
            ->assertOk()
            ->assertJsonPath('result', 'review');
        $this->assertSame(OpenPlayParticipantStatus::PendingPayment, $participant->refresh()->status);
        $this->assertSame(PaymentStatus::Pending, $participant->payment_status);

        $this->postWebhook($provider, $this->event($newerPayment, PaymentStatus::Paid, 'newer-attempt-paid'))
            ->assertOk()
            ->assertJsonPath('result', 'processed');
        $this->assertSame(OpenPlayParticipantStatus::Confirmed, $participant->refresh()->status);
        $this->assertSame(PaymentStatus::Paid, $participant->payment_status);
        $this->assertDatabaseHas('owner_settlement_entries', ['payment_id' => $newerPayment->getKey(), 'amount' => '150.00']);
        $this->assertDatabaseMissing('owner_settlement_entries', ['payment_id' => $olderPayment->getKey()]);

        app(RecordExternalRefund::class)->handle($olderPayment, User::factory()->platformAdmin()->create(), 'older-refund-123');
        $this->assertSame(OpenPlayParticipantStatus::Confirmed, $participant->refresh()->status);
        $this->assertSame(PaymentStatus::Paid, $participant->payment_status);
    }

    public function test_late_player_cancellation_does_not_flag_a_refund(): void
    {
        $provider = $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource, ['cancellation_cutoff_at' => now('UTC')->subMinute()]);
        $player = User::factory()->create();
        $this->actingAs($player)->post(route('player.open-plays.join', $session->reference));
        $participant = OpenPlayParticipant::query()->sole();
        $payment = $participant->payment()->firstOrFail();
        $this->postWebhook($provider, $this->event($payment, PaymentStatus::Paid, 'late-cancel-paid'));

        $this->actingAs($player)->patch(route('player.open-plays.cancel', $session->reference))->assertRedirect();

        $this->assertFalse($participant->refresh()->refund_eligible);
        $this->assertFalse($payment->refresh()->requires_review);
        $this->assertSame(PaymentStatus::Paid, $payment->status);
    }

    public function test_owner_cancellation_cancels_unpaid_attempts_and_flags_paid_players_for_real_refunds(): void
    {
        $provider = $this->installProvider();
        [$organization, , $resource, $owner] = $this->setupInventory();
        $session = $this->createSession($resource);
        $paidPlayer = User::factory()->create();
        $holdingPlayer = User::factory()->create();
        $this->actingAs($paidPlayer)->post(route('player.open-plays.join', $session->reference));
        $paidParticipant = OpenPlayParticipant::query()->where('user_id', $paidPlayer->getKey())->firstOrFail();
        $paidPayment = $paidParticipant->payment()->firstOrFail();
        $this->postWebhook($provider, $this->event($paidPayment, PaymentStatus::Paid, 'owner-cancel-paid'));
        $this->actingAs($holdingPlayer)->post(route('player.open-plays.join', $session->reference));
        $pendingPayment = OpenPlayParticipant::query()->where('user_id', $holdingPlayer->getKey())->firstOrFail()->payment;

        $this->owner($owner, $organization)
            ->post(route('owner.open-plays.cancel', $session), ['reason' => 'Court maintenance'])
            ->assertRedirect();

        $this->assertSame(OpenPlayStatus::Cancelled, $session->refresh()->status);
        $this->assertTrue($paidPayment->refresh()->requires_review);
        $this->assertSame(PaymentStatus::Paid, $paidPayment->status);
        $this->assertSame(PaymentStatus::Cancelled, $pendingPayment->refresh()->status);
        $this->assertDatabaseHas('payment_transitions', [
            'payment_id' => $pendingPayment->getKey(),
            'source' => 'owner_open_play_cancellation',
            'to_status' => PaymentStatus::Cancelled->value,
        ]);
        $this->assertDatabaseHas('notification_deliveries', [
            'recipient_user_id' => $paidPlayer->getKey(),
            'event_type' => 'booking.cancelled',
        ]);
    }

    public function test_discovery_visibility_and_seo_rules_are_enforced(): void
    {
        [, , $resource] = $this->setupInventory();
        $public = $this->createSession($resource, ['title' => 'Public Sunday Rally']);
        $draft = $this->createSession($resource, ['title' => 'Draft Rally', 'status' => OpenPlayStatus::Draft], '11:00', '12:00');
        $invite = $this->createSession($resource, [
            'title' => 'Private Club Rally',
            'visibility' => OpenPlayVisibility::InviteOnly,
        ], '13:00', '14:00');

        $this->get(route('marketplace.open-plays.index'))
            ->assertOk()
            ->assertSee($public->title)
            ->assertDontSee($draft->title)
            ->assertDontSee($invite->title);
        $this->get(route('marketplace.open-plays.show', $public->reference))
            ->assertOk()->assertSee('index,follow')->assertSee(route('marketplace.open-plays.show', $public->reference));
        $this->get(route('marketplace.open-plays.show', $invite->reference))
            ->assertOk()->assertSee('noindex,follow')->assertSee('Invite only');
    }

    public function test_live_schedule_merges_an_open_play_and_shows_price_and_committed_players(): void
    {
        [, $venue, $resource] = $this->setupInventory();
        $session = $this->createSession($resource, ['capacity' => 4], '09:00', '12:00');

        $session->participants()->create([
            'user_id' => User::factory()->create()->getKey(),
            'status' => OpenPlayParticipantStatus::Confirmed,
            'payment_status' => PaymentStatus::Paid,
            'amount' => '150.00',
            'service_fee' => '0.00',
            'total_paid' => '150.00',
            'currency' => 'PHP',
            'joined_at' => now('UTC'),
        ]);
        // An expired checkout hold is not a joined player and must not inflate
        // the public count shown in the schedule.
        $session->participants()->create([
            'user_id' => User::factory()->create()->getKey(),
            'status' => OpenPlayParticipantStatus::Expired,
            'payment_status' => PaymentStatus::Cancelled,
            'amount' => '150.00',
            'service_fee' => '0.00',
            'total_paid' => '150.00',
            'currency' => 'PHP',
            'joined_at' => now('UTC')->subHour(),
        ]);

        $response = $this->get(route('marketplace.venues.show', [
            'venueSlug' => $venue->slug,
            'date' => $this->futureDate(),
        ]));

        $response
            ->assertOk()
            ->assertSee('₱150 / player')
            ->assertSee('1/4 joined')
            ->assertSee($session->title);
        $this->assertSame(1, substr_count(
            $response->getContent(),
            'data-open-play-block="'.$session->reference.'"',
        ));
    }

    public function test_attendance_and_completion_are_tenant_safe(): void
    {
        [$organization, , $resource, $owner] = $this->setupInventory();
        [$otherOrganization, , , $otherOwner] = $this->setupInventory('Other Attendance Courts');
        $session = $this->createSession($resource, [
            'starts_at' => now('UTC')->subHours(2),
            'ends_at' => now('UTC')->subHour(),
            'cancellation_cutoff_at' => now('UTC')->subDay(),
        ]);
        $participant = $session->participants()->create([
            'user_id' => User::factory()->create()->getKey(),
            'status' => OpenPlayParticipantStatus::Confirmed,
            'payment_status' => PaymentStatus::Paid,
            'amount' => '150.00',
            'service_fee' => '0.00',
            'total_paid' => '150.00',
            'currency' => 'PHP',
            'joined_at' => now('UTC')->subDay(),
        ]);

        $this->owner($otherOwner, $otherOrganization)
            ->patch(route('owner.open-plays.participants.attendance', [$session, $participant]), ['status' => 'checked_in'])
            ->assertForbidden();
        $this->owner($owner, $organization)
            ->patch(route('owner.open-plays.participants.attendance', [$session, $participant]), ['status' => 'no_show'])
            ->assertRedirect();
        $this->assertSame(OpenPlayParticipantStatus::NoShow, $participant->refresh()->status);

        $this->owner($owner, $organization)
            ->post(route('owner.open-plays.complete', $session))
            ->assertRedirect();
        $this->assertSame(OpenPlayStatus::Completed, $session->refresh()->status);
    }

    public function test_owner_can_create_a_shared_two_court_session_and_run_a_fifo_rotation(): void
    {
        [$organization, $venue, $firstCourt, $owner] = $this->setupInventory('Shared Court Open Play');
        $secondCourt = CourtResource::factory()->for($venue)->for($firstCourt->sport)->create([
            'name' => 'Court 2', 'booking_increment_minutes' => 30, 'is_active' => true,
        ]);
        $otherSport = Sport::factory()->create(['is_active' => true]);
        $otherSportCourt = CourtResource::factory()->for($venue)->for($otherSport)->create([
            'name' => 'Other sport court', 'booking_increment_minutes' => 30, 'is_active' => true,
        ]);

        $this->owner($owner, $organization)->post(route('owner.open-plays.store'), $this->sessionData($firstCourt, [
            'resource_ids' => [$firstCourt->getKey(), $secondCourt->getKey()],
            'players_per_court' => 2,
            'capacity' => 3,
        ]))->assertSessionHasErrors('capacity');

        $this->owner($owner, $organization)->post(route('owner.open-plays.store'), $this->sessionData($firstCourt, [
            'resource_ids' => [$firstCourt->getKey(), $otherSportCourt->getKey()],
            'players_per_court' => 2,
            'capacity' => 4,
        ]))->assertSessionHasErrors('resource_ids');

        $this->owner($owner, $organization)->post(route('owner.open-plays.store'), $this->sessionData($firstCourt, [
            'resource_ids' => [$firstCourt->getKey(), $secondCourt->getKey()],
            'players_per_court' => 2,
            'capacity' => 4,
        ]))->assertRedirect();

        $session = OpenPlay::query()->sole();
        $this->assertSame(2, $session->resources()->count());
        $this->assertSame(2, $session->players_per_court);

        $this->owner($owner, $organization)->post(route('owner.open-plays.store'), $this->sessionData($secondCourt, [
            'start_time' => '09:30',
            'end_time' => '10:30',
        ]))->assertSessionHasErrors('session');

        $session->update([
            'starts_at' => now('UTC')->subHour(),
            'ends_at' => now('UTC')->addHour(),
        ]);
        $players = collect(range(1, 2))->map(fn () => $session->participants()->create([
            'user_id' => User::factory()->create()->getKey(),
            'status' => OpenPlayParticipantStatus::Confirmed,
            'payment_status' => PaymentStatus::Paid,
            'amount' => '150.00', 'service_fee' => '0.00', 'total_paid' => '150.00', 'currency' => 'PHP', 'joined_at' => now('UTC'),
        ]));

        $this->owner($owner, $organization)->post(route('owner.open-plays.live.start', $session))->assertRedirect();
        foreach ($players as $player) {
            $this->owner($owner, $organization)->patch(route('owner.open-plays.participants.attendance', [$session, $player]), ['status' => 'checked_in'])->assertRedirect();
        }
        $this->assertDatabaseCount('open_play_live_queue_entries', 2);

        $this->owner($owner, $organization)->post(route('owner.open-plays.live.matches.store', $session), [
            'resource_id' => $secondCourt->getKey(),
            'participant_ids' => $players->pluck('id')->all(),
        ])->assertRedirect();
        $this->assertDatabaseHas('open_play_live_matches', ['open_play_id' => $session->getKey(), 'resource_id' => $secondCourt->getKey(), 'status' => 'active']);
        $this->assertDatabaseCount('open_play_live_queue_entries', 2);
        $this->assertDatabaseHas('open_play_live_queue_entries', ['status' => 'playing']);

        $match = $session->liveMatches()->where('status', 'active')->sole();
        $this->owner($owner, $organization)->post(route('owner.open-plays.live.matches.finish', [$session, $match]))->assertRedirect();
        $this->assertDatabaseMissing('open_play_live_queue_entries', ['status' => 'playing']);
        $this->assertDatabaseHas('open_play_live_queue_entries', ['games_played' => 1, 'status' => 'queued']);
    }

    public function test_live_rotation_recommends_lowest_game_players_and_excludes_paused_players(): void
    {
        [$organization, , $court, $owner] = $this->setupInventory('Fair Rotation Courts');
        $session = $this->createSession($court, ['players_per_court' => 2, 'capacity' => 5]);
        $session->update(['starts_at' => now('UTC')->subHour(), 'ends_at' => now('UTC')->addHour()]);

        $players = collect(range(1, 5))->map(fn () => $session->participants()->create([
            'user_id' => User::factory()->create()->getKey(),
            'status' => OpenPlayParticipantStatus::Confirmed,
            'payment_status' => PaymentStatus::Paid,
            'amount' => '150.00', 'service_fee' => '0.00', 'total_paid' => '150.00', 'currency' => 'PHP', 'joined_at' => now('UTC'),
        ]));

        $this->owner($owner, $organization)->post(route('owner.open-plays.live.start', $session))->assertRedirect();
        foreach ($players as $player) {
            $this->owner($owner, $organization)->patch(route('owner.open-plays.participants.attendance', [$session, $player]), ['status' => 'checked_in'])->assertRedirect();
        }

        $entries = $session->liveQueueEntries()->orderBy('queue_position')->get()->values();
        $entries[2]->update(['games_played' => 1]);
        $entries[3]->update(['games_played' => 2]);
        $entries[4]->update(['status' => 'paused']);

        $response = $this->owner($owner, $organization)
            ->getJson(route('owner.open-plays.live.recommendation', [$session, 'resource_id' => $court->getKey()]))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('fairness.lowest_games', 0)
            ->assertJsonPath('fairness.highest_games', 2);

        $this->assertEqualsCanonicalizing(
            [$players[0]->getKey(), $players[1]->getKey()],
            $response->json('participant_ids'),
        );
        $response->assertJsonMissing(['participant_id' => $players[4]->getKey()]);
    }

    public function test_live_rotation_requires_enough_queued_players_and_recommendation_is_authorized(): void
    {
        [$organization, , $court, $owner] = $this->setupInventory('Rotation Authorization Courts');
        [$otherOrganization, , , $otherOwner] = $this->setupInventory('Other Rotation Courts');
        $session = $this->createSession($court, ['players_per_court' => 4, 'capacity' => 4]);
        $session->update(['starts_at' => now('UTC')->subHour(), 'ends_at' => now('UTC')->addHour()]);

        $this->owner($owner, $organization)->post(route('owner.open-plays.live.start', $session))->assertRedirect();
        $this->owner($otherOwner, $otherOrganization)
            ->getJson(route('owner.open-plays.live.recommendation', [$session, 'resource_id' => $court->getKey()]))
            ->assertForbidden();
        $this->owner($owner, $organization)
            ->getJson(route('owner.open-plays.live.recommendation', [$session, 'resource_id' => $court->getKey()]))
            ->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonPath('participant_ids', []);
    }

    public function test_completing_with_a_large_fairness_gap_requires_confirmation_but_does_not_block_staff(): void
    {
        [$organization, , $court, $owner] = $this->setupInventory('Completion Fairness Courts');
        $session = $this->createSession($court, ['players_per_court' => 2, 'capacity' => 2]);
        $session->update(['starts_at' => now('UTC')->subHours(2), 'ends_at' => now('UTC')->subMinute()]);

        $players = collect(range(1, 2))->map(fn () => $session->participants()->create([
            'user_id' => User::factory()->create()->getKey(),
            'status' => OpenPlayParticipantStatus::Confirmed,
            'payment_status' => PaymentStatus::Paid,
            'amount' => '150.00', 'service_fee' => '0.00', 'total_paid' => '150.00', 'currency' => 'PHP', 'joined_at' => now('UTC'),
        ]));
        $this->owner($owner, $organization)->post(route('owner.open-plays.live.start', $session))->assertRedirect();
        foreach ($players as $player) {
            $this->owner($owner, $organization)->patch(route('owner.open-plays.participants.attendance', [$session, $player]), ['status' => 'checked_in'])->assertRedirect();
        }
        $session->liveQueueEntries()->where('open_play_participant_id', $players[1]->getKey())->update(['games_played' => 2]);

        $this->owner($owner, $organization)->post(route('owner.open-plays.complete', $session))
            ->assertSessionHasErrors('fairness');
        $this->assertNotSame(OpenPlayStatus::Completed, $session->refresh()->status);

        $this->owner($owner, $organization)->post(route('owner.open-plays.complete', $session), ['confirm_fairness' => true])
            ->assertRedirect();
        $this->assertSame(OpenPlayStatus::Completed, $session->refresh()->status);
    }

    /** @return array{Organization, Venue, CourtResource, User} */
    private function setupInventory(string $name = 'Open Play Test Courts'): array
    {
        $organization = Organization::factory()->create(['timezone' => 'Asia/Manila']);
        $owner = User::factory()->create();
        Membership::factory()->owner()->for($owner)->for($organization)->create();
        $venue = Venue::factory()->for($organization)->published()->verified()->create([
            'name' => $name,
            'slug' => str($name)->slug().'-'.str()->random(6),
            'city' => 'Marawi City',
            'city_slug' => 'marawi-city',
            'province' => 'Lanao del Sur',
            'province_slug' => 'lanao-del-sur',
        ]);
        $sport = Sport::query()->firstOrCreate(
            ['slug' => 'pickleball'],
            ['name' => 'Pickleball', 'is_active' => true],
        );
        $resource = CourtResource::factory()->for($venue)->for($sport)->create([
            'name' => 'Court 1',
            'booking_increment_minutes' => 30,
            'is_active' => true,
        ]);

        foreach (range(0, 6) as $day) {
            OperatingHour::factory()->for($venue)->create([
                'day_of_week' => $day,
                'is_closed' => false,
                'opens_at' => '08:00',
                'closes_at' => '22:00',
            ]);
        }

        return [$organization, $venue, $resource, $owner];
    }

    /** @param array<string, mixed> $overrides */
    public function test_purchaser_can_hold_up_to_four_named_open_play_seats_in_one_online_checkout(): void
    {
        $provider = $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource, ['capacity' => 6, 'price_per_player' => '150.00']);
        $player = User::factory()->create(['name' => 'Purchaser']);

        $request = $this->joinRequest([
            'seat_count' => 3,
            'guest_names' => ['Alex Guest', 'Bea Guest'],
            'payment_option' => 'online',
        ]);
        $result = app(\App\OpenPlays\JoinOpenPlay::class)->handle($session, $player, $request);

        $root = $result['participant']->refresh();
        $this->assertSame(3, $root->group_size);
        $this->assertTrue($root->is_purchaser);
        $this->assertSame('450.00', $root->amount);
        $this->assertSame(2, $root->guestSeats()->count());
        $this->assertSame(['Alex Guest', 'Bea Guest'], $root->guestSeats()->pluck('guest_name')->all());
        $this->assertSame(3, OpenPlayParticipant::query()->where('open_play_id', $session->getKey())->count());
        $this->assertSame($root->total_paid, $result['payment']->amount);
        $this->assertSame(3, app(\App\OpenPlays\OpenPlayCapacity::class)->occupiedLocked($session));
        $this->assertSame($provider->key(), $result['payment']->provider);
    }

    public function test_group_open_play_payment_confirms_every_named_seat_but_not_guest_loyalty(): void
    {
        $provider = $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource, ['capacity' => 6, 'loyalty_eligible' => true]);
        $player = User::factory()->create();
        $request = $this->joinRequest(['seat_count' => 2, 'guest_names' => ['Guest One'], 'payment_option' => 'online']);
        $result = app(\App\OpenPlays\JoinOpenPlay::class)->handle($session, $player, $request);

        $this->postWebhook($provider, $this->event($result['payment'], PaymentStatus::Paid, 'group-paid-1'))->assertOk();
        $root = $result['participant']->refresh();
        $guest = $root->guestSeats()->sole();
        $this->assertSame(OpenPlayParticipantStatus::Confirmed, $root->status);
        $this->assertSame(OpenPlayParticipantStatus::Confirmed, $guest->status);
        $this->assertSame(PaymentStatus::Paid, $guest->payment_status);
        $this->assertNull($guest->user_id);
        $this->assertFalse(app(\App\OpenPlays\OpenPlayLoyalty::class)->award($guest));
    }

    public function test_group_open_play_rejects_pay_at_venue(): void
    {
        $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource, ['capacity' => 2]);
        $player = User::factory()->create();

        $this->expectException(ValidationException::class);
        app(\App\OpenPlays\JoinOpenPlay::class)->handle($session, $player, $this->joinRequest([
            'seat_count' => 2, 'guest_names' => ['Guest'], 'payment_option' => 'pay_at_venue',
        ]));
    }

    public function test_purchaser_can_cancel_one_paid_guest_seat_without_cancelling_the_remaining_group(): void
    {
        $provider = $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource, ['capacity' => 4]);
        $player = User::factory()->create();
        $joined = app(\App\OpenPlays\JoinOpenPlay::class)->handle(
            $session,
            $player,
            $this->joinRequest(['seat_count' => 2, 'guest_names' => ['Guest One'], 'payment_option' => 'online']),
        );
        $this->postWebhook($provider, $this->event($joined['payment'], PaymentStatus::Paid, 'group-cancel-paid'))->assertOk();

        $root = $joined['participant']->refresh();
        $guest = $root->guestSeats()->sole();
        $this->actingAs($player)
            ->patch(route('player.open-plays.cancel', $session->reference), ['seat' => $guest->getKey(), 'reason' => 'Guest cannot attend'])
            ->assertRedirect();

        $this->assertSame(OpenPlayParticipantStatus::Confirmed, $root->refresh()->status);
        $this->assertSame(OpenPlayParticipantStatus::Cancelled, $guest->refresh()->status);
        $this->assertTrue($guest->refund_eligible);
        $this->assertSame(PaymentStatus::Paid, $joined['payment']->refresh()->status);
        $this->assertDatabaseHas('refund_requests', [
            'open_play_participant_id' => $guest->getKey(),
            'payment_id' => $joined['payment']->getKey(),
            'status' => RefundRequestStatus::Requested->value,
        ]);
    }

    public function test_a_group_seat_refund_only_refunds_that_named_seat_and_keeps_the_group_payment_paid(): void
    {
        $provider = $this->installProvider();
        [, , $resource] = $this->setupInventory();
        $session = $this->createSession($resource, ['capacity' => 6]);
        $player = User::factory()->create();
        $joined = app(\App\OpenPlays\JoinOpenPlay::class)->handle(
            $session,
            $player,
            $this->joinRequest(['seat_count' => 2, 'guest_names' => ['Guest One'], 'payment_option' => 'online']),
        );
        $this->postWebhook($provider, $this->event($joined['payment'], PaymentStatus::Paid, 'group-refund-paid'))->assertOk();

        $root = $joined['participant']->refresh();
        $guest = $root->guestSeats()->sole();
        $guest->update(['status' => OpenPlayParticipantStatus::Cancelled, 'refund_eligible' => true]);
        $refund = RefundRequest::query()->create([
            'organization_id' => $session->organization_id,
            'booking_id' => null,
            'open_play_participant_id' => $guest->getKey(),
            'payment_id' => $joined['payment']->getKey(),
            'reference' => 'RFD-'.str()->ulid(),
            'status' => RefundRequestStatus::Requested,
            'amount' => $guest->unit_total,
            'currency' => 'PHP',
            'reason' => 'Guest cannot attend.',
            'requested_by_user_id' => $player->getKey(),
            'provider' => $provider->key(),
            'provider_payment_reference' => $joined['payment']->provider_payment_reference,
            'requested_at' => now(),
        ]);

        app(\App\Refunds\ApplyRefundUpdate::class)->handle(
            refundRequestId: $refund->getKey(),
            target: RefundRequestStatus::Refunded,
            provider: $provider->key(),
            providerRefundReference: 'refund-guest-one',
            providerPaymentReference: $joined['payment']->provider_payment_reference,
            amount: $guest->unit_total,
            currency: 'PHP',
            externalEventId: 'group-seat-refund-one',
        );

        $this->assertSame(RefundRequestStatus::Refunded, $refund->refresh()->status);
        $this->assertSame(PaymentStatus::Refunded, $guest->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Paid, $joined['payment']->refresh()->status);
        $this->assertSame($guest->unit_total, $joined['payment']->refunded_amount);
        $this->assertSame(PaymentStatus::Paid, $root->refresh()->payment_status);
    }

    private function createSession(CourtResource $resource, array $overrides = [], string $startTime = '09:00', string $endTime = '10:00'): OpenPlay
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $this->futureDate().' '.$startTime, 'Asia/Manila')->utc();
        $end = CarbonImmutable::createFromFormat('!Y-m-d H:i', $this->futureDate().' '.$endTime, 'Asia/Manila')->utc();

        return OpenPlay::query()->create([
            'organization_id' => $resource->venue->organization_id,
            'venue_id' => $resource->venue_id,
            'resource_id' => $resource->getKey(),
            'sport_id' => $resource->sport_id,
            'created_by_user_id' => $resource->venue->organization->memberships()->where('role', 'owner')->value('user_id'),
            'reference' => 'OP-'.str()->ulid(),
            'title' => 'Saturday Pickleball Open Play',
            'description' => 'Friendly games for local players.',
            'rules' => 'Bring your own paddle.',
            'starts_at' => $start,
            'ends_at' => $end,
            'timezone' => 'Asia/Manila',
            'price_per_player' => '150.00',
            'capacity' => 4,
            'skill_level' => OpenPlaySkillLevel::Any,
            'visibility' => OpenPlayVisibility::Public,
            'status' => OpenPlayStatus::Published,
            'published_at' => now('UTC'),
            'cancellation_cutoff_at' => $start->subHours(12),
            ...$overrides,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function sessionData(CourtResource $resource, array $overrides = []): array
    {
        return [
            'resource_id' => $resource->getKey(),
            'title' => 'Saturday Pickleball Open Play',
            'description' => 'Friendly games for local players.',
            'rules' => 'Bring your own paddle.',
            'session_date' => $this->futureDate(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'price_per_player' => '150.00',
            'capacity' => 8,
            'skill_level' => OpenPlaySkillLevel::Any->value,
            'visibility' => OpenPlayVisibility::Public->value,
            'publish_now' => true,
            ...$overrides,
        ];
    }

    private function owner(User $owner, Organization $organization): static
    {
        return $this->actingAs($owner)->withSession(['tenant.organization_id' => $organization->getKey()]);
    }

    private function installProvider(): OpenPlayTestPaymentProvider
    {
        $provider = new OpenPlayTestPaymentProvider('open-play-test-secret');
        app(PaymentProviderRegistry::class)->register($provider);
        config()->set('payments.online_provider', $provider->key());

        return $provider;
    }

    private function enablePayMongo(): void
    {
        config()->set('payments.default', 'paymongo');
        config()->set('payments.online_provider', 'paymongo');
        config()->set('payments.providers.paymongo.enabled', true);
        config()->set('payments.providers.paymongo.mode', 'test');
        config()->set('payments.providers.paymongo.api_base_url', 'https://api.paymongo.test');
        config()->set('payments.providers.paymongo.secret_key', 'sk_test_open_play');
        config()->set('payments.providers.paymongo.webhook_secret', 'whsk_test_open_play');
        config()->set('payments.providers.paymongo.payment_method_types', ['card', 'gcash', 'qrph']);
        config()->set('payments.providers.paymongo.signature_tolerance_seconds', 300);
    }

    /** @return array<string, string> */
    private function event(Payment $payment, PaymentStatus $status, string $eventId): array
    {
        return [
            'event_id' => $eventId,
            'payment_reference' => $payment->reference,
            'provider_reference' => $payment->provider_reference ?? 'provider-'.$payment->reference,
            'status' => $status->value,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
        ];
    }

    /** @param array<string, string> $event */
    private function postWebhook(OpenPlayTestPaymentProvider $provider, array $event)
    {
        return $this->withHeader('X-Open-Play-Signature', $provider->sign($event))
            ->postJson(route('webhooks.payments', $provider->key()), $event);
    }

    private function futureDate(): string
    {
        return now('Asia/Manila')->addDays(7)->toDateString();
    }

    /** @param array<string, mixed> $input */
    private function joinRequest(array $input): Request
    {
        $request = Request::create('/open-play/join', 'POST', $input);
        $request->setLaravelSession(app('session')->driver());
        $request->session()->start();

        return $request;
    }
}

class OpenPlayTestPaymentProvider implements WebhookPaymentProvider
{
    public function __construct(private readonly string $secret) {}

    public function key(): string
    {
        return 'open-play-test';
    }

    public function mode(): PaymentMode
    {
        return PaymentMode::HostedCheckout;
    }

    public function supportsHostedCheckout(): bool
    {
        return true;
    }

    public function createHostedCheckout(Payment $payment): HostedCheckout
    {
        return new HostedCheckout(
            'https://payments.example.test/open-play/'.$payment->reference,
            'provider-'.$payment->reference,
        );
    }

    public function verifyWebhook(Request $request): VerifiedPaymentEvent
    {
        $expected = hash_hmac('sha256', $request->getContent(), $this->secret);
        $signature = (string) $request->header('X-Open-Play-Signature');

        if ($signature === '' || ! hash_equals($expected, $signature)) {
            throw new InvalidWebhookSignature;
        }

        $data = $request->json()->all();

        return new VerifiedPaymentEvent(
            eventId: $data['event_id'],
            paymentReference: $data['payment_reference'],
            providerReference: $data['provider_reference'],
            status: PaymentStatus::from($data['status']),
            amount: $data['amount'],
            currency: $data['currency'],
        );
    }

    /** @param array<string, string> $event */
    public function sign(array $event): string
    {
        return hash_hmac('sha256', json_encode($event, JSON_THROW_ON_ERROR), $this->secret);
    }
}
