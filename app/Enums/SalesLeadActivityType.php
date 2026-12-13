<?php

namespace App\Enums;

enum SalesLeadActivityType: string
{
    case InitialContact = 'initial_contact';
    case PhoneCall = 'phone_call';
    case MessengerConversation = 'messenger_conversation';
    case EmailConversation = 'email_conversation';
    case PersonalVisit = 'personal_visit';
    case ProductDemonstration = 'product_demonstration';
    case FollowUp = 'follow_up';
    case OnboardingAssistance = 'onboarding_assistance';
    case OwnerObjection = 'owner_objection';
    case GeneralNote = 'general_note';

    public function label(): string
    {
        return match ($this) {
            self::InitialContact => 'Initial contact',
            self::PhoneCall => 'Phone call',
            self::MessengerConversation => 'Messenger conversation',
            self::EmailConversation => 'Email conversation',
            self::PersonalVisit => 'Personal visit',
            self::ProductDemonstration => 'Product demonstration',
            self::FollowUp => 'Follow-up',
            self::OnboardingAssistance => 'Onboarding assistance',
            self::OwnerObjection => 'Owner objection',
            self::GeneralNote => 'General note',
        };
    }
}
