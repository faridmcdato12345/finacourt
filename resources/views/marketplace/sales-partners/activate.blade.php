@extends('layouts.marketplace')
@section('content')
<section class="page-shell max-w-xl py-16">
    <div class="app-card p-8">
        <p class="eyebrow">Secure activation</p>
        <h1 class="mt-3 text-3xl font-semibold">Activate your Sales Partner account</h1>
        @if ($errors->any())
            <div role="alert" class="mt-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                <p class="font-semibold">Unable to complete activation</p>
                <ul class="mt-1 list-disc space-y-1 pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        <form method="POST" action="{{ route('sales-partners.activate.store', $token) }}" class="mt-7 space-y-5">
            @csrf
            @if ($hasExistingAccount)
                <p class="text-sm leading-6 text-slate-600">An existing FinACourt account matches this approved application. Enter your current password to verify account ownership and activate your Sales Partner workspace. Your existing password will not be changed.</p>
                <label class="block">
                    <span class="text-sm font-semibold">Current account password</span>
                    <input required type="password" name="current_password" autocomplete="current-password" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5">
                    @error('current_password')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                </label>
            @else
                <label class="block">
                    <span class="text-sm font-semibold">Set a password</span>
                    <input required type="password" name="password" autocomplete="new-password" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5">
                    @error('password')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                </label>
                <label class="block">
                    <span class="text-sm font-semibold">Confirm password</span>
                    <input required type="password" name="password_confirmation" autocomplete="new-password" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5">
                </label>
            @endif
            <button class="rounded-xl bg-court-700 px-5 py-3 font-semibold text-white">Activate account</button>
        </form>
    </div>
</section>
@endsection
