<?php

use App\Generations\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\Pixelforge;

/**
 * A finished generation with the given usage at today's documented rates
 * ($5 / $10 / $40 / $12.50 per 1M tokens, so 5000 / 10000 / 40000 / 12500 nanodollars a token).
 */
function reportGeneration(User $user, string $completedAt, int $text, int $output, int $reasoning, int $image = 0): Generation
{
    $cost = $text * 5_000 + $image * 10_000 + $output * 40_000 + $reasoning * 12_500;

    return Generation::factory()->for($user)->succeeded(costNanos: $cost, completedAt: $completedAt)->create([
        'input_text_tokens' => $text,
        'input_image_tokens' => $image,
        'output_tokens' => $output,
        'reasoning_tokens' => $reasoning,
    ]);
}

/** The docs' usage example: 3 images on 2026-11-01, 41 text + 3300 output + 2950 reasoning tokens. */
function docsUsageExample(): array
{
    return Pixelforge::usage('2026-11-01', '2026-11-02', [
        '2026-11-01' => [
            'generations' => 3,
            'input_text_tokens' => 41,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
            'cost_usd' => '0.169080000',
        ],
    ]);
}

beforeEach(function () {
    config()->set('services.pixelforge.api_key', 'pf_test_key');
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
    $this->admin = User::factory()->create(['is_admin' => true, 'name' => 'Operator']);
    $this->alice = User::factory()->create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $this->bob = User::factory()->create(['name' => 'Bob', 'email' => 'bob@example.com']);
});

it('is for operators only', function () {
    $this->get(route('admin.report'))->assertRedirect(route('login'));
    $this->actingAs($this->alice)->get(route('admin.report'))->assertForbidden();
});

it('reports what users paid, what Pixelforge charged and the profit, per day and per user, matching GET /v1/usage', function () {
    // 56,575,000 + 55,940,000 + 56,565,000 = 169,080,000 nanodollars: the docs' example day.
    reportGeneration($this->alice, '2026-11-01 09:00:00', text: 15, output: 1100, reasoning: 1000);
    reportGeneration($this->alice, '2026-11-01 13:30:00', text: 13, output: 1100, reasoning: 950);
    reportGeneration($this->bob, '2026-11-01 00:00:30', text: 13, output: 1100, reasoning: 1000);
    Generation::factory()->for($this->bob)->failed()->create(['completed_at' => '2026-11-01 10:00:00']);
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(docsUsageExample())]);

    $this->actingAs($this->admin)
        ->get(route('admin.report', ['from' => '2026-11-01', 'to' => '2026-11-02']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Report')
            ->where('range.from', '2026-11-01')
            ->where('range.to', '2026-11-02')
            ->has('days', 2)
            ->where('days.0.date', '2026-11-02')
            ->where('days.0.provider_cost.usd', '0.000000000')
            ->where('days.1.date', '2026-11-01')
            ->where('days.1.succeeded', 3)
            ->where('days.1.failed', 1)
            ->where('days.1.provider_cost.usd', '0.169080000')
            ->where('days.1.charged.usd', '0.211350000')
            ->where('days.1.profit.usd', '0.042270000')
            ->where('days.1.tokens', ['input_text' => 41, 'input_image' => 0, 'output' => 3300, 'reasoning' => 2950])
            ->where('days.1.pixelforge.cost.usd', '0.169080000')
            ->where('days.1.pixelforge.difference.usd', '0.000000000')
            ->where('days.1.pixelforge.cost_matches', true)
            ->where('days.1.pixelforge.tokens_match', true)
            ->where('pixelforge.all_match', true)
            ->where('total.charged.usd', '0.211350000')
            ->has('users', 2)
            ->where('users.0.user.name', 'Alice')
            ->where('users.0.charged.usd', '0.140643750')
            ->where('users.0.provider_cost.usd', '0.112515000')
            ->where('users.1.user.name', 'Bob')
            ->where('users.1.succeeded', 1)
            ->where('users.1.failed', 1)
            ->where('users.1.charged.usd', '0.070706250')
            ->has('day_users', 2)
            ->where('day_users.0.date', '2026-11-01'));

    Http::assertSent(fn ($request) => str_contains($request->url(), 'start_date=2026-11-01')
        && str_contains($request->url(), 'end_date=2026-11-02'));
});

it('puts a generation on the UTC day it completed, as Pixelforge bills it, not the day it was created', function () {
    $lateNight = reportGeneration($this->alice, '2026-11-02 00:00:10', text: 10, output: 1100, reasoning: 1000);
    $lateNight->forceFill(['created_at' => '2026-11-01 23:59:00'])->save();
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(Pixelforge::usage('2026-11-01', '2026-11-02', [
        '2026-11-02' => ['generations' => 1, 'input_text_tokens' => 10, 'output_tokens' => 1100, 'reasoning_tokens' => 1000, 'cost_usd' => '0.056550000'],
    ]))]);

    $this->actingAs($this->admin)
        ->get(route('admin.report', ['from' => '2026-11-01', 'to' => '2026-11-02']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('days.0.date', '2026-11-02')
            ->where('days.0.provider_cost.usd', '0.056550000')
            ->where('days.1.provider_cost.usd', '0.000000000')
            ->where('pixelforge.all_match', true));
});

it('shows exactly how far a day is off when it does not match Pixelforge', function () {
    reportGeneration($this->alice, '2026-11-01 09:00:00', text: 15, output: 1100, reasoning: 1000);
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(docsUsageExample())]);

    $this->actingAs($this->admin)
        ->get(route('admin.report', ['from' => '2026-11-01', 'to' => '2026-11-02']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('days.1.pixelforge.cost_matches', false)
            ->where('days.1.pixelforge.tokens_match', false)
            ->where('days.1.pixelforge.difference.usd', '-0.112505000')
            ->where('days.0.pixelforge.cost_matches', true)
            ->where('pixelforge.all_match', false)
            ->where('pixelforge.mismatched_days', ['2026-11-01']));
});

it('still shows our own numbers when Pixelforge usage cannot be read', function () {
    reportGeneration($this->alice, '2026-11-01 09:00:00', text: 15, output: 1100, reasoning: 1000);
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(['error' => ['code' => 'overloaded', 'type' => 'api_error', 'message' => 'Busy.']], 503)]);

    $this->actingAs($this->admin)
        ->get(route('admin.report', ['from' => '2026-11-01', 'to' => '2026-11-01']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('days.0.provider_cost.usd', '0.056575000')
            ->where('days.0.pixelforge', null)
            ->where('pixelforge.available', false)
            ->where('pixelforge.all_match', null)
            ->where('pixelforge.error', 'Pixelforge usage could not be read just now, so this report shows only our own records. Reload to try again.'));
});

it('counts generations Pixelforge may still bill, so a short-lived difference is explained', function () {
    Generation::factory()->for($this->alice)->create(['status' => GenerationStatus::Processing, 'provider_id' => 'gen_a']);
    Generation::factory()->for($this->alice)->create(['status' => GenerationStatus::Pending, 'submit_outcome_unknown' => true]);
    Generation::factory()->for($this->alice)->create(['status' => GenerationStatus::Pending]);
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(Pixelforge::usage('2026-11-01', '2026-11-01'))]);

    $this->actingAs($this->admin)
        ->get(route('admin.report', ['from' => '2026-11-01', 'to' => '2026-11-01']))
        ->assertInertia(fn (Assert $page) => $page->where('in_flight', 2));
});

it('covers the last 30 UTC days ending today unless told otherwise', function () {
    $this->travelTo('2026-12-15 08:00:00');
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(Pixelforge::usage('2026-11-16', '2026-12-15'))]);

    $this->actingAs($this->admin)
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('range.from', '2026-11-16')
            ->where('range.to', '2026-12-15')
            ->has('days', 30));
});

it('refuses ranges Pixelforge cannot report in one call', function (array $query) {
    Http::fake();

    $this->actingAs($this->admin)
        ->from(route('admin.report'))
        ->get(route('admin.report', $query))
        ->assertSessionHasErrors('from');

    Http::assertNothingSent();
})->with([
    'more than 92 days' => [['from' => '2026-01-01', 'to' => '2026-12-01']],
    'start after end' => [['from' => '2026-11-05', 'to' => '2026-11-01']],
    'not a real day' => [['from' => '2026-02-30', 'to' => '2026-03-01']],
]);
