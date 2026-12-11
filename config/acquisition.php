<?php
return [
    // Separate from tenant, CLI and support tokens; off until staging is approved.
    'enabled' => env('ACQUISITION_ENABLED', false),
    'notifications_enabled' => env('ACQUISITION_NOTIFICATIONS_ENABLED', false),
    'delivery_tracking_enabled' => env('ACQUISITION_DELIVERY_TRACKING_ENABLED', false),
    'webhook_secret' => env('ACQUISITION_MAILPULSE_WEBHOOK_SECRET', ''),
    'mailpulse_organization' => env('ACQUISITION_MAILPULSE_ORGANIZATION', ''),
    'public_booking_enabled' => env('ACQUISITION_PUBLIC_BOOKING_ENABLED', false),
    'booking_origin' => env('ACQUISITION_BOOKING_ORIGIN', ''),
    'pilots_enabled' => env('ACQUISITION_PILOTS_ENABLED', false),
    'token' => env('ACQUISITION_LANDING_TOKEN', ''),
];
