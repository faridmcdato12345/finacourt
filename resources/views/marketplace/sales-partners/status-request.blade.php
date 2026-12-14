@extends('layouts.marketplace')

@section('content')
<section class="page-shell max-w-xl py-16">
    <div class="app-card p-8">
        <p class="eyebrow">Sales Partner Program</p>
        <h1 class="mt-3 text-3xl font-semibold">Check your application</h1>
        <p class="mt-4 leading-7 text-slate-600">Enter the email address used for your application. If a status link can be issued, we will send it to that inbox. This protects application details from public lookup.</p>
        @if (session('status'))<div class="mt-6 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">{{ session('status') }}</div>@endif
        <form method="POST" action="{{ route('sales-partners.status-request.send') }}" class="mt-7 space-y-5">@csrf
            <label class="block"><span class="text-sm font-semibold text-slate-700">Email address</span><input required type="email" name="email" value="{{ old('email') }}" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5">@error('email')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <button class="rounded-xl bg-court-700 px-5 py-3 font-semibold text-white">Email my private status link</button>
        </form>
    </div>
</section>
@endsection
