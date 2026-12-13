<?php

namespace App\Http\Controllers\Partner;

use App\Enums\SalesLeadActivityType;
use App\Enums\SalesLeadContactOutcome;
use App\Enums\SalesLeadObjectionCategory;
use App\Http\Controllers\Controller;
use App\Models\SalesLead;
use App\Models\SalesPartnerProfile;
use App\SalesPartners\LeadOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class LeadActivityController extends Controller
{
    public function store(Request $request, SalesLead $lead, LeadOperations $operations): RedirectResponse
    {
        $partner = $this->partner($request);
        abort_unless($lead->sales_partner_profile_id === $partner->getKey(), 404);
        $validator = validator($request->all(), [
            'activity_type' => ['required', Rule::enum(SalesLeadActivityType::class)],
            'channel' => ['nullable', Rule::in(['phone', 'messenger', 'email', 'in_person', 'other'])],
            'outcome' => ['nullable', Rule::enum(SalesLeadContactOutcome::class)],
            'objection_category' => ['nullable', Rule::enum(SalesLeadObjectionCategory::class)],
            'notes' => ['nullable', 'string', 'max:3000'],
            'occurred_at' => ['required', 'date'],
            'next_action' => ['nullable', 'string', 'max:500'],
        ]);
        $validator->after(function (Validator $validator) use ($request): void {
            if ($request->input('activity_type') === SalesLeadActivityType::OwnerObjection->value
                && blank($request->input('objection_category'))) {
                $validator->errors()->add('objection_category', 'Choose the owner objection that was raised.');
            }
        });
        $validated = $validator->validate();

        $operations->recordActivity($lead, $partner, $request->user(), $validated);

        return back()->with('status', 'Activity added to the append-only lead timeline.');
    }

    private function partner(Request $request): SalesPartnerProfile
    {
        return $request->attributes->get('salesPartnerProfile');
    }
}
