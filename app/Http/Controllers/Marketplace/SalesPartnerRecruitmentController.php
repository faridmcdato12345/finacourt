<?php

namespace App\Http\Controllers\Marketplace;

use App\Http\Controllers\Controller;
use App\Models\SalesPartnerApplication;
use App\SalesPartners\RecruitmentApplicationManager;
use App\SalesPartners\RecruitmentEligibility;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SalesPartnerRecruitmentController extends Controller
{
    public function index(RecruitmentEligibility $eligibility): View
    {
        $state = $eligibility->publicState();
        return $this->page('marketplace.sales-partners.index', 'Join FinACourt as a Sales Partner', 'Help sports venues discover FinACourt and manage qualified referrals through a clear, auditable partner program.', compact('state'));
    }

    public function create(RecruitmentEligibility $eligibility): View
    {
        $eligibility->assertPubliclyOpen();
        return $this->page('marketplace.sales-partners.apply', 'Apply to become a Sales Partner', 'Apply for the FinACourt Sales Partner program. Verification is required before review.', []);
    }

    public function store(Request $request, RecruitmentApplicationManager $applications): RedirectResponse
    {
        // Normalize harmless presentation characters before validation. This
        // accepts the phone/email formatting applicants commonly paste from a
        // contact card while the manager still stores canonical values.
        $request->merge([
            'email' => trim((string) $request->input('email')),
            'mobile_number' => preg_replace('/[^0-9+]/', '', (string) $request->input('mobile_number')),
        ]);
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'], 'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'], 'email' => ['required', 'email:rfc', 'max:255'],
            'mobile_number' => ['required', 'string', 'regex:/^(?:\+63|63|0)?9\d{9}$/'],
            'province' => ['required', 'string', 'max:120'], 'city' => ['required', 'string', 'max:120'],
            'territory' => ['required', 'string', 'max:160'], 'reason' => ['required', 'string', 'min:30', 'max:3000'],
            'sales_experience' => ['nullable', 'string', 'max:3000'], 'occupation' => ['nullable', 'string', 'max:160'],
            'connections' => ['nullable', 'string', 'max:3000'], 'additional_information' => ['nullable', 'string', 'max:3000'],
            'terms' => ['accepted'], 'privacy' => ['accepted'],
        ]);
        unset($validated['terms'], $validated['privacy']);
        try {
            $applications->submit($validated);
        } catch (ValidationException) {
            // A public request must not reveal whether an address already
            // belongs to a partner, applicant, player, or owner account.
        }

        // Do not disclose whether an existing person or application caused a
        // duplicate safeguard. Validation messages remain intentionally general.
        return redirect()->route('sales-partners.apply')->with('status', 'If this application can proceed, a verification email has been sent.');
    }

    public function verify(string $token, RecruitmentApplicationManager $applications): RedirectResponse
    {
        $result = $applications->verify($token);
        return redirect()->route('sales-partners.status', ['token' => $result['statusToken']]);
    }

    public function status(string $token, RecruitmentApplicationManager $applications): View
    {
        $application = $applications->status($token);
        return $this->page('marketplace.sales-partners.status', 'Sales Partner application status', 'The private status of your FinACourt Sales Partner application.', compact('application', 'token'));
    }

    public function statusRequest(): View
    {
        return $this->page('marketplace.sales-partners.status-request', 'Check your Sales Partner application', 'Request a private application status link by email.', []);
    }

    public function sendStatusRequest(Request $request, RecruitmentApplicationManager $applications): RedirectResponse
    {
        $request->merge(['email' => trim((string) $request->input('email'))]);
        $validated = $request->validate(['email' => ['required', 'email:rfc', 'max:255']]);
        $applications->resendStatusLink($validated['email']);
        return back()->with('status', 'If an eligible application exists, we sent a private status link to that email address.');
    }

    public function withdraw(string $token, RecruitmentApplicationManager $applications): RedirectResponse
    {
        $applications->withdraw($token);
        return redirect()->route('sales-partners.status', ['token' => $token])->with('status', 'Your application has been withdrawn.');
    }

    public function terms(): View
    {
        return $this->page('marketplace.sales-partners.terms', 'Sales Partner Program Terms', 'Draft program terms for FinACourt Sales Partners, pending legal review before public rollout.', []);
    }

    private function page(string $view, string $title, string $description, array $data): View
    {
        return view($view, $data + [
            'seo' => ['title' => $title, 'description' => $description, 'canonical' => url()->current(), 'robots' => $view === 'marketplace.sales-partners.index' ? 'index,follow' : 'noindex,nofollow', 'type' => 'website'],
            'structuredData' => [],
        ]);
    }
}
