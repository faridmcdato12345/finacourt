<?php

namespace App\Enums;

enum SalesLeadObjectionCategory: string
{
    case AnotherPlatform = 'another_booking_platform';
    case ExistingCustomers = 'existing_customers';
    case MessengerBookings = 'messenger_bookings';
    case OnlineReservations = 'online_reservations';
    case PaymentOrPayout = 'payment_or_payout';
    case ServiceFee = 'service_fee';
    case Unfamiliarity = 'unfamiliarity';
    case CurrentProcess = 'current_process';
    case NotReady = 'not_ready';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::AnotherPlatform => 'Already using another booking platform',
            self::ExistingCustomers => 'Concern about losing existing customers',
            self::MessengerBookings => 'Prefers Messenger-based bookings',
            self::OnlineReservations => 'Not interested in online reservations',
            self::PaymentOrPayout => 'Payment or payout concerns',
            self::ServiceFee => 'Service fee concerns',
            self::Unfamiliarity => 'Unfamiliarity with FinACourt',
            self::CurrentProcess => 'Satisfied with current process',
            self::NotReady => 'Not ready to switch',
            self::Other => 'Other',
        };
    }
}
