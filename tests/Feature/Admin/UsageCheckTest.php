<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('services.pixelforge.api_key', 'pf_test_key');
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
    $this->user = User::factory()->create();
});

it('says ALL DAYS MATCH when every day agrees with Pixelforge to the nanodollar', function () {
    reportGeneration($this->user, '2026-11-01 09:00:00', text: 15, output: 1100, reasoning: 1000);
    reportGeneration($this->user, '2026-11-01 13:30:00', text: 13, output: 1100, reasoning: 950);
    reportGeneration($this->user, '2026-11-01 00:00:30', text: 13, output: 1100, reasoning: 1000);
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(docsUsageExample())]);

    $this->artisan('pixelforge:usage-check', ['from' => '2026-11-01', 'to' => '2026-11-02'])
        ->expectsOutputToContain('0.169080000')
        ->expectsOutput('ALL DAYS MATCH')
        ->assertSuccessful();
});

it('names the days that differ and fails', function () {
    reportGeneration($this->user, '2026-11-01 09:00:00', text: 15, output: 1100, reasoning: 1000);
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(docsUsageExample())]);

    $this->artisan('pixelforge:usage-check', ['from' => '2026-11-01', 'to' => '2026-11-02'])
        ->expectsOutput('MISMATCH on 2026-11-01')
        ->assertFailed();
});

it('refuses dates that are not real days', function () {
    Http::fake();

    $this->artisan('pixelforge:usage-check', ['from' => '2026-02-30'])
        ->expectsOutput('Dates must be real UTC days written as YYYY-MM-DD.')
        ->assertExitCode(2);

    Http::assertNothingSent();
});
