@extends('layouts.marketplace')

@section('content')
<section class="page-shell py-10">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="eyebrow">Your group sessions</p>
            <h1 class="mt-2 text-4xl font-semibold tracking-tight">My Open Plays</h1>
            <p class="mt-3 max-w-2xl text-slate-500">Track every group session you joined, the games you have played, and Open Play-only rewards at each venue.</p>
        </div>
        <a href="{{ route('marketplace.open-plays.index') }}" class="rounded-xl bg-court-700 px-5 py-3 text-center font-semibold text-white">Find Open Play</a>
    </div>

    @if($loyaltyCards->isNotEmpty())
        <section class="open-play-loyalty-panel mt-9 rounded-3xl border border-violet-200 bg-violet-50 p-5 sm:p-7">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <p class="eyebrow text-violet-700">Open Play loyalty</p>
                    <h2 class="mt-2 text-2xl font-semibold">Your group-play rewards</h2>
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-600">Stamps are awarded after an eligible online-paid session ends, you check in, and the organizer completes it. One stamp is possible per venue-local day.</p>
                </div>
                <span class="open-play-loyalty-chip w-fit rounded-full bg-white px-3 py-1.5 text-xs font-semibold text-violet-800 shadow-sm">Open Play only</span>
            </div>

            <div class="mt-5 grid gap-4 lg:grid-cols-2">
                @foreach($loyaltyCards as $card)
                    @php($balance = $card['balance'])
                    <article class="open-play-loyalty-card rounded-2xl border border-white bg-white p-5 shadow-sm">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <p class="text-sm font-semibold text-slate-900">{{ $card['venue']->name }}</p>
                                <p class="mt-1 text-sm text-slate-500">{{ $balance['stamps'] }} {{ \Illuminate\Support\Str::plural('stamp', $balance['stamps']) }} earned</p>
                            </div>
                            @if($balance['rewards_available'] > 0)
                                <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-900">{{ $balance['rewards_available'] }} reward{{ $balance['rewards_available'] === 1 ? '' : 's' }} ready</span>
                            @else
                                <span class="rounded-full bg-court-50 px-3 py-1 text-xs font-semibold text-court-800">{{ $balance['stamps_needed'] }} to go</span>
                            @endif
                        </div>
                        <div class="open-play-loyalty-reward mt-4 rounded-xl bg-violet-50 px-4 py-3">
                            <p class="text-xs font-semibold uppercase tracking-wide text-violet-700">Next Open Play reward</p>
                            <p class="mt-1 text-lg font-semibold text-slate-900">{{ number_format((float) $balance['discount_percent'], 2) }}% off <span class="text-sm font-normal text-slate-600">up to ₱{{ number_format((float) $balance['discount_cap'], 2) }}</span></p>
                            <p class="mt-2 text-xs text-slate-600">{{ $balance['rewards_available'] > 0 ? 'Your next eligible session can start progress toward another reward.' : $balance['stamps_needed'].' more qualifying '.\Illuminate\Support\Str::plural('session', $balance['stamps_needed']).' to unlock it.' }}</p>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    @if($playedParticipations->isNotEmpty())
        <section class="mt-9">
            <div class="flex items-end justify-between gap-4">
                <div><p class="eyebrow">Your history</p><h2 class="mt-2 text-2xl font-semibold">Played Open Plays</h2></div>
                <span class="text-sm text-slate-500">{{ $playedParticipations->count() }} played</span>
            </div>
            <div class="mt-5 grid gap-4 lg:grid-cols-2">
                @foreach($playedParticipations as $participant)
                    @php($session = $participant->openPlay)
                    @php($start = $session->starts_at->setTimezone($session->timezone))
                    <a href="{{ route('player.open-plays.show', $session->reference) }}" class="app-card block p-5 transition hover:-translate-y-0.5 hover:shadow-lg">
                        <div class="flex flex-wrap gap-2"><span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800">Played</span>@if(in_array($participant->getKey(), $awardedParticipantIds, true))<span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-900">★ Loyalty stamp earned</span>@elseif($session->loyalty_eligible)<span class="rounded-full bg-violet-100 px-3 py-1 text-xs font-semibold text-violet-800">Loyalty pending completion</span>@endif</div>
                        <h3 class="mt-4 text-xl font-semibold">{{ $session->title }}</h3>
                        <p class="mt-1 text-sm text-slate-500">{{ $session->venue->name }} · {{ $session->resource->name }} · {{ $session->sport->name }}</p>
                        <div class="mt-4 flex items-center justify-between gap-3 border-t border-slate-100 pt-4 text-sm"><span>{{ $start->format('D, M j, Y') }}</span><span class="font-semibold text-court-700">View session →</span></div>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if($activityParticipations->isNotEmpty())
        <section class="mt-9">
            <div><p class="eyebrow">Session activity</p><h2 class="mt-2 text-2xl font-semibold">Upcoming and previous Open Plays</h2></div>
            <div class="mt-5 space-y-4">
                @foreach($activityParticipations as $participant)
                    @php($session=$participant->openPlay)
                    @php($start=$session->starts_at->setTimezone($session->timezone))
                    <a href="{{ route('player.open-plays.show',$session->reference) }}" class="app-card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between"><div><div class="flex flex-wrap gap-2"><span class="rounded-full bg-court-50 px-3 py-1 text-xs font-semibold text-court-800">{{ $participant->status->label() }}</span><span class="rounded-full bg-slate-100 px-3 py-1 text-xs">{{ $participant->payment_status->label() }}</span></div><h3 class="mt-3 text-xl font-semibold">{{ $session->title }}</h3><p class="mt-1 text-sm text-slate-500">{{ $session->venue->name }} · {{ $session->resource->name }} · {{ $session->sport->name }}</p></div><div class="sm:text-right"><p class="font-semibold">{{ $start->format('D, M j, Y') }}</p><p class="text-sm text-slate-500">{{ $start->format('g:i A') }} · ₱{{ $participant->total_paid }}</p></div></a>
                @endforeach
            </div>
        </section>
    @endif

    @if($participations->isEmpty())
        <div class="app-card mt-8 px-6 py-16 text-center"><div class="text-5xl">🏓</div><h2 class="mt-5 text-xl font-semibold">No Open Play sessions yet</h2><p class="mt-2 text-sm text-slate-500">Find a session that matches your sport, schedule, and skill level.</p></div>
    @endif

    @if($participations->hasPages())<div class="mt-7">{{ $participations->links() }}</div>@endif
</section>
@endsection
