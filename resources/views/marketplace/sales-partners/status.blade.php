@extends('layouts.marketplace')

@section('content')
<section class="page-shell max-w-3xl py-16">
    <div class="app-card p-8">
        <p class="eyebrow">Private application status</p>
        <h1 class="mt-3 text-3xl font-semibold">{{ $application->status->label() }}</h1>
        <p class="mt-4 leading-7 text-slate-600">
            @if ($application->status->value === 'pending_review')
                Your email is verified. A FinACourt platform administrator will review your application before any partner account is created.
            @elseif ($application->status->value === 'under_review')
                Your application is being reviewed. We will email you if it is approved or if we need anything else.
            @elseif ($application->status->value === 'approved')
                Your application is approved. Check your email for the one-time activation link. It expires after seven days.
            @elseif ($application->status->value === 'activated')
                Your Sales Partner account is active. Sign in to access your partner workspace.
            @elseif ($application->status->value === 'rejected')
                We are unable to approve this application at this time. You may submit a new application later if the programme reopens.
            @else
                This application is no longer active.
            @endif
        </p>
        <dl class="mt-7 grid gap-4 rounded-2xl bg-slate-50 p-5 text-sm sm:grid-cols-2">
            <div><dt class="font-semibold text-slate-500">Application reference</dt><dd class="mt-1 font-mono text-slate-800">{{ $application->public_id }}</dd></div>
            <div><dt class="font-semibold text-slate-500">Submitted</dt><dd class="mt-1 text-slate-800">{{ $application->created_at?->timezone(config('app.timezone'))->format('M j, Y') }}</dd></div>
        </dl>
        @if (in_array($application->status->value, ['pending_review', 'under_review', 'approved'], true))
            <form method="POST" action="{{ route('sales-partners.status.withdraw', ['token' => $token]) }}" class="mt-7 border-t border-slate-200 pt-6" onsubmit="return confirm('Withdraw this Sales Partner application? This cannot be undone.');">
                @csrf
                <button class="text-sm font-semibold text-red-700 hover:underline">Withdraw application</button>
            </form>
        @endif
    </div>
</section>
@endsection
