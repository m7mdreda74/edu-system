<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);

// Regression guard for the Ziggy black-screen bug (2026-12-17): a Vue page
// called route('teacher.groups.roster-page') while the route is named
// 'teacher.groups.roster.page', and the page died at runtime. This scans
// every literal route('...') reference in the frontend and fails if any
// name is not a registered route, so the check lives in the test suite
// (CI) instead of relying on someone remembering to scan by hand.
// Dynamic route(`...`) template literals cannot be checked statically.
it('only references registered route names from the frontend', function (): void {
    $missing = [];

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(resource_path('js'), FilesystemIterator::SKIP_DOTS)
    );

    foreach ($files as $file) {
        if (! $file->isFile() || ! in_array($file->getExtension(), ['vue', 'js', 'ts'], true)) {
            continue;
        }

        preg_match_all(
            "/route\\(\\s*['\"]([A-Za-z0-9_.\\-]+)['\"]/",
            (string) file_get_contents($file->getPathname()),
            $matches
        );

        foreach (array_unique($matches[1]) as $name) {
            if (! Route::has($name)) {
                $missing[] = $name.' ('.str_replace(base_path().'/', '', $file->getPathname()).')';
            }
        }
    }

    expect($missing)->toBe([], 'Frontend references unregistered route names: '.implode(', ', $missing));
});
