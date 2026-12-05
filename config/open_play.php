<?php

return [
    'slot_hold_minutes' => max(5, (int) env('OPEN_PLAY_HOLD_MINUTES', 15)),
    'cancellation_cutoff_hours' => max(0, (int) env('OPEN_PLAY_CANCELLATION_CUTOFF_HOURS', 12)),
    'reminder_hours_before' => max(1, (int) env('OPEN_PLAY_REMINDER_HOURS', 24)),
];
