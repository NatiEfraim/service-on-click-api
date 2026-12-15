<?php

return [


    'clearance' => [
        'auto_close' => filter_var(env('CLEARANCE_AUTO_CLOSE', false), FILTER_VALIDATE_BOOL),

        'timezone' => env('CLEARANCE_TIMEZONE', 'Asia/Jerusalem'),

        'registry_every_minutes' => (int) env('CLEARANCE_REGISTRY_EVERY_MINUTES', 60),
    ],

    'ict' => [
        'automation' => [],

        // App\Domain\Workflow\InfosecGate: who skips ביטחון מידע on פתיחת משתמש. תיקיות רשת never does.
        'infosec_gate' => [
            // Vatican population names that may go straight to the service desk. מילואים, יועץ and פטור are not here,
            // so they always wait for the officer.
            'auto_service_types' => ['חובה', 'קבע', 'אזרח'],

            // The clearance half of the rule. OFF until Vatican exposes a classification column: while it is off the
            // service type decides alone. Turning it on without that column sends every request to the officer.
            'clearance_check' => filter_var(env('ICT_INFOSEC_GATE_CLEARANCE_CHECK', false), FILTER_VALIDATE_BOOL),

            // PLACEHOLDER until the product owner states the clearance each network needs. A network missing here
            // never passes the check.
            'network_clearance' => [
                'ARMY' => 'restricted',
                'ARMYTS' => 'top_secret',
                'TNG' => 'secret',
            ],
        ],
    ],

];
