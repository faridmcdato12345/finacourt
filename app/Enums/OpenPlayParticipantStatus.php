<?php

namespace App\Enums;

enum OpenPlayParticipantStatus: string
{
    case PendingPayment = 'pending_payment';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case CheckedIn = 'checked_in';
    case NoShow = 'no_show';

    public function label(): string
    {
        return match ($this) {
            self::PendingPayment => 'Pending payment',
            self::Confirmed => 'Confirmed',
            self::Cancelled => 'Cancelled',
            self::Expired => 'Hold expired',
            self::CheckedIn => 'Checked in',
            self::NoShow => 'No show',
        };
    }
}
