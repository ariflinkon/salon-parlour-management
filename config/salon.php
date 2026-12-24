<?php

return [
    // The product code in the shop and on the licence server. Never shown to customers.
    'code' => 'geckox-salon',

    // The shop that keeps accounts, sign-in (Google, Facebook, e-mail) and packages. See docs/hub.md.
    'hub' => [
        'url' => env('HUB_URL', 'https://geckox.net'),
        'secret' => env('SALON_TOOL_SECRET'),
        'fresh_minutes' => 15,
    ],

    // The name and colours until a super admin saves others on the Branding page.
    'brand' => ['name' => 'সেলুন ও পার্লার', 'name_en' => 'Salon & Parlour', 'colours' => ['main' => '#6B1F3D', 'accent' => '#B4654A', 'deep' => '#4A1229', 'ground' => '#FAF7F8', 'ink' => '#241A1E']],

    'plans' => ['starter', 'pro', 'business'],

    // Opens the demo salons without an account, at /demo. Only for a demo server or a developer's computer.
    'demo' => (bool) env('SALON_DEMO', false),
];
