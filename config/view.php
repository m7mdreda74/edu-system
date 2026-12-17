<?php

declare(strict_types=1);

return [
    'paths' => [
        resource_path('views'),
    ],

    // Vercel's filesystem is read-only except /tmp, so compiled Blade views
    // must live there (VIEW_COMPILED_PATH=/tmp/views in vercel.json). Without
    // this file Laravel defaults to storage/framework/views and tempnam()
    // fails with a 500 on every page.
    'compiled' => env('VIEW_COMPILED_PATH', storage_path('framework/views')),
];
