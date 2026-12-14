<?php

namespace App\Http\Controllers;

use App\Models\SalesPartnerApplication;
use App\SalesPartners\RecruitmentApplicationManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SalesPartnerActivationController extends Controller
{
    public function show(string $token, RecruitmentApplicationManager $applications): View
    {
        $application = $applications->findPendingActivation($token);

        return view('marketplace.sales-partners.activate', [
            'token' => $token,
            'hasExistingAccount' => $applications->hasExistingUser($application),
            'seo' => ['title' => 'Activate Sales Partner account', 'description' => 'Secure FinACourt Sales Partner account activation.', 'canonical' => url()->current(), 'robots' => 'noindex,nofollow'],
            'structuredData' => [],
        ]);
    }

    public function store(Request $request, string $token, RecruitmentApplicationManager $applications): RedirectResponse
    {
        $application = $applications->findPendingActivation($token);

        if ($applications->hasExistingUser($application)) {
            $validated = $request->validate([
                'current_password' => ['required', 'string', 'max:255'],
            ]);
            $profile = $applications->activate($token, [
                'current_password' => $validated['current_password'],
            ]);
        } else {
            $validated = $request->validate([
                'password' => ['required', 'confirmed', 'min:12', 'max:255'],
            ]);
            $profile = $applications->activate($token, $validated);
        }

        auth()->login($profile->user, true);
        $request->session()->regenerate();

        return redirect()->route('partner.dashboard')->with('status', 'Your Sales Partner account is active.');
    }
}
