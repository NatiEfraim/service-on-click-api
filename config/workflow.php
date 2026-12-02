<?php

return [


    'clearance' => [
        'auto_close' => filter_var(env('CLEARANCE_AUTO_CLOSE', false), FILTER_VALIDATE_BOOL),

        'timezone' => env('CLEARANCE_TIMEZONE', 'Asia/Jerusalem'),

        'registry_every_minutes' => (int) env('CLEARANCE_REGISTRY_EVERY_MINUTES', 60),
    ],

    'ict' => [
        'automation' => [],
    ],

];
