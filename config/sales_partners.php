<?php

return [
    'lead_protection_days' => 60,
    'referral_lookback_days' => 30,
    'currency' => 'PHP',
    'timezone' => env('SALES_PARTNERS_TIMEZONE', env('APP_TIMEZONE', 'Asia/Manila')),
];
