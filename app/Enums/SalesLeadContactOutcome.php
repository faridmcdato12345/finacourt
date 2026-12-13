<?php

namespace App\Enums;

enum SalesLeadContactOutcome: string
{
    case NoResponse = 'no_response';
    case UnableToReach = 'unable_to_reach';
    case Interested = 'interested';
    case NotInterested = 'not_interested';
    case RequestedMoreInformation = 'requested_more_information';
    case RequestedDemonstration = 'requested_demonstration';
    case FollowUpRequested = 'follow_up_requested';
    case AnotherPlatform = 'another_platform';
    case OnboardingInProgress = 'onboarding_in_progress';

    public function label(): string
    {
        return match ($this) {
            self::NoResponse => 'No response',
            self::UnableToReach => 'Unable to reach',
            self::Interested => 'Interested',
            self::NotInterested => 'Not interested',
            self::RequestedMoreInformation => 'Requested more information',
            self::RequestedDemonstration => 'Requested demonstration',
            self::FollowUpRequested => 'Follow-up requested',
            self::AnotherPlatform => 'Already using another platform',
            self::OnboardingInProgress => 'Onboarding in progress',
        };
    }
}
