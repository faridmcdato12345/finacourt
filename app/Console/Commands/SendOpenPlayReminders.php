<?php

namespace App\Console\Commands;

use App\Enums\OpenPlayParticipantStatus;
use App\Models\OpenPlayParticipant;
use App\Notifications\OpenPlayNotifier;
use Illuminate\Console\Command;

class SendOpenPlayReminders extends Command
{
    protected $signature = 'open-plays:send-reminders';

    protected $description = 'Send one reminder for upcoming confirmed Open Play spots';

    public function handle(OpenPlayNotifier $notifications): int
    {
        $until = now('UTC')->addHours((int) config('open_play.reminder_hours_before', 24));
        OpenPlayParticipant::query()
            ->whereIn('status', [OpenPlayParticipantStatus::Confirmed, OpenPlayParticipantStatus::CheckedIn])
            ->whereNull('reminder_notified_at')
            ->whereHas('openPlay', fn ($query) => $query->where('starts_at', '>', now('UTC'))->where('starts_at', '<=', $until))
            ->with(['user', 'openPlay.venue'])
            ->chunkById(100, fn ($participants) => $participants->each(fn ($participant) => $notifications->reminder($participant)));

        return self::SUCCESS;
    }
}
