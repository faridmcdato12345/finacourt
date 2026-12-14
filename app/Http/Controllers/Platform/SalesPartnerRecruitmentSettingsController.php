<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\SalesPartners\RecruitmentEligibility;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SalesPartnerRecruitmentSettingsController extends Controller
{
    public function edit(RecruitmentEligibility $eligibility): Response
    {
        $settings = $eligibility->settings();
        return Inertia::render('Platform/Sales/RecruitmentSettings', [
            'settings' => [
                'public_recruitment_enabled' => $settings->public_recruitment_enabled,
                'auto_close_at_verified_venues' => $settings->auto_close_at_verified_venues,
                'verified_venue_threshold' => $settings->verified_venue_threshold,
                'max_active_partners' => $settings->max_active_partners,
                'closure_message' => $settings->closure_message,
                'verified_venues' => $eligibility->verifiedVenueCount(),
                'used_capacity' => $eligibility->usedCapacity(),
            ],
        ]);
    }

    public function update(Request $request, RecruitmentEligibility $eligibility): RedirectResponse
    {
        $validated = $request->validate([
            'public_recruitment_enabled' => ['required', 'boolean'],
            'auto_close_at_verified_venues' => ['required', 'boolean'],
            'verified_venue_threshold' => ['required', 'integer', 'min:1', 'max:100000'],
            'max_active_partners' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'closure_message' => ['nullable', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($validated, $request, $eligibility): void {
            $settings = $eligibility->settings(lock: true);
            $settings->update($validated + ['updated_by_user_id' => $request->user()->id]);
        }, 5);
        return back()->with('status', 'Recruitment settings updated.');
    }
}
