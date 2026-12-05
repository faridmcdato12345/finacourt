<?php

namespace App\OpenPlays;

use App\Analytics\AnalyticsRecorder;
use App\Enums\OpenPlayParticipantStatus;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MarkOpenPlayAttendance
{
    public function __construct(private readonly AnalyticsRecorder $analytics) {}

    public function handle(OpenPlay $openPlay, OpenPlayParticipant $participant, OpenPlayParticipantStatus $status): OpenPlayParticipant
    {
        if (! in_array($status, [OpenPlayParticipantStatus::CheckedIn, OpenPlayParticipantStatus::NoShow], true)) {
            throw new \InvalidArgumentException('Unsupported attendance status.');
        }

        return DB::transaction(function () use ($openPlay, $participant, $status): OpenPlayParticipant {
            $session = OpenPlay::query()->whereKey($openPlay)->lockForUpdate()->firstOrFail();
            $locked = OpenPlayParticipant::query()
                ->whereKey($participant)
                ->where('open_play_id', $session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($session->starts_at->isFuture()) {
                throw ValidationException::withMessages(['attendance' => 'Attendance can only be recorded after the session starts.']);
            }

            if (! in_array($locked->status, [
                OpenPlayParticipantStatus::Confirmed,
                OpenPlayParticipantStatus::CheckedIn,
                OpenPlayParticipantStatus::NoShow,
            ], true)) {
                throw ValidationException::withMessages(['attendance' => 'Only a confirmed player can receive attendance status.']);
            }

            $locked->update([
                'status' => $status,
                'checked_in_at' => $status === OpenPlayParticipantStatus::CheckedIn ? now('UTC') : null,
                'no_show_at' => $status === OpenPlayParticipantStatus::NoShow ? now('UTC') : null,
            ]);

            if ($status === OpenPlayParticipantStatus::NoShow) {
                $this->analytics->recordOpenPlayNoShow($locked);
            }

            return $locked->refresh();
        }, 5);
    }
}
