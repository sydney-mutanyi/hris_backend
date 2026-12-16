<?php

return [
    // Used until an administrator saves their own under System settings.
    'branding' => [
        'name' => 'Pavicon Kenya Limited',
        'tagline' => 'New age of Technology',
        'primary_color' => '#3C3489',
        'accent_color' => '#F28316',
        // 'standard' (side menu, Lexend) or 'compact' (top menu, Roboto).
        'interface_style' => 'compact',
    ],

    // How long a password issued by HR or an administrator can be used to sign in.
    'temporary_password_hours' => 72,

    // Generated employee numbers look like EMP-0001.
    'employee_number_prefix' => env('EMPLOYEE_NUMBER_PREFIX', 'EMP-'),

    // Password for the @demo.test accounts when demo data is seeded on a server. See DemoDataSeeder.
    'demo_password' => env('DEMO_PASSWORD'),

    'documents' => [
        // A private disk. Files are never reachable by URL.
        'disk' => 'local',
        'max_kilobytes' => 10240,
        'extensions' => ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx'],
    ],
];
