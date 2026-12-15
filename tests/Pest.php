<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Function-style tests in Feature get the application TestCase and a fresh
| Postgres database per test, and may never reach the real Pixelforge.
| Unit tests stay pure PHP: the money and pricing rules must not need a
| framework to be checked.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => Http::preventStrayRequests())
    ->in('Feature');
