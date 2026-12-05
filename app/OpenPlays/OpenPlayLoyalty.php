<?php

namespace App\OpenPlays;

use App\Enums\OpenPlayParticipantStatus;
use App\Enums\PaymentMode;
use App\Enums\PaymentStatus;
use App\Models\OpenPlayParticipant;
use App\Models\Venue;
use Illuminate\Support\Facades\DB;

/** Loyalty for Open Play is intentionally separate from court-booking loyalty. */
class OpenPlayLoyalty
{
    /** @return array{stamps:int,rewards_available:int,stamps_needed:int,discount_percent:string,discount_cap:string} */
    public function balance(Venue $venue, int $playerId): array
    {
        $cards = DB::table('open_play_loyalty_stamps')
            ->where('venue_id', $venue->getKey())
            ->where('player_user_id', $playerId)
            ->whereNull('reversed_at')
            ->select('terms_version', 'stamps_required', 'discount_percent', 'discount_cap')
            ->selectRaw('COUNT(*) as stamps')
            ->groupBy('terms_version', 'stamps_required', 'discount_percent', 'discount_cap')
            ->orderBy('terms_version')
            ->get();

        $stamps = (int) $cards->sum('stamps');
        $ready = (int) $cards->sum(fn ($card): int => intdiv((int) $card->stamps, (int) $card->stamps_required));
        $current = $cards->last();
        $required = (int) ($current?->stamps_required ?? $venue->open_play_loyalty_stamps_required ?? 5);

        return [
            'stamps' => $stamps,
            'rewards_available' => $ready,
            'stamps_needed' => $ready > 0 ? 0 : max(0, $required - ($stamps % $required)),
            'discount_percent' => (string) ($current?->discount_percent ?? $venue->open_play_loyalty_discount_percent ?? '10.00'),
            'discount_cap' => (string) ($current?->discount_cap ?? $venue->open_play_loyalty_discount_cap ?? '100.00'),
        ];
    }

    public function award(OpenPlayParticipant $participant): bool
    {
        return DB::transaction(function () use ($participant): bool {
            $participant = OpenPlayParticipant::query()->with('openPlay.venue')->whereKey($participant)->lockForUpdate()->firstOrFail();
            $session = $participant->openPlay;
            $venue = Venue::query()->whereKey($session->venue_id)->lockForUpdate()->firstOrFail();

            if (! $participant->isPurchaseRoot()
                || $participant->user_id === null
                || ! $session->loyalty_eligible
                || $participant->status !== OpenPlayParticipantStatus::CheckedIn
                || $participant->payment_status !== PaymentStatus::Paid
                || $participant->payments()->where('mode', PaymentMode::HostedCheckout)->where('status', PaymentStatus::Paid)->doesntExist()
                || $session->ends_at->isFuture()
                || DB::table('open_play_loyalty_stamps')->where('open_play_participant_id', $participant->getKey())->exists()) {
                return false;
            }

            $localDate = $session->starts_at->setTimezone($session->timezone)->toDateString();
            if (DB::table('open_play_loyalty_stamps')
                ->where('venue_id', $venue->getKey())
                ->where('player_user_id', $participant->user_id)
                ->where('local_play_date', $localDate)
                ->whereNull('reversed_at')
                ->exists()) {
                return false;
            }

            DB::table('open_play_loyalty_stamps')->insert([
                'venue_id' => $venue->getKey(),
                'player_user_id' => $participant->user_id,
                'open_play_participant_id' => $participant->getKey(),
                'local_play_date' => $localDate,
                'terms_version' => $session->loyalty_terms_version,
                'stamps_required' => $session->loyalty_stamps_required,
                'discount_percent' => $session->loyalty_discount_percent,
                'discount_cap' => $session->loyalty_discount_cap,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        }, 5);
    }

    public function reverse(OpenPlayParticipant $participant): void
    {
        DB::table('open_play_loyalty_stamps')
            ->where('open_play_participant_id', $participant->getKey())
            ->whereNull('reversed_at')
            ->update(['reversed_at' => now(), 'updated_at' => now()]);
    }
}
