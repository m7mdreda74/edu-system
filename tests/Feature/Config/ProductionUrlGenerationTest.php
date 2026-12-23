<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

uses(TestCase::class);

// The platform answers on two production domains while APP_URL names only
// one of them. Web URLs/assets must follow the request host (otherwise the
// same-origin CSP blocks cross-domain Vite assets and the page renders
// unstyled); console/cron runs have no request host to follow, so email
// and reminder links keep using APP_URL.

afterEach(function (): void {
    URL::forceRootUrl(null);
    URL::forceScheme(null);
});

function productionUrlGenerationRequest(string $url): void
{
    $request = Request::create($url);
    app()->instance('request', $request);
    URL::setRequest($request);
}

it('generates web asset and page URLs on the current request host in production', function (): void {
    config(['app.url' => 'https://altafawwuq-one.example.test']);

    // Plain http on purpose: production must still force https.
    productionUrlGenerationRequest('http://almagd-gate.example.test/');

    // A root forced by an earlier boot must not leak into web requests.
    URL::forceRootUrl((string) config('app.url'));

    AppServiceProvider::configureUrlGeneration(
        isProduction: true,
        runningInConsole: false,
        appUrl: (string) config('app.url'),
    );

    expect(asset('build/assets/app.css'))
        ->toBe('https://almagd-gate.example.test/build/assets/app.css')
        ->and(url('/login'))->toBe('https://almagd-gate.example.test/login');

    // The APP_URL domain itself keeps generating URLs on its own host.
    productionUrlGenerationRequest('http://altafawwuq-one.example.test/');

    AppServiceProvider::configureUrlGeneration(
        isProduction: true,
        runningInConsole: false,
        appUrl: (string) config('app.url'),
    );

    expect(asset('build/assets/app.css'))
        ->toBe('https://altafawwuq-one.example.test/build/assets/app.css')
        ->and(url('/login'))->toBe('https://altafawwuq-one.example.test/login');
});

it('keeps APP_URL as the root for console and cron URL generation in production', function (): void {
    config(['app.url' => 'https://altafawwuq-one.example.test']);

    productionUrlGenerationRequest('http://almagd-gate.example.test/');

    AppServiceProvider::configureUrlGeneration(
        isProduction: true,
        runningInConsole: true,
        appUrl: (string) config('app.url'),
    );

    expect(asset('build/assets/app.css'))
        ->toBe('https://altafawwuq-one.example.test/build/assets/app.css')
        ->and(url('/login'))->toBe('https://altafawwuq-one.example.test/login');
});

it('does not force scheme or root outside production', function (): void {
    config(['app.url' => 'https://altafawwuq-one.example.test']);

    productionUrlGenerationRequest('http://almagd-gate.example.test/');

    AppServiceProvider::configureUrlGeneration(
        isProduction: false,
        runningInConsole: false,
        appUrl: (string) config('app.url'),
    );

    expect(asset('build/assets/app.css'))
        ->toBe('http://almagd-gate.example.test/build/assets/app.css')
        ->and(url('/login'))->toBe('http://almagd-gate.example.test/login');
});
