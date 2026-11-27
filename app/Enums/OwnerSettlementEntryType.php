<?php

namespace App\Enums;

enum OwnerSettlementEntryType: string
{
    case BookingPayment = 'booking_payment';
    case OpenPlayPayment = 'open_play_payment';
    case RefundAdjustment = 'refund_adjustment';
    case PayoutReversal = 'payout_reversal';
    case AdminAdjustment = 'admin_adjustment';

    public function label(): string
    {
        return match ($this) {
            self::BookingPayment => 'Online booking payment',
            self::OpenPlayPayment => 'Online Open Play payment',
            self::RefundAdjustment => 'Refund adjustment',
            self::PayoutReversal => 'Returned payout',
            self::AdminAdjustment => 'Manual correction',
        };
    }
}
