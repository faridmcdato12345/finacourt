<?php

namespace App\Http\Controllers\Player;

use App\Enums\OpenPlayParticipantStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentMode;
use App\Http\Controllers\Controller;
use App\Models\OpenPlay;
use App\OpenPlays\CancelOpenPlayParticipation;
use App\OpenPlays\JoinOpenPlay;
use App\OpenPlays\OpenPlayLoyalty;
use App\OpenPlays\RunOpenPlaySession;
use App\Payments\ApplyVerifiedPaymentEvent;
use App\Payments\Contracts\ReconcilesHostedCheckout;
use App\Payments\PaymentProviderRegistry;
use App\Payments\StartHostedCheckout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OpenPlayController extends Controller
{
    public function index(Request $request, OpenPlayLoyalty $loyalty): View
    {
        $participations = $request->user()->openPlayParticipations()
            ->whereNull('group_root_participant_id')
            ->with(['openPlay.venue:id,name,slug,city,province', 'openPlay.resource:id,name', 'openPlay.resources:id,name', 'openPlay.sport:id,name', 'payment'])
            ->where(function ($query): void {
                $query->whereNot('status', OpenPlayParticipantStatus::Expired)
                    ->orWhereHas('payments', fn ($query) => $query->where('requires_review', true));
            })
            ->latest('id')
            ->paginate(20);

        $playedParticipations = $participations->getCollection()
            ->filter(fn ($participant) => $participant->status === OpenPlayParticipantStatus::CheckedIn)
            ->values();
        $activityParticipations = $participations->getCollection()
            ->reject(fn ($participant) => $participant->status === OpenPlayParticipantStatus::CheckedIn)
            ->values();
        $awardedParticipantIds = $playedParticipations->isEmpty()
            ? []
            : DB::table('open_play_loyalty_stamps')
                ->whereIn('open_play_participant_id', $playedParticipations->modelKeys())
                ->whereNull('reversed_at')
                ->pluck('open_play_participant_id')
                ->map(fn ($id) => (int) $id)
                ->all();

        // Only display venues where the player has joined an Open Play that
        // explicitly promised Open Play loyalty. This keeps court-booking
        // loyalty separate and avoids showing a reward card for unrelated
        // venues.
        $loyaltyVenues = $request->user()->openPlayParticipations()
            ->whereNull('group_root_participant_id')
            ->whereHas('openPlay', fn ($query) => $query->where('loyalty_eligible', true))
            ->with('openPlay.venue:id,name,slug')
            ->get()
            ->map(fn ($participant) => $participant->openPlay?->venue)
            ->filter()
            ->unique('id')
            ->values();
        $loyaltyCards = $loyaltyVenues->map(fn ($venue) => [
            'venue' => $venue,
            'balance' => $loyalty->balance($venue, $request->user()->getKey()),
        ]);

        return view('player.open-plays.index', [
            'participations' => $participations,
            'activityParticipations' => $activityParticipations,
            'playedParticipations' => $playedParticipations,
            'awardedParticipantIds' => $awardedParticipantIds,
            'loyaltyCards' => $loyaltyCards,
            'seo' => [
                'title' => 'My Open Plays',
                'description' => 'Your upcoming and past Open Play sessions.',
                'canonical' => route('player.open-plays.index'),
                'robots' => 'noindex,nofollow',
                'type' => 'website',
            ],
            'structuredData' => [],
        ]);
    }

    public function show(Request $request, string $reference, OpenPlayLoyalty $loyalty): View
    {
        $participant = $request->user()->openPlayParticipations()
            ->whereNull('group_root_participant_id')
            ->whereHas('openPlay', fn ($query) => $query->where('reference', $reference))
            ->with(['openPlay.venue:id,name,slug,city,province', 'openPlay.resource:id,name', 'openPlay.resources:id,name', 'openPlay.sport:id,name', 'payment', 'payments', 'guestSeats'])
            ->firstOrFail();

        return view('player.open-plays.show', [
            'participant' => $participant,
            'session' => $participant->openPlay,
            'loyaltyBalance' => $participant->openPlay->loyalty_eligible
                ? $loyalty->balance($participant->openPlay->venue, $request->user()->getKey())
                : null,
            'liveState' => app(RunOpenPlaySession::class)->state($participant->openPlay, $participant),
            'seo' => [
                'title' => $participant->openPlay->title,
                'description' => 'Your private Open Play participation details.',
                'canonical' => route('player.open-plays.show', $reference),
                'robots' => 'noindex,nofollow',
                'type' => 'website',
            ],
            'structuredData' => [],
        ]);
    }

    public function join(Request $request, string $reference, JoinOpenPlay $join, StartHostedCheckout $checkout): RedirectResponse
    {
        // Browser UI always sends an explicit choice. Treat an absent value as
        // online so an old bookmarked form cannot accidentally turn into a
        // pay-at-venue reservation.
        $request->validate([
            'payment_option' => ['nullable', 'in:online,pay_at_venue'],
            'seat_count' => ['nullable', 'integer', 'min:1', 'max:4'],
            'guest_names' => ['nullable', 'array', 'max:3'],
            'guest_names.*' => ['nullable', 'string', 'max:120'],
        ]);
        $session = OpenPlay::query()->where('reference', $reference)->firstOrFail();
        $result = $join->handle($session, $request->user(), $request);

        if ($result['payment']->mode === PaymentMode::PayAtVenue) {
            return redirect()->route('player.open-plays.show', $session->reference)
                ->with('status', 'Your Open Play spot is reserved. Please pay the venue; it will confirm your payment in FinACourt.');
        }

        $hosted = $checkout->handleOpenPlay($session->reference, $request->user());

        return redirect()->away($hosted->url);
    }

    public function checkout(
        Request $request,
        string $reference,
        StartHostedCheckout $checkout,
        PaymentProviderRegistry $providers,
        ApplyVerifiedPaymentEvent $applyEvent,
    ): RedirectResponse
    {
        $participant = $this->playerParticipant($request, $reference);
        $result = $this->reconcilePendingPayment($participant, $providers, $applyEvent);
        $participant->refresh();

        if ($participant->payment?->status === PaymentStatus::Paid) {
            return redirect()->route('player.open-plays.show', $reference)
                ->with('status', $result === 'review'
                    ? 'Payment was found, but your Open Play spot needs review before it can be confirmed.'
                    : 'Payment verified. Your Open Play spot is confirmed.');
        }

        $hosted = $checkout->handleOpenPlay($reference, $request->user());

        return redirect()->away($hosted->url);
    }

    public function paymentReturn(
        Request $request,
        string $reference,
        PaymentProviderRegistry $providers,
        ApplyVerifiedPaymentEvent $applyEvent,
    ): RedirectResponse
    {
        $participant = $this->playerParticipant($request, $reference);
        $result = $this->reconcilePendingPayment($participant, $providers, $applyEvent);
        $participant->refresh();

        $message = match (true) {
            $participant->payment?->requires_review === true, $result === 'review' => 'Payment was found, but your Open Play spot needs review before it can be confirmed.',
            $participant->payment?->status === PaymentStatus::Paid
                && in_array($participant->status, [OpenPlayParticipantStatus::Confirmed, OpenPlayParticipantStatus::CheckedIn, OpenPlayParticipantStatus::NoShow], true) => 'Payment verified. Your Open Play spot is confirmed.',
            default => 'Payment is still pending. If you already paid, wait a moment and check the payment status again.',
        };

        return redirect()->route('player.open-plays.show', $reference)
            ->with('status', $message);
    }

    public function cancel(Request $request, string $reference, CancelOpenPlayParticipation $cancel): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'seat' => ['nullable', 'integer', 'min:1'],
        ]);
        $session = OpenPlay::query()->where('reference', $reference)->firstOrFail();
        $participant = $cancel->handle(
            $session,
            $request->user(),
            $validated['reason'] ?? null,
            isset($validated['seat']) ? (int) $validated['seat'] : null,
        );

        $message = $participant->refund_eligible
            ? 'Your spot was cancelled. The payment is awaiting a real external refund; FinACourt has not marked it refunded yet.'
            : ($participant->payment_status === PaymentStatus::Cancelled
                ? 'Your unpaid checkout hold was cancelled and the spot was released.'
                : 'Your Open Play spot was cancelled. The cancellation cutoff has passed, so no refund is due.');

        return back()->with('status', $message);
    }

    public function liveState(Request $request, string $reference, RunOpenPlaySession $live): \Illuminate\Http\JsonResponse
    {
        $participant = $this->playerParticipant($request, $reference);
        abort_unless(in_array($participant->status, [OpenPlayParticipantStatus::Confirmed, OpenPlayParticipantStatus::CheckedIn], true), 403);

        return response()->json($live->state($participant->openPlay, $participant));
    }

    private function playerParticipant(Request $request, string $reference): \App\Models\OpenPlayParticipant
    {
        return $request->user()->openPlayParticipations()
            ->whereNull('group_root_participant_id')
            ->whereHas('openPlay', fn ($query) => $query->where('reference', $reference))
            ->with('payment')
            ->firstOrFail();
    }

    private function reconcilePendingPayment(
        \App\Models\OpenPlayParticipant $participant,
        PaymentProviderRegistry $providers,
        ApplyVerifiedPaymentEvent $applyEvent,
    ): ?string {
        $payment = $participant->payment;

        if ($payment?->status !== PaymentStatus::Pending || $payment->provider_reference === null) {
            return null;
        }

        $provider = $providers->find($payment->provider);
        if (! $provider instanceof ReconcilesHostedCheckout) {
            return null;
        }

        try {
            $event = $provider->retrieveHostedCheckoutPayment($payment);

            return $event === null
                ? null
                : $applyEvent->handle($provider->key(), $event, source: 'checkout_reconciliation');
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
