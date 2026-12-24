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

    // The phone app. The id is also the address the browser goes back to after signing in; it is the same in ui/capacitor.config.ts and can never change once the app is in a store.
    'app' => ['id' => 'bd.salonparlour.app'],

    // Keys for notifications of the phone app. Files outside the public folder; without them the app does not offer notifications. See docs/app-bn.md.
    'push' => [
        'fcm_file' => env('FCM_FILE'),
        'apns_file' => env('APNS_FILE'), 'apns_key' => env('APNS_KEY_ID'), 'apns_team' => env('APNS_TEAM_ID'), 'apns_sandbox' => (bool) env('APNS_SANDBOX', false),
    ],

    // The model that understands a spoken booking. The key is entered by a super admin in the shop, under Channel control.
    'voice' => ['model' => env('VOICE_MODEL', 'claude-opus-5-6')],

    // Opens the demo salons without an account, at /demo. Only for a demo server or a developer's computer.
    'demo' => (bool) env('SALON_DEMO', false),
];
