<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PartnerPayout;
use App\Models\PartnerPayoutEvidence;
use App\SalesPartners\PartnerAudit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PartnerPayoutEvidenceController extends Controller
{
    public function store(Request $request, PartnerPayout $payout, PartnerAudit $audit): RedirectResponse
    {
        $validated = $request->validate([
            'evidence' => ['required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:10240'],
        ]);
        $file = $validated['evidence'];
        $extension = $file->extension() ?: 'bin';
        $path = 'sales-partner-payout-evidence/'.$payout->getKey().'/'.Str::uuid().'.'.$extension;
        $stored = false;

        try {
            $stored = Storage::disk('local')->putFileAs(dirname($path), $file, basename($path));
            if ($stored === false) {
                throw new RuntimeException('Private payout evidence could not be stored.');
            }

            DB::transaction(function () use ($request, $payout, $audit, $file, $path): void {
                $evidence = PartnerPayoutEvidence::query()->create([
                    'partner_payout_id' => $payout->getKey(),
                    'uploaded_by_user_id' => $request->user()->getKey(),
                    'disk' => 'local',
                    'path' => $path,
                    'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size_bytes' => $file->getSize(),
                    'sha256' => hash_file('sha256', $file->getRealPath()),
                ]);
                $audit->record('payout.evidence_uploaded', $request->user(), payout: $payout, metadata: [
                    'evidence_id' => $evidence->getKey(),
                    'sha256' => $evidence->sha256,
                ]);
            }, 3);
        } catch (Throwable $exception) {
            if ($stored !== false) {
                Storage::disk('local')->delete($path);
            }

            throw $exception;
        }

        return back()->with('status', 'Private payout evidence attached. It does not change payout or commission status.');
    }

    public function download(PartnerPayout $payout, PartnerPayoutEvidence $evidence): StreamedResponse
    {
        abort_unless($evidence->partner_payout_id === $payout->getKey(), 404);
        abort_unless(Storage::disk($evidence->disk)->exists($evidence->path), 404);

        return Storage::disk($evidence->disk)->download($evidence->path, $evidence->original_name, [
            'Content-Type' => $evidence->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
