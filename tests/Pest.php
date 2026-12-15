<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Function-style tests in Feature get the application TestCase and a fresh
| Postgres database per test. Unit tests stay pure PHP: the money and
| pricing rules must not need a framework to be checked.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');
