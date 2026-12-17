<?php

declare(strict_types=1);

// Normalize SCRIPT_NAME on Vercel serverless so Symfony does not strip '/api' prefix from requests.
$_SERVER['SCRIPT_NAME'] = '/index.php';

// Vercel's filesystem is read-only except /tmp; Blade compiles views into
// VIEW_COMPILED_PATH (/tmp/views), which does not exist on a cold start and
// tempnam() then falls back with a warning Laravel turns into a 500.
$compiledViews = getenv('VIEW_COMPILED_PATH') ?: '/tmp/views';
if (!is_dir($compiledViews)) {
    @mkdir($compiledViews, 0777, true);
}

require __DIR__.'/../public/index.php';
