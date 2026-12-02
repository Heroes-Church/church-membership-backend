<?php

return [
    'timezone' => 'Asia/Manila',
    'threshold_months' => max(1, (int) env('FOLLOW_UP_THRESHOLD_MONTHS', 3)),

    // Codes must already exist in the church's approved member status catalog.
    // An empty mapping keeps monitoring off until the church selects its codes.
    'recognized_active_statuses' => array_values(array_filter(array_map(
        'trim', explode(',', (string) env('FOLLOW_UP_ACTIVE_STATUS_CODES', ''))
    ))),
];
