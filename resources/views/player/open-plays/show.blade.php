@extends('layouts.marketplace')

@section('content')
    @php
        $start = $session->starts_at->setTimezone($session->timezone);
        $end = $session->ends_at->setTimezone($session->timezone);
        $payment = $participant->payment;
        $isPayAtVenue = $payment?->mode === \App\Enums\PaymentMode::PayAtVenue;
        $paymentRecorded = $participant->payment_status === \App\Enums\PaymentStatus::Paid;
        $hasPaymentReview = $participant->payments->contains(fn ($payment) => $payment->requires_review);
        $courts = $session->resources->isNotEmpty() ? $session->resources : collect([$session->resource])->filter();
        $seats = collect([$participant])->merge($participant->guestSeats)->sortBy('seat_number')->values();
    @endphp

    <section class="bg-court-950 text-white">
        <div class="page-shell py-12">
            <a href="{{ route('player.open-plays.index') }}" class="text-sm font-semibold text-court-200">← My Open Plays</a>

            <div class="mt-7 flex flex-wrap gap-2">
                <span class="rounded-full bg-court-200 px-3 py-1 text-xs font-semibold text-court-950">{{ $participant->status->label() }}</span>
                <span class="rounded-full bg-white/10 px-3 py-1 text-xs">{{ $participant->payment_status->label() }}</span>
            </div>

            <h1 class="mt-5 text-4xl font-semibold">{{ $session->title }}</h1>
            <p class="mt-3 text-court-100">{{ $session->venue->name }} · {{ $courts->pluck('name')->join(', ') }}</p>
            <p class="mt-2 text-court-200">{{ $start->format('D, M j, Y') }} · {{ $start->format('g:i A') }}–{{ $end->format('g:i A') }}</p>
        </div>
    </section>

    <section class="page-shell py-9">
        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <div class="space-y-6">
                <div class="app-card p-7">
                    <p class="eyebrow">Your spot</p>

                    @if ($hasPaymentReview)
                        <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm leading-6 text-amber-900">
                            FinACourt received a payment that could not confirm this spot automatically. It is under review and has not been marked refunded.
                        </div>
                    @endif

                    @if ($participant->status->value === 'pending_payment' && $participant->hasActiveHold())
                        <h2 class="mt-3 text-2xl font-semibold">Finish checkout before the hold expires</h2>
                        <p class="mt-3 text-slate-600">Held until {{ $participant->slot_hold_expires_at->setTimezone($session->timezone)->format('M j, g:i A') }}. Returning from checkout does not confirm your spot; FinACourt waits for the verified provider notification.</p>
                        <form method="post" action="{{ route('player.open-plays.checkout', $session->reference) }}" class="mt-6">
                            @csrf
                            <button class="rounded-xl bg-court-700 px-5 py-3 font-semibold text-white">Continue secure checkout</button>
                        </form>
                    @elseif (in_array($participant->status->value, ['confirmed', 'checked_in', 'no_show']))
                        @if ($isPayAtVenue && ! $paymentRecorded)
                            <h2 class="mt-3 text-2xl font-semibold">Your spot is reserved</h2>
                            <p class="mt-3 text-slate-600">Pay ₱{{ number_format((float) $participant->amount, 2) }} at {{ $session->venue->name }}. The venue will record your payment after receiving it.</p>
                            <p
                                data-open-play-venue-payment-watch
                                data-payment-status="{{ $participant->payment_status->value }}"
                                data-status-url="{{ route('player.open-plays.show', $session->reference) }}"
                                class="mt-4 text-xs leading-5 text-slate-500"
                                role="status"
                            >
                                This page checks for the venue’s payment update while you keep it open.
                            </p>
                        @elseif ($isPayAtVenue)
                            <h2 class="mt-3 text-2xl font-semibold">Payment recorded ✓</h2>
                            <p class="mt-3 text-slate-600">{{ $session->venue->name }} recorded your venue payment. Your place in this Open Play is confirmed.</p>
                        @else
                            <h2 class="mt-3 text-2xl font-semibold">You’re in! 🎉</h2>
                            <p class="mt-3 text-slate-600">Your online payment was verified and your place in this Open Play is confirmed.</p>
                        @endif
                    @elseif ($participant->status->value === 'cancelled')
                        <h2 class="mt-3 text-2xl font-semibold">This spot was cancelled</h2>
                        <p class="mt-3 text-slate-600">
                            @if ($participant->payment_status->value === 'refunded')
                                Your external refund has been recorded.
                            @elseif ($participant->refund_eligible)
                                Your payment is eligible and awaiting a real external refund review.
                            @else
                                The cancellation occurred after the cutoff, so no refund is due.
                            @endif
                        </p>
                    @else
                        <h2 class="mt-3 text-2xl font-semibold">This checkout hold expired</h2>
                        <p class="mt-3 text-slate-600">{{ $participant->payment_status->value === 'paid' ? 'The payment arrived after the spot hold ended, so it did not confirm a place. FinACourt is reviewing the payment.' : 'The spot was released. You may return to the public page and try again if capacity remains.' }}</p>
                    @endif
                </div>

                @if ($participant->group_size > 1)
                    <div class="app-card p-7">
                        <p class="eyebrow">Your group</p>
                        <h2 class="mt-2 text-xl font-semibold">{{ $participant->group_size }} spots in one checkout</h2>
                        <p class="mt-2 text-sm leading-6 text-slate-600">You manage the whole group. Named guests do not need FinACourt accounts; only your purchaser seat can earn loyalty.</p>
                        <div class="mt-5 divide-y divide-slate-100 rounded-xl border border-slate-200">
                            @foreach ($seats as $seat)
                                <div class="flex items-center justify-between gap-4 px-4 py-3 text-sm">
                                    <div><span class="font-semibold">{{ $seat->is_purchaser ? 'You' : $seat->guest_name }}</span><span class="ml-2 text-slate-500">Seat {{ $seat->seat_number }}</span></div>
                                    <span class="rounded-full bg-slate-100 px-2 py-1 text-xs font-semibold">{{ $seat->status->label() }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if ($session->loyalty_eligible)
                    <div class="open-play-loyalty-panel rounded-3xl border border-violet-200 bg-violet-50 p-6">
                        <p class="eyebrow text-violet-700">Open Play loyalty</p>
                        <h2 class="mt-2 text-xl font-semibold">Separate stamps for group sessions</h2>
                        <p class="mt-3 text-sm leading-6 text-slate-700">{{ $loyaltyBalance['stamps'] }} stamps earned · {{ $loyaltyBalance['rewards_available'] }} rewards ready. A stamp is awarded only after this online-paid session ends, you are checked in, and the owner completes the session. One stamp per venue-local day.</p>
                    </div>
                @endif

                @if ($liveState['started'] && ! $liveState['ended'] && in_array($participant->status->value, ['confirmed', 'checked_in']))
                    <div class="app-card p-6" data-open-play-live-status data-status-url="{{ route('player.open-plays.live-state', $session->reference) }}">
                        <p class="eyebrow">Live Open Play</p>
                        <h2 class="mt-2 text-xl font-semibold">{{ ($liveState['you']['status'] ?? null) === 'playing' ? 'You are on court' : (($liveState['you']['status'] ?? null) === 'queued' ? 'You are in the queue' : 'Check in with staff') }}</h2>
                        <p class="mt-3 text-sm text-slate-600" data-open-play-live-copy>
                            @if (($liveState['you']['status'] ?? null) === 'queued')
                                You are #{{ $liveState['you']['position'] }} in the queue. {{ $liveState['queue_count'] }} player{{ $liveState['queue_count'] === 1 ? '' : 's' }} waiting.
                            @elseif (($liveState['you']['status'] ?? null) === 'playing')
                                A staff member has assigned you to a court. Have a great game!
                            @else
                                Check in with staff when you arrive to join the live rotation.
                            @endif
                        </p>
                        <p class="mt-2 text-xs text-slate-400">This private status refreshes automatically; other players’ names are not shown.</p>
                    </div>
                @endif
            </div>

            <aside class="space-y-5">
                <div class="app-card p-6">
                    <h2 class="font-semibold">{{ $isPayAtVenue ? 'Payment at venue' : 'Payment snapshot' }}</h2>
                    <dl class="mt-4 space-y-3 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Session</dt>
                            <dd>₱{{ number_format((float) $participant->amount, 2) }}</dd>
                        </div>

                        @if ($isPayAtVenue)
                            <div class="rounded-xl bg-court-50 px-3 py-2 text-xs leading-5 text-court-800">No FinACourt service fee applies when you pay the venue directly.</div>
                            <div class="flex justify-between border-t pt-3 font-semibold">
                                <dt>{{ $paymentRecorded ? 'Paid at venue' : 'Pay at venue' }}</dt>
                                <dd>₱{{ number_format((float) $participant->amount, 2) }}</dd>
                            </div>
                        @else
                            <div class="flex justify-between">
                                <dt class="text-slate-500">Service fee</dt>
                                <dd>₱{{ number_format((float) $participant->service_fee, 2) }}</dd>
                            </div>
                            <div class="flex justify-between border-t pt-3 font-semibold">
                                <dt>Total</dt>
                                <dd>₱{{ number_format((float) $participant->total_paid, 2) }}</dd>
                            </div>
                        @endif
                    </dl>
                </div>

                @if (in_array($participant->status->value, ['pending_payment', 'confirmed']) && $session->starts_at->isFuture())
                    <form method="post" action="{{ route('player.open-plays.cancel', $session->reference) }}" class="app-card p-6">
                        @csrf
                        @method('PATCH')
                        <h2 class="font-semibold">Need to cancel?</h2>
                        <p class="mt-2 text-xs leading-5 text-slate-500">Refund eligibility ends {{ $session->cancellation_cutoff_at->setTimezone($session->timezone)->format('M j, g:i A') }}.</p>
                        <input name="reason" maxlength="500" placeholder="Reason (optional)" class="mt-4 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm">
                        @if($participant->group_size > 1 && $participant->status->value === 'confirmed')
                            <label class="mt-3 block text-xs font-semibold text-slate-600">Seat to cancel<select name="seat" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-2 text-sm">@foreach($seats->whereIn('status', [\App\Enums\OpenPlayParticipantStatus::Confirmed, \App\Enums\OpenPlayParticipantStatus::PendingPayment]) as $seat)<option value="{{ $seat->id }}">{{ $seat->is_purchaser ? 'Your seat' : $seat->guest_name }}</option>@endforeach</select></label>
                        @endif
                        <button class="mt-3 w-full rounded-xl border border-red-200 px-3 py-2.5 text-sm font-semibold text-red-700">{{ $participant->group_size > 1 && $participant->status->value === 'pending_payment' ? 'Cancel group checkout' : 'Cancel selected spot' }}</button>
                    </form>
                @endif
            </aside>
        </div>
    </section>
@endsection

@push('scripts')
<script>
document.querySelectorAll('[data-open-play-live-status]').forEach((element) => {
    const copy = element.querySelector('[data-open-play-live-copy]');
    window.setInterval(async () => {
        try {
            const response = await fetch(element.dataset.statusUrl, {headers: {'Accept': 'application/json'}});
            if (!response.ok) return;
            const state = await response.json();
            if (!state.started || state.ended || !state.you) return;
            copy.textContent = state.you.status === 'queued'
                ? `You are #${state.you.position} in the queue. ${state.queue_count} player${state.queue_count === 1 ? '' : 's'} waiting.`
                : state.you.status === 'playing' ? 'A staff member has assigned you to a court. Have a great game!' : 'Check in with staff when you arrive to join the live rotation.';
        } catch (_) {}
    }, 15000);
});
</script>
@endpush
