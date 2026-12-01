@extends('layouts.marketplace')

@section('content')
    <section class="relative overflow-hidden bg-court-950 text-white"><div class="court-visual absolute inset-0 opacity-30"></div><div class="page-shell relative py-14 sm:py-18"><p class="eyebrow text-court-300">One player. One spot. One great game.</p><h1 class="mt-3 max-w-4xl text-5xl font-semibold tracking-[-0.045em] sm:text-6xl">Join an <span class="text-court-300">Open Play</span> near you.</h1><p class="mt-5 max-w-2xl text-base leading-7 text-court-100/80">Meet players at a scheduled court session without booking the entire court. Every confirmed spot is paid securely online.</p></div></section>
    <section class="page-shell py-9 sm:py-12">
        <form method="get" action="{{ route('marketplace.open-plays.index') }}" class="app-card grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-5">
            <select name="sport" class="app-select"><option value="">Every sport</option>@foreach($sports as $sport)<option value="{{ $sport->slug }}" @selected(($filters['sport'] ?? '') === $sport->slug)>{{ $sport->name }}</option>@endforeach</select>
            <select name="city" class="app-select"><option value="">Every city</option>@foreach($cities as $city)<option value="{{ $city->city_slug }}" @selected(($filters['city'] ?? '') === $city->city_slug)>{{ $city->city }}, {{ $city->province }}</option>@endforeach</select>
            <input type="date" name="date" value="{{ $filters['date'] ?? '' }}" class="app-input" aria-label="Session date">
            <select name="skill" class="app-select"><option value="">Every skill level</option>@foreach($skills as $skill)<option value="{{ $skill->value }}" @selected(($filters['skill'] ?? '') === $skill->value)>{{ $skill->label() }}</option>@endforeach</select>
            <button class="rounded-xl bg-court-700 px-5 py-3 font-semibold text-white">Find sessions</button>
        </form>
        <div class="mt-9 flex items-end justify-between gap-4"><div><p class="eyebrow">Upcoming sessions</p><h2 class="mt-2 text-3xl font-semibold tracking-tight">{{ $sessions->total() }} {{ Str::plural('Open Play', $sessions->total()) }}</h2></div><p class="hidden text-sm text-slate-500 sm:block">Online payment only · spot holds expire automatically</p></div>
        @if($sessions->isNotEmpty())
            <div class="mt-7 grid gap-5 md:grid-cols-2 xl:grid-cols-3">
                @foreach($sessions as $session)
                    @php($start = $session->starts_at->setTimezone($session->timezone)) @php($end = $session->ends_at->setTimezone($session->timezone)) @php($occupied = $session->confirmed_count + $session->active_hold_count) @php($left = max(0, $session->capacity - $occupied)) @php($courtNames = $session->resources->isNotEmpty() ? $session->resources->pluck('name')->join(', ') : $session->resource->name)
                    <article class="group overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm transition hover:-translate-y-0.5 hover:shadow-xl"><div class="bg-court-950 p-5 text-white"><div class="flex items-center justify-between gap-3"><span class="rounded-full bg-court-200 px-3 py-1 text-xs font-semibold text-court-950">{{ $session->sport->name }}</span><span class="text-xs text-court-200">{{ $session->skill_level->label() }}</span></div><h3 class="mt-5 text-2xl font-semibold">{{ $session->title }}</h3><p class="mt-2 text-sm text-court-100">{{ $session->venue->name }} · {{ $courtNames }}</p></div><div class="p-5"><p class="font-semibold">{{ $start->format('D, M j') }} · {{ $start->format('g:i A') }}–{{ $end->format('g:i A') }}</p><p class="mt-1 text-sm text-slate-500">{{ $session->venue->city }}, {{ $session->venue->province }}</p><div class="mt-5 grid grid-cols-2 gap-3"><div class="rounded-xl bg-slate-50 p-3"><span class="block text-xs text-slate-400">Price</span><strong>₱{{ number_format((float)$session->price_per_player, 2) }}/player</strong></div><div class="rounded-xl bg-court-50 p-3"><span class="block text-xs text-court-600">Players</span><strong>{{ $session->confirmed_count }} / {{ $session->capacity }} joined</strong><span class="block text-xs text-court-700">{{ $left ? $left.' spots left' : 'Session full' }}</span></div></div><a href="{{ route('marketplace.open-plays.show', $session->reference) }}" class="mt-5 block rounded-xl bg-court-700 px-5 py-3 text-center font-semibold text-white">View Open Play</a></div></article>
                @endforeach
            </div>
            <div class="mt-8">{{ $sessions->links() }}</div>
        @else
            <div class="app-card mt-7 px-6 py-16 text-center"><div class="text-5xl">🏸</div><h2 class="mt-5 text-xl font-semibold">No upcoming sessions match yet</h2><p class="mt-2 text-sm text-slate-500">Try another date, city, sport, or skill level.</p><a href="{{ route('marketplace.open-plays.index') }}" class="mt-5 inline-block rounded-xl bg-court-700 px-5 py-3 font-semibold text-white">Clear filters</a></div>
        @endif
    </section>
@endsection
