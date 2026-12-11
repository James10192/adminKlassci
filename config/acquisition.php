<?php
return [
    // Separate from tenant, CLI and support tokens; off until staging is approved.
    'enabled' => env('ACQUISITION_ENABLED', false),
    'token' => env('ACQUISITION_LANDING_TOKEN', ''),
];
