<?php

namespace App\Http\Controllers\Platform;

use App\Enums\CommissionRuleTrigger;
use App\Http\Controllers\Controller;
use App\Models\CommissionRule;
use App\SalesPartners\CommissionRuleManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CommissionRuleController extends Controller
{
    public function store(Request $request, CommissionRuleManager $rules): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'trigger' => ['required', Rule::enum(CommissionRuleTrigger::class)],
            'fixed_amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'currency' => ['required', 'in:PHP'],
            'is_active' => ['required', 'boolean'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
        ]);

        $rules->create($validated, $request->user());

        return back()->with('status', 'Admin-controlled activation commission rule saved.');
    }

    public function update(Request $request, CommissionRule $rule, CommissionRuleManager $rules): RedirectResponse
    {
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);

        $rules->setActive($rule, $validated['is_active'], $request->user());

        return back()->with('status', 'Commission rule status updated. Existing ledger snapshots were not changed.');
    }
}
