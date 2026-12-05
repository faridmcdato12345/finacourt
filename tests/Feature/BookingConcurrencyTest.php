<?php

namespace Tests\Feature;

use App\Bookings\CreateBooking;
use App\Bookings\CreateReservationGroup;
use App\Bookings\CancelBooking;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\OrganizationPermission;
use App\Enums\PaymentMode;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\CourtResource;
use App\Models\Membership;
use App\Models\OperatingHour;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\ReservationGroup;
use App\Models\Sport;
use App\Models\User;
use App\Models\Venue;
use App\Payments\ApplyVerifiedPaymentEvent;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\CreatePaymentAttempt;
use App\Payments\HostedCheckout;
use App\Payments\PaymentProviderRegistry;
use App\Payments\VerifiedPaymentEvent;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\ConcurrentDatabaseHarness;
use Tests\TestCase;

/**
 * Uses committed setup data and independently connected MySQL processes.
 *
 * @group concurrency
 */
class BookingConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    public function test_two_customers_contending_for_one_slot_create_one_active_booking_and_payment(): void
    {
        [$organization, $owner, , [$court]] = $this->inventory();
        $players = User::factory()->count(2)->create();
        $date = $this->bookingDate();
        $this->enableHostedCheckout();

        $race = $this->race(2, function (int $attempt) use ($organization, $owner, $court, $date, $players): string {
            return $this->attemptBooking($organization, $owner, $this->publicHoldData($court, $date, '18:00', '19:00'), $players[$attempt - 1]);
        });

        $this->assertRace($race, attempts: 2, created: 1, rejected: 1);
        $this->assertNoActiveOverlaps($court);
        $this->assertSame(1, Booking::query()->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(2, collect($race['results'])->pluck('connection_id')->unique()->count());
    }

    public function test_ten_customers_contending_for_one_slot_create_exactly_one_active_booking(): void
    {
        [$organization, $owner, , [$court]] = $this->inventory();
        $players = User::factory()->count(10)->create();
        $date = $this->bookingDate();

        $race = $this->race(10, function (int $attempt) use ($organization, $owner, $court, $date, $players): string {
            return $this->attemptBooking($organization, $owner, $this->manualData($court, $date, '18:00', '19:00'), $players[$attempt - 1]);
        });

        $this->assertRace($race, attempts: 10, created: 1, rejected: 9);
        $this->assertNoActiveOverlaps($court);
        $this->assertSame(1, Booking::query()->count());
        $this->assertSame(10, collect($race['results'])->pluck('connection_id')->unique()->count());
    }

    public function test_one_hundred_attempts_use_a_bounded_real_worker_pool_without_duplicate_bookings(): void
    {
        [$organization, $owner, , [$court]] = $this->inventory();
        $players = User::factory()->count(100)->create();
        $date = $this->bookingDate();
        $workerPool = min(20, max(2, (int) env('FINACOURT_CONCURRENCY_WORKERS', 20)));

        $race = $this->race(100, function (int $attempt) use ($organization, $owner, $court, $date, $players): string {
            return $this->attemptBooking($organization, $owner, $this->manualData($court, $date, '18:00', '19:00'), $players[$attempt - 1]);
        }, $workerPool);

        $this->assertRace($race, attempts: 100, created: 1, rejected: 99);
        $this->assertGreaterThanOrEqual(2, collect($race['results'])->pluck('connection_id')->unique()->count());
        $this->assertNoActiveOverlaps($court);
        $this->assertSame(1, Booking::query()->count());
    }

    public function test_different_courts_can_be_booked_concurrently_without_cross_court_conflicts(): void
    {
        [$organization, $owner, , $courts] = $this->inventory(courts: 10);
        $players = User::factory()->count(10)->create();
        $date = $this->bookingDate();

        $race = $this->race(10, function (int $attempt) use ($organization, $owner, $courts, $date, $players): string {
            $court = $courts[$attempt - 1];

            return $this->attemptBooking($organization, $owner, $this->manualData($court, $date, '18:00', '19:00'), $players[$attempt - 1]);
        });

        $this->assertRace($race, attempts: 10, created: 10, rejected: 0);
        $this->assertSame(10, Booking::query()->count());
        foreach ($courts as $court) {
            $this->assertNoActiveOverlaps($court);
        }
    }

    public function test_overlapping_windows_conflict_while_adjacent_windows_both_succeed(): void
    {
        [$organization, $owner, , [$court]] = $this->inventory();
        $players = User::factory()->count(4)->create();
        $date = $this->bookingDate();

        $overlap = $this->race(2, function (int $attempt) use ($organization, $owner, $court, $date, $players): string {
            [$start, $end] = $attempt === 1 ? ['18:00', '19:00'] : ['18:30', '19:30'];

            return $this->attemptBooking($organization, $owner, $this->manualData($court, $date, $start, $end), $players[$attempt - 1]);
        });

        $this->assertRace($overlap, attempts: 2, created: 1, rejected: 1);
        $this->assertNoActiveOverlaps($court);

        Booking::query()->delete();
        $adjacent = $this->race(2, function (int $attempt) use ($organization, $owner, $court, $date, $players): string {
            [$start, $end] = $attempt === 1 ? ['18:00', '19:00'] : ['19:00', '20:00'];

            return $this->attemptBooking($organization, $owner, $this->manualData($court, $date, $start, $end), $players[$attempt + 1]);
        });

        $this->assertRace($adjacent, attempts: 2, created: 2, rejected: 0);
        $this->assertSame(2, Booking::query()->count());
        $this->assertNoActiveOverlaps($court);
    }

    public function test_public_online_hold_and_staff_manual_booking_contend_for_the_same_slot(): void
    {
        [$organization, , , [$court]] = $this->inventory();
        $player = User::factory()->create();
        $staff = User::factory()->create();
        Membership::factory()->withPermissions([OrganizationPermission::ManageBookings])
            ->for($staff)->for($organization)->create();
        $this->assertTrue($staff->can('manageBookings', $organization));
        $date = $this->bookingDate();
        $this->enableHostedCheckout();

        $race = $this->race(2, function (int $attempt) use ($organization, $court, $date, $player, $staff): string {
            return $attempt === 1
                ? $this->attemptBooking($organization, $player, $this->publicHoldData($court, $date, '18:00', '19:00'), $player)
                : $this->attemptBooking($organization, $staff, $this->manualData($court, $date, '18:00', '19:00', BookingSource::WalkIn));
        });

        $this->assertRace($race, attempts: 2, created: 1, rejected: 1);
        $this->assertNoActiveOverlaps($court);
        $this->assertSame(1, Booking::query()->count());
        $this->assertLessThanOrEqual(1, Payment::query()->count());
    }

    public function test_overlapping_multi_court_holds_are_atomic_and_deadlock_free(): void
    {
        [, , $venue, [$first, $second]] = $this->inventory(courts: 2);
        $players = User::factory()->count(2)->create();
        $date = $this->bookingDate();

        $race = $this->race(2, function (int $attempt) use ($venue, $players, $date, $first, $second): string {
            $selections = $attempt === 1
                ? [$this->selection($first, $date), $this->selection($second, $date)]
                : [$this->selection($second, $date), $this->selection($first, $date)];

            try {
                app(CreateReservationGroup::class)->handle($venue, $players[$attempt - 1], $selections, 'Grouped player '.$attempt, null, 'manual');

                return 'created';
            } catch (ValidationException) {
                return 'rejected';
            }
        });

        $this->assertRace($race, attempts: 2, created: 1, rejected: 1);
        $this->assertSame(1, ReservationGroup::query()->count());
        $this->assertSame(2, Booking::query()->count());
        $this->assertSame(1, Payment::query()->whereNotNull('reservation_group_id')->count());
        foreach ([$first, $second] as $court) {
            $this->assertNoActiveOverlaps($court);
        }
        $this->assertSame(2, Booking::query()->whereNotNull('reservation_group_id')->count());
    }

    public function test_pending_payment_blocks_until_expiry_and_late_payment_requires_review(): void
    {
        [$organization, $owner, , [$court]] = $this->inventory();
        $firstPlayer = User::factory()->create();
        $secondPlayer = User::factory()->create();
        $date = $this->bookingDate();
        $this->enableHostedCheckout();

        $hold = app(CreateBooking::class)->handle($organization->getKey(), $firstPlayer, $this->publicHoldData($court, $date, '18:00', '19:00'), $firstPlayer);
        $payment = $hold->payment()->firstOrFail();

        $blocked = $this->race(1, fn (): string => $this->attemptBooking($organization, $owner, $this->publicHoldData($court, $date, '18:00', '19:00'), $secondPlayer));
        $this->assertRace($blocked, attempts: 1, created: 0, rejected: 1);

        $hold->update(['expires_at' => now()->subMinute()]);
        $replacement = app(CreateBooking::class)->handle($organization->getKey(), $secondPlayer, $this->publicHoldData($court, $date, '18:00', '19:00'), $secondPlayer);

        $lateResult = app(ApplyVerifiedPaymentEvent::class)->handle('paymongo', new VerifiedPaymentEvent(
            eventId: 'late-'.$payment->reference,
            paymentReference: $payment->reference,
            providerReference: 'provider-'.$payment->reference,
            status: PaymentStatus::Paid,
            amount: $payment->amount,
            currency: $payment->currency,
        ));

        $this->assertSame('review', $lateResult);
        $this->assertTrue($payment->refresh()->requires_review);
        $this->assertSame(BookingStatus::Hold, $hold->refresh()->status);
        $this->assertSame(BookingStatus::Hold, $replacement->refresh()->status);
        $this->assertNoActiveOverlaps($court);
    }

    public function test_failed_payment_releases_the_hold_for_another_player(): void
    {
        [$organization, , , [$court]] = $this->inventory();
        $firstPlayer = User::factory()->create();
        $secondPlayer = User::factory()->create();
        $date = $this->bookingDate();
        $this->enableHostedCheckout();

        $hold = app(CreateBooking::class)->handle($organization->getKey(), $firstPlayer, $this->publicHoldData($court, $date, '18:00', '19:00'), $firstPlayer);
        $payment = $hold->payment()->firstOrFail();

        app(ApplyVerifiedPaymentEvent::class)->handle('paymongo', new VerifiedPaymentEvent(
            eventId: 'failed-'.$payment->reference,
            paymentReference: $payment->reference,
            providerReference: 'provider-'.$payment->reference,
            status: PaymentStatus::Failed,
            amount: $payment->amount,
            currency: $payment->currency,
        ));

        $replacement = app(CreateBooking::class)->handle($organization->getKey(), $secondPlayer, $this->publicHoldData($court, $date, '18:00', '19:00'), $secondPlayer);
        $this->assertSame(BookingStatus::Cancelled, $hold->refresh()->status);
        $this->assertSame(BookingStatus::Hold, $replacement->status);
        $this->assertNoActiveOverlaps($court);
    }

    public function test_cancelled_and_refunded_paid_booking_stays_released_for_a_new_booking(): void
    {
        [$organization, , , [$court]] = $this->inventory();
        $player = User::factory()->create();
        $replacementPlayer = User::factory()->create();
        $date = $this->bookingDate();
        $this->enableHostedCheckout();

        $booking = app(CreateBooking::class)->handle($organization->getKey(), $player, $this->publicHoldData($court, $date, '18:00', '19:00'), $player);
        $payment = $booking->payment()->firstOrFail();
        app(ApplyVerifiedPaymentEvent::class)->handle('paymongo', new VerifiedPaymentEvent(
            eventId: 'paid-before-cancel-'.$payment->reference,
            paymentReference: $payment->reference,
            providerReference: 'provider-'.$payment->reference,
            status: PaymentStatus::Paid,
            amount: $payment->amount,
            currency: $payment->currency,
        ));

        app(CancelBooking::class)->handle($booking->getKey(), $organization->getKey(), $player, 'Concurrency lifecycle test', requireFuture: true);
        app(ApplyVerifiedPaymentEvent::class)->handle('paymongo', new VerifiedPaymentEvent(
            eventId: 'refund-after-cancel-'.$payment->reference,
            paymentReference: $payment->reference,
            providerReference: 'provider-'.$payment->reference,
            status: PaymentStatus::Refunded,
            amount: $payment->amount,
            currency: $payment->currency,
        ));

        $replacement = app(CreateBooking::class)->handle($organization->getKey(), $replacementPlayer, $this->publicHoldData($court, $date, '18:00', '19:00'), $replacementPlayer);
        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
        $this->assertSame(BookingStatus::Hold, $replacement->status);
        $this->assertNoActiveOverlaps($court);
    }

    public function test_forced_failure_after_resource_lock_rolls_back_and_releases_the_lock(): void
    {
        [$organization, $owner, , [$court]] = $this->inventory();
        $date = $this->bookingDate();
        $marker = sys_get_temp_dir().'/finacourt-booking-failure-'.uniqid('', true);
        DB::disconnect();
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);

        if ($pid === 0) {
            try {
                DB::purge();
                app()->forgetInstance(CreateBooking::class);
                app()->instance(CreatePaymentAttempt::class, new FailingPaymentAttempt(app(PaymentProviderRegistry::class), $marker));
                app(CreateBooking::class)->handle($organization->getKey(), $owner, $this->manualData($court, $date, '18:00', '19:00', BookingSource::Manual, createPayment: true));
                posix_kill(posix_getpid(), SIGKILL);
            } catch (RuntimeException $exception) {
                file_put_contents($marker.'.result', $exception->getMessage());
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        $this->waitForFile($marker);
        DB::purge();
        $replacement = app(CreateBooking::class)->handle($organization->getKey(), $owner, $this->manualData($court, $date, '18:00', '19:00'));
        pcntl_waitpid($pid, $status);

        $this->assertTrue(pcntl_wifsignaled($status));
        $this->assertSame(SIGKILL, pcntl_wtermsig($status));
        $this->assertSame(FailingPaymentAttempt::MESSAGE, file_get_contents($marker.'.result'));
        $this->assertSame(1, Booking::query()->count());
        $this->assertSame($replacement->getKey(), Booking::query()->sole()->getKey());
        $this->assertSame(0, Payment::query()->count());
        $this->assertNoActiveOverlaps($court);
        @unlink($marker);
        @unlink($marker.'.result');
    }

    public function test_double_click_from_one_player_does_not_create_duplicate_payment_or_hold(): void
    {
        [$organization, , , [$court]] = $this->inventory();
        $player = User::factory()->create();
        $date = $this->bookingDate();
        $this->enableHostedCheckout();

        $race = $this->race(2, fn (): string => $this->attemptBooking($organization, $player, $this->publicHoldData($court, $date, '18:00', '19:00'), $player));

        $this->assertRace($race, attempts: 2, created: 1, rejected: 1);
        $this->assertSame(1, Booking::query()->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertNoActiveOverlaps($court);
    }

    public function test_simultaneous_duplicate_paid_webhooks_confirm_once_and_record_one_provider_event(): void
    {
        [$organization, , , [$court]] = $this->inventory();
        $player = User::factory()->create();
        $date = $this->bookingDate();
        $this->enableHostedCheckout();
        $booking = app(CreateBooking::class)->handle($organization->getKey(), $player, $this->publicHoldData($court, $date, '18:00', '19:00'), $player);
        $payment = $booking->payment()->firstOrFail();

        $race = ConcurrentDatabaseHarness::run(2, function () use ($payment): string {
            $result = app(ApplyVerifiedPaymentEvent::class)->handle('paymongo', new VerifiedPaymentEvent(
                eventId: 'same-webhook-'.$payment->reference,
                paymentReference: $payment->reference,
                providerReference: 'provider-'.$payment->reference,
                status: PaymentStatus::Paid,
                amount: $payment->amount,
                currency: $payment->currency,
            ));

            return $result === 'processed' ? 'created' : 'rejected';
        });

        $this->assertRace($race, attempts: 2, created: 1, rejected: 1);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertSame(BookingStatus::Confirmed, $booking->refresh()->status);
        $this->assertSame(1, DB::table('payment_transitions')->where('external_event_id', 'paymongo:same-webhook-'.$payment->reference)->count());
        $this->assertNoActiveOverlaps($court);
    }

    public function test_concurrent_distinct_paid_events_for_one_payment_do_not_repeat_confirmation(): void
    {
        [$organization, , , [$court]] = $this->inventory();
        $player = User::factory()->create();
        $date = $this->bookingDate();
        $this->enableHostedCheckout();
        $booking = app(CreateBooking::class)->handle($organization->getKey(), $player, $this->publicHoldData($court, $date, '19:00', '20:00'), $player);
        $payment = $booking->payment()->firstOrFail();
        $eventIds = [
            'distinct-webhook-a-'.$payment->reference,
            'distinct-webhook-b-'.$payment->reference,
        ];

        $race = ConcurrentDatabaseHarness::run(2, function (int $attempt) use ($payment, $eventIds): string {
            $result = app(ApplyVerifiedPaymentEvent::class)->handle('paymongo', new VerifiedPaymentEvent(
                eventId: $eventIds[$attempt - 1],
                paymentReference: $payment->reference,
                providerReference: 'provider-'.$payment->reference,
                status: PaymentStatus::Paid,
                amount: $payment->amount,
                currency: $payment->currency,
            ));

            return $result === 'processed' ? 'created' : 'rejected';
        });

        $this->assertRace($race, attempts: 2, created: 1, rejected: 1);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertSame(BookingStatus::Confirmed, $booking->refresh()->status);
        $this->assertSame(2, DB::table('payment_transitions')
            ->whereIn('external_event_id', array_map(fn (string $eventId): string => 'paymongo:'.$eventId, $eventIds))
            ->count());
        $this->assertNoActiveOverlaps($court);
    }

    public function test_ten_simultaneous_duplicate_paid_webhooks_confirm_once_without_worker_errors(): void
    {
        [$organization, , , [$court]] = $this->inventory();
        $player = User::factory()->create();
        $date = $this->bookingDate();
        $this->enableHostedCheckout();
        $booking = app(CreateBooking::class)->handle($organization->getKey(), $player, $this->publicHoldData($court, $date, '19:00', '20:00'), $player);
        $payment = $booking->payment()->firstOrFail();
        $eventId = 'ten-identical-webhooks-'.$payment->reference;

        $race = ConcurrentDatabaseHarness::run(10, function () use ($payment, $eventId): string {
            $result = app(ApplyVerifiedPaymentEvent::class)->handle('paymongo', new VerifiedPaymentEvent(
                eventId: $eventId,
                paymentReference: $payment->reference,
                providerReference: 'provider-'.$payment->reference,
                status: PaymentStatus::Paid,
                amount: $payment->amount,
                currency: $payment->currency,
            ));

            return $result === 'processed' ? 'created' : 'rejected';
        });

        $this->assertRace($race, attempts: 10, created: 1, rejected: 9);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertSame(BookingStatus::Confirmed, $booking->refresh()->status);
        $this->assertSame(1, DB::table('payment_transitions')->where('external_event_id', 'paymongo:'.$eventId)->count());
        $this->assertNoActiveOverlaps($court);
    }

    public function test_simultaneous_duplicate_paid_webhooks_confirm_a_multi_court_group_once(): void
    {
        [, , $venue, [$first, $second]] = $this->inventory(courts: 2);
        $player = User::factory()->create();
        $date = $this->bookingDate();
        $this->enableHostedCheckout();
        $group = app(CreateReservationGroup::class)->handle(
            $venue,
            $player,
            [$this->selection($first, $date), $this->selection($second, $date)],
            'Grouped webhook player',
            null,
            'paymongo',
        );
        $payment = $group->payments()->sole();
        $eventId = 'grouped-identical-webhook-'.$payment->reference;

        $race = ConcurrentDatabaseHarness::run(2, function () use ($payment, $eventId): string {
            $result = app(ApplyVerifiedPaymentEvent::class)->handle('paymongo', new VerifiedPaymentEvent(
                eventId: $eventId,
                paymentReference: $payment->reference,
                providerReference: 'provider-'.$payment->reference,
                status: PaymentStatus::Paid,
                amount: $payment->amount,
                currency: $payment->currency,
            ));

            return $result === 'processed' ? 'created' : 'rejected';
        });

        $this->assertRace($race, attempts: 2, created: 1, rejected: 1);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertSame(BookingStatus::Confirmed->value, $group->refresh()->status);
        $this->assertSame(2, Booking::query()
            ->where('reservation_group_id', $group->getKey())
            ->where('status', BookingStatus::Confirmed->value)
            ->count());
        $this->assertSame(1, DB::table('payment_transitions')->where('external_event_id', 'paymongo:'.$eventId)->count());
        $this->assertNoActiveOverlaps($first);
        $this->assertNoActiveOverlaps($second);
    }

    /** @return array{Organization, User, Venue, array<int, CourtResource>} */
    private function inventory(int $courts = 1): array
    {
        $owner = User::factory()->create();
        $organization = Organization::factory()->create(['timezone' => 'Asia/Manila']);
        Membership::factory()->owner()->for($owner)->for($organization)->create();
        $venue = Venue::factory()->for($organization)->published()->create();
        $sport = Sport::factory()->create(['is_active' => true]);
        $venue->sports()->attach($sport);
        $resources = [];

        foreach (range(1, $courts) as $number) {
            $resources[] = CourtResource::factory()->for($venue)->for($sport)->create([
                'name' => 'Concurrency Court '.$number,
                'booking_increment_minutes' => 30,
                'base_hourly_rate' => '650.00',
                'is_active' => true,
            ]);
        }

        foreach (range(0, 6) as $day) {
            OperatingHour::factory()->for($venue)->create([
                'day_of_week' => $day,
                'is_closed' => false,
                'opens_at' => '06:00',
                'closes_at' => '23:00',
            ]);
        }

        return [$organization, $owner, $venue, $resources];
    }

    /** @return array<string, mixed> */
    private function manualData(CourtResource $court, string $date, string $start, string $end, BookingSource $source = BookingSource::Manual, bool $createPayment = false): array
    {
        return [
            'resource_id' => $court->getKey(),
            'booking_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'status' => BookingStatus::Confirmed->value,
            'source' => $source->value,
            'customer_name' => 'Concurrent manual customer',
            'customer_email' => null,
            'customer_phone' => null,
            'notes' => null,
            'create_payment' => $createPayment,
            'payment_provider' => $createPayment ? 'manual' : null,
        ];
    }

    /** @return array<string, mixed> */
    private function publicHoldData(CourtResource $court, string $date, string $start, string $end): array
    {
        return [
            'resource_id' => $court->getKey(),
            'booking_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'status' => BookingStatus::Hold->value,
            'source' => BookingSource::Marketplace->value,
            'hold_minutes' => 15,
            'customer_name' => 'Concurrent player',
            'customer_email' => 'player@example.test',
            'customer_phone' => null,
            'notes' => null,
            'create_payment' => true,
            'payment_provider' => 'paymongo',
        ];
    }

    /** @return array{resource_id:int,booking_date:string,start_time:string,end_time:string,campaign:null} */
    private function selection(CourtResource $court, string $date): array
    {
        return ['resource_id' => $court->getKey(), 'booking_date' => $date, 'start_time' => '18:00', 'end_time' => '19:00', 'campaign' => null];
    }

    /** @return array{results: array<int, array<string, mixed>>, metrics: array<string, int|float>} */
    private function race(int $attempts, \Closure $callback, ?int $maximumWorkers = null): array
    {
        return ConcurrentDatabaseHarness::run($attempts, $callback, $maximumWorkers);
    }

    /** @param array{results: array<int, array<string, mixed>>, metrics: array<string, int|float>} $race */
    private function assertRace(array $race, int $attempts, int $created, int $rejected): void
    {
        ConcurrentDatabaseHarness::recordMetrics($this->name(), $race['metrics']);
        $errors = collect($race['results'])->where('outcome', 'error')->values();
        $this->assertCount(0, $errors, $errors->pluck('error')->implode("\n"));
        $this->assertSame($attempts, $race['metrics']['attempts']);
        $this->assertSame($created, $race['metrics']['created']);
        $this->assertSame($rejected, $race['metrics']['rejected']);
    }

    private function assertNoActiveOverlaps(CourtResource $court): void
    {
        $active = Booking::query()->where('resource_id', $court->getKey())
            ->where(fn ($query) => $query->where('status', BookingStatus::Confirmed->value)
                ->orWhere(fn ($holds) => $holds->where('status', BookingStatus::Hold->value)->where('expires_at', '>', now())))
            ->orderBy('start_at')->get();

        foreach ($active as $index => $booking) {
            foreach ($active->slice($index + 1) as $other) {
                $this->assertFalse($booking->start_at->lt($other->end_at) && $booking->end_at->gt($other->start_at), "Active bookings {$booking->reference} and {$other->reference} overlap on court {$court->getKey()}.");
            }
        }
    }

    private function attemptBooking(Organization $organization, User $creator, array $data, ?User $player = null): string
    {
        try {
            app(CreateBooking::class)->handle($organization->getKey(), $creator, $data, $player);

            return 'created';
        } catch (ValidationException) {
            return 'rejected';
        }
    }

    private function bookingDate(): string { return now('Asia/Manila')->addDays(7)->toDateString(); }

    private function enableHostedCheckout(): void
    {
        $provider = new ConcurrencyHostedPaymentProvider;
        app(PaymentProviderRegistry::class)->register($provider);
        config()->set('payments.default', $provider->key());
        config()->set('payments.online_provider', $provider->key());
    }

    private function waitForFile(string $path): void
    {
        $deadline = hrtime(true) + 10_000_000_000;
        while (! is_file($path)) {
            if (hrtime(true) >= $deadline) {
                $this->fail('Timed out waiting for the forced-failure worker to acquire its booking lock.');
            }
            usleep(1_000);
        }
    }
}

final class ConcurrencyHostedPaymentProvider implements PaymentProvider
{
    public function key(): string { return 'paymongo'; }
    public function mode(): PaymentMode { return PaymentMode::HostedCheckout; }
    public function supportsHostedCheckout(): bool { return true; }
    public function createHostedCheckout(Payment $payment): HostedCheckout
    {
        return new HostedCheckout('https://payments.example.test/'.$payment->reference, 'provider-'.$payment->reference);
    }
}

final class FailingPaymentAttempt extends CreatePaymentAttempt
{
    public const MESSAGE = 'Forced post-lock payment initialization failure.';

    public function __construct(PaymentProviderRegistry $providers, private readonly string $marker)
    {
        parent::__construct($providers);
    }

    public function handle(Booking $booking, ?User $creator = null, ?string $providerKey = null): Payment
    {
        file_put_contents($this->marker, 'payment initialisation reached');
        usleep(300_000);

        throw new RuntimeException(self::MESSAGE);
    }
}
