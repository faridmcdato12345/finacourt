<?php

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Payments\ApplyVerifiedPaymentEvent;
use App\Payments\VerifiedPaymentEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Internal browser-regression bridge for the disposable test database.
 *
 * This command intentionally has no HTTP surface and refuses every non-test
 * environment. It lets Playwright exercise the trusted payment-event path
 * without provider credentials or a real provider request.
 */
class ApplyTestingPaymentEvent extends Command
{
    protected $signature = 'testing:apply-payment-event
        {booking : FinACourt booking reference from the disposable test database}
        {event : Synthetic provider event ID}
        {--status=paid : Target payment status: paid, failed, cancelled, or refunded}';

    protected $description = 'Apply a synthetic verified payment event in the isolated test database only';

    public function handle(ApplyVerifiedPaymentEvent $events): int
    {
        $this->assertSafeEnvironment();

        $status = PaymentStatus::tryFrom((string) $this->option('status'));
        if (! in_array($status, [PaymentStatus::Paid, PaymentStatus::Failed, PaymentStatus::Cancelled, PaymentStatus::Refunded], true)) {
            $this->error('Only paid, failed, cancelled, or refunded payment events are supported.');

            return self::INVALID;
        }

        $booking = Booking::query()
            ->where('reference', (string) $this->argument('booking'))
            ->with('payment')
            ->firstOrFail();
        $payment = $booking->payment;

        if ($payment === null) {
            throw new RuntimeException('The selected booking has no payment attempt.');
        }

        $result = $events->handle($payment->provider, new VerifiedPaymentEvent(
            eventId: (string) $this->argument('event'),
            paymentReference: $payment->reference,
            providerReference: $payment->provider_reference ?? 'e2e-provider-'.$payment->reference,
            providerPaymentReference: $payment->provider_payment_reference,
            status: $status,
            amount: $payment->amount,
            currency: $payment->currency,
            metadata: ['test_fixture' => 'browser-concurrency-regression'],
        ), source: 'testing_browser_fixture');

        $booking->refresh();
        $payment->refresh();

        $this->line('E2E_JSON='.json_encode([
            'result' => $result,
            'booking_reference' => $booking->reference,
            'booking_status' => $booking->effectiveStatus()->value,
            'payment_status' => $payment->status->value,
            'payment_requires_review' => (bool) $payment->requires_review,
            'transition_count' => $payment->transitions()->count(),
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function assertSafeEnvironment(): void
    {
        $database = DB::connection()->getDatabaseName();

        if (! app()->environment('testing') || $database !== 'court_marketplace_test') {
            throw new RuntimeException('testing:apply-payment-event is limited to the isolated court_marketplace_test database.');
        }
    }
}
