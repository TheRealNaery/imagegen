<?php

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_test/client', fn (Request $request) => [
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
    ]);
});

afterEach(fn () => TrustProxies::flushState());

function bootWithTrustedProxies(?string $proxies): void
{
    config()->set('app.trusted_proxies', $proxies);
    app()->getProvider(AppServiceProvider::class)->boot();
}

it('believes X-Forwarded-* from the CapRover network', function () {
    bootWithTrustedProxies('10.0.1.0/24');

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.7'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https'])
        ->getJson('/_test/client')
        ->assertExactJson(['ip' => '203.0.113.9', 'secure' => true]);
});

it('ignores X-Forwarded-* from anyone else, so a client cannot pick its own IP', function () {
    bootWithTrustedProxies('10.0.1.0/24');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https'])
        ->getJson('/_test/client')
        ->assertExactJson(['ip' => '198.51.100.7', 'secure' => false]);
});

it('trusts no proxy when none is configured', function () {
    bootWithTrustedProxies(null);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.7'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
        ->getJson('/_test/client')
        ->assertExactJson(['ip' => '10.0.1.7', 'secure' => false]);
});
