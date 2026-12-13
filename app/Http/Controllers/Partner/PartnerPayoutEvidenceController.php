<?php

namespace App\Http\Controllers\Partner;

use App\Http\Controllers\Controller;
use App\Models\PartnerPayout;
use App\Models\PartnerPayoutEvidence;
use App\Models\SalesPartnerProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PartnerPayoutEvidenceController extends Controller
{
    public function download(Request $request, PartnerPayout $payout, PartnerPayoutEvidence $evidence): StreamedResponse
    {
        /** @var SalesPartnerProfile $partner */
        $partner = $request->attributes->get('salesPartnerProfile');
        abort_unless($payout->sales_partner_profile_id === $partner->getKey() && $evidence->partner_payout_id === $payout->getKey(), 404);
        abort_unless(Storage::disk($evidence->disk)->exists($evidence->path), 404);

        return Storage::disk($evidence->disk)->download($evidence->path, $evidence->original_name, [
            'Content-Type' => $evidence->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
