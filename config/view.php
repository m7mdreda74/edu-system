<?php

declare(strict_types=1);

return [
    'paths' => [
        resource_path('views'),
    ],

    // Vercel's filesystem is read-only except /tmp, so compiled Blade views
    // must live there. Force /tmp/views on Vercel regardless of env values;
    // elsewhere honor VIEW_COMPILED_PATH / the Laravel default.
    'compiled' => (env('VERCEL') || env('VERCEL_ENV'))
        ? '/tmp/views'
        : env('VIEW_COMPILED_PATH', storage_path('framework/views')),
];
