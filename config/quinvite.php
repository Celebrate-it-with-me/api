<?php

return [
    /*
    | The public sample invitation ("Ver una de ejemplo" on the landing). Created or refreshed by
    | `php artisan demo:public-invitation`. The app links to /i/{slug}/{code}, so keep these in step with
    | cwm_app src/config/brand.js.
    */
    'demo' => [
        'slug' => env('QUINVITE_DEMO_SLUG', 'xv-de-valentina'),
        'code' => env('QUINVITE_DEMO_CODE', 'VAL001'),
        // System account that owns the sample event. Random, unusable password; no admin role.
        'owner_email' => env('QUINVITE_DEMO_OWNER_EMAIL', 'demo@quinvite.com'),
    ],
];
