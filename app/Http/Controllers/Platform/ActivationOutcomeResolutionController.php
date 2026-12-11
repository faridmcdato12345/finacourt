<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\SalesPartnerActivationOutcome;
use App\SalesPartners\CommissionLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ActivationOutcomeResolutionController extends Controller
{
    public function __invoke(Request $request, SalesPartnerActivationOutcome $outcome, CommissionLedger $ledger): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'between:-9999999999.99,9999999999.99'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $resolution = $ledger->resolveActivationOutcome($outcome, (string) $validated['amount'], $validated['reason'], $request->user());

        return back()->with('status', $resolution->commission_entry_id === null
            ? 'Activation decision resolved without a financial adjustment.'
            : 'Activation decision resolved with one pending, auditable commission adjustment.');
    }
}
