<?php

namespace App\Enums;

enum SalesPartnerApplicationStatus: string
{
    case PendingVerification = 'pending_verification';
    case PendingReview = 'pending_review';
    case UnderReview = 'under_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Activated = 'activated';

    public function label(): string
    {
        return match ($this) {
            self::PendingVerification => 'Email verification required',
            self::PendingReview => 'Pending review',
            self::UnderReview => 'Under review',
            self::Approved => 'Approved — activation pending',
            self::Rejected => 'Not approved',
            self::Withdrawn => 'Withdrawn',
            self::Activated => 'Activated',
        };
    }

    public function reservesCapacity(): bool
    {
        return $this === self::Approved;
    }
}
