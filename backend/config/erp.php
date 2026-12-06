<?php

return [
    'gps_enabled' => env('GPS_ENABLED', false),
    'gps_retention_days' => max(1, min(365, (int) env('GPS_RETENTION_DAYS', 30))),
    'currency' => env('ERP_CURRENCY', 'LKR'),
    'sms_enabled' => env('SMS_ENABLED', false),
    'maps_provider' => env('MAPS_PROVIDER'),
    // Financial, offline and GPS policies await SRS decision approval.
];
