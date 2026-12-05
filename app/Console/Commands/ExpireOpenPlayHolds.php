<?php

namespace App\Console\Commands;

use App\Enums\OpenPlayParticipantStatus;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\OpenPlays\OpenPlayCapacity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireOpenPlayHolds extends Command
{
    protected $signature = 'open-plays:expire-holds';

    protected $description = 'Release expired Open Play checkout holds';

    public function handle(OpenPlayCapacity $capacity): int
    {
        $ids = OpenPlayParticipant::query()
            ->where('status', OpenPlayParticipantStatus::PendingPayment)
            ->where('slot_hold_expires_at', '<=', now('UTC'))
            ->distinct()
            ->pluck('open_play_id');
        $released = 0;

        foreach ($ids as $id) {
            $released += DB::transaction(function () use ($id, $capacity): int {
                $session = OpenPlay::query()->whereKey($id)->first();

                if (! $session) {
                    return 0;
                }

                $session = OpenPlay::query()->whereKey($id)->lockForUpdate()->firstOrFail();

                return $capacity->expireLocked($session);
            }, 5);
        }

        $this->info("Released {$released} expired Open Play hold(s).");

        return self::SUCCESS;
    }
}
