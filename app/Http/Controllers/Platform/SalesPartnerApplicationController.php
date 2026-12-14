<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\SalesPartnerApplication;
use App\SalesPartners\RecruitmentApplicationManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SalesPartnerApplicationController extends Controller
{
    public function index(Request $request): Response
    {
        $summary = SalesPartnerApplication::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $query = SalesPartnerApplication::query()->with(['reviewedBy:id,name'])->latest();
        foreach (['status', 'province', 'city'] as $field) {
            if (filled($request->input($field))) { $query->where($field, $request->input($field)); }
        }
        if (filled($request->input('search'))) {
            $term = '%'.$request->input('search').'%';
            $query->where(fn ($q) => $q->where('first_name', 'like', $term)->orWhere('last_name', 'like', $term)->orWhere('email', 'like', $term));
        }
        return Inertia::render('Platform/Sales/Applications', [
            'applications' => $query->paginate(30)->through(fn ($application) => $this->present($application)),
            'filters' => $request->only(['status', 'province', 'city', 'search']),
            'summary' => [
                'pending_verification' => (int) ($summary['pending_verification'] ?? 0),
                'pending_review' => (int) ($summary['pending_review'] ?? 0),
                'under_review' => (int) ($summary['under_review'] ?? 0),
                'approved' => (int) ($summary['approved'] ?? 0),
                'activated' => (int) ($summary['activated'] ?? 0),
            ],
        ]);
    }
    public function show(SalesPartnerApplication $application): Response { return Inertia::render('Platform/Sales/ApplicationShow', ['application' => $this->present($application->load(['reviewedBy:id,name', 'events']))]); }
    public function review(Request $request, SalesPartnerApplication $application): RedirectResponse
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        app(RecruitmentApplicationManager::class)->markUnderReview($application, $request->user(), $validated['note'] ?? null);
        return back()->with('status', 'Application marked under review.');
    }
    public function approve(Request $request, SalesPartnerApplication $application, RecruitmentApplicationManager $manager): RedirectResponse { $manager->approve($application, $request->user(), $request->string('note')->trim()->toString() ?: null); return back()->with('status', 'Application approved and activation link queued.'); }
    public function reject(Request $request, SalesPartnerApplication $application, RecruitmentApplicationManager $manager): RedirectResponse { $validated = $request->validate(['note' => ['required', 'string', 'min:5', 'max:2000']]); $manager->reject($application, $request->user(), $validated['note']); return back()->with('status', 'Application rejected.'); }
    public function resend(SalesPartnerApplication $application, RecruitmentApplicationManager $manager): RedirectResponse { $manager->resendVerification($application); return back()->with('status', 'Verification email queued when permitted.'); }
    public function resendActivation(Request $request, SalesPartnerApplication $application, RecruitmentApplicationManager $manager): RedirectResponse { $manager->resendActivation($application, $request->user()); return back()->with('status', 'Activation email queued when permitted.'); }
    private function present(SalesPartnerApplication $a): array { return [
        'id' => $a->id, 'public_id' => $a->public_id, 'name' => $a->fullName(), 'email' => $a->email,
        'mobile_number' => $a->mobile_number, 'province' => $a->province, 'city' => $a->city,
        'territory' => $a->territory, 'reason' => $a->reason, 'sales_experience' => $a->sales_experience,
        'occupation' => $a->occupation, 'connections' => $a->connections,
        'additional_information' => $a->additional_information, 'status' => $a->status->value,
        'status_label' => $a->status->label(), 'email_verified_at' => $a->email_verified_at?->toIso8601String(),
        'created_at' => $a->created_at?->toIso8601String(), 'approved_at' => $a->approved_at?->toIso8601String(),
        'activated_at' => $a->activated_at?->toIso8601String(), 'review_note' => $a->review_note,
        'reviewed_by' => $a->reviewedBy?->name,
        'events' => $a->events->map(fn ($event) => ['action' => $event->action, 'created_at' => $event->created_at?->toIso8601String(), 'metadata' => $event->metadata])->values(),
    ]; }
}
