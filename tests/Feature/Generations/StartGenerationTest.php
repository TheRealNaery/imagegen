<?php

use App\Credits\CreditLedger;
use App\Generations\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Pixelforge;

/*
 * "A red kite over the paddy fields" is 32 characters, so 8 text tokens, 6 to 10 with
 * Pixelforge's 15%. Medium square: 1,100 output tokens, 200 to 2,000 reasoning tokens.
 *   max cost = 10 x 5,000 + 1,100 x 40,000 + 2,000 x 12,500 = 69,050,000; x 1.25 = 86,312,500
 *   min cost =  6 x 5,000 + 1,100 x 40,000 +   200 x 12,500 = 46,530,000; x 1.25 = 58,162,500
 */
const KITE_MAX_PRICE = 86_312_500;
const KITE_MIN_PRICE = 58_162_500;

beforeEach(function () {
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
    Queue::fake();
});

function kiteInput(array $overrides = []): array
{
    return array_replace([
        'prompt' => 'A red kite over the paddy fields',
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => [],
    ], $overrides);
}

function fakePricing(): void
{
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse())]);
}

it('saves a pending generation that holds its maximum price, and queues it for Pixelforge', function () {
    fakePricing();
    $user = User::factory()->withBalance(1_000_000_000)->create();

    $this->actingAs($user)->post(route('generations.store'), kiteInput())
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasNoErrors();

    $generation = Generation::sole();
    expect($generation->status)->toBe(GenerationStatus::Pending)
        ->and($generation->user_id)->toBe($user->id)
        ->and($generation->estimate_min_nanos)->toBe(KITE_MIN_PRICE)
        ->and($generation->estimate_max_nanos)->toBe(KITE_MAX_PRICE)
        ->and(app(CreditLedger::class)->available($user->fresh()))->toBe(1_000_000_000 - KITE_MAX_PRICE)
        ->and($user->fresh()->balance_nanos)->toBe(1_000_000_000);
    Queue::assertPushed(SubmitGenerationToPixelforge::class, fn ($job) => $job->generationId === $generation->id);
});

it('keeps the reference images, in order, without blanks', function () {
    fakePricing();
    $user = User::factory()->withBalance(1_000_000_000)->create();

    $this->actingAs($user)->post(route('generations.store'), kiteInput([
        'reference_images' => ['https://example.com/a.png', ' https://example.com/b.png ', ''],
    ]))->assertSessionHasNoErrors();

    expect(Generation::sole()->reference_images)->toBe(['https://example.com/a.png', 'https://example.com/b.png']);
});

it('refuses a generation the user cannot afford at its maximum price, by one nanodollar', function () {
    fakePricing();
    $user = User::factory()->withBalance(KITE_MAX_PRICE - 1)->create();

    $this->actingAs($user)->post(route('generations.store'), kiteInput())->assertSessionHasErrors('credits');

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('tells the user what it could cost and what they have', function () {
    fakePricing();
    $user = User::factory()->withBalance(50_000_000)->create();

    $this->actingAs($user)->post(route('generations.store'), kiteInput())
        ->assertSessionHasErrors(['credits' => 'This could cost up to $0.0863, but you have $0.0500 available. Buy credits to continue.']);
});

it('allows a generation whose maximum price is exactly what is available', function () {
    fakePricing();
    $user = User::factory()->withBalance(KITE_MAX_PRICE)->create();

    $this->actingAs($user)->post(route('generations.store'), kiteInput())->assertSessionHasNoErrors();

    expect(Generation::count())->toBe(1);
});

it('counts what generations in flight are holding against the balance', function () {
    fakePricing();
    $user = User::factory()->withBalance(100_000_000)->create();
    Generation::factory()->for($user)->create(['status' => GenerationStatus::Processing, 'estimate_min_nanos' => 10_000_000, 'estimate_max_nanos' => 20_000_000]);

    $this->actingAs($user)->post(route('generations.store'), kiteInput())->assertSessionHasErrors('credits');

    expect(Generation::count())->toBe(1);
});

it('frees the hold once a generation is finished, so only its actual charge counts', function () {
    fakePricing();
    $user = User::factory()->withBalance(100_000_000)->create();
    Generation::factory()->for($user)->failed()->create(['estimate_max_nanos' => 90_000_000]);

    $this->actingAs($user)->post(route('generations.store'), kiteInput())->assertSessionHasNoErrors();

    expect(Generation::count())->toBe(2);
});

it('pauses generating when Pixelforge pricing cannot be read and there is no earlier copy', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response('<html>down</html>', 502)]);
    $user = User::factory()->withBalance(1_000_000_000)->create();

    $this->actingAs($user)->post(route('generations.store'), kiteInput())->assertSessionHasErrors('pricing');

    expect(Generation::count())->toBe(0);
});

it('checks the request the way Pixelforge would, before anything is held', function (array $input, string $field) {
    fakePricing();
    $user = User::factory()->withBalance(1_000_000_000)->create();

    $this->actingAs($user)->post(route('generations.store'), kiteInput($input))->assertSessionHasErrors($field);

    expect(Generation::count())->toBe(0);
})->with([
    'no prompt' => [['prompt' => ''], 'prompt'],
    'a prompt over 4,000 characters' => [['prompt' => str_repeat('a', 4001)], 'prompt'],
    'an unknown size' => [['size' => '512x512'], 'size'],
    'an unknown quality' => [['quality' => 'ultra'], 'quality'],
    'five reference images' => [['reference_images' => array_fill(0, 5, 'https://example.com/a.png')], 'reference_images'],
    'a script URL' => [['reference_images' => ['javascript:alert(1)']], 'reference_images.0'],
    'an FTP URL' => [['reference_images' => ['ftp://example.com/a.png']], 'reference_images.0'],
]);

it('counts a 4,000-character prompt of emoji as 4,000 characters, as Pixelforge does', function () {
    fakePricing();
    $user = User::factory()->withBalance(10_000_000_000)->create();

    $this->actingAs($user)->post(route('generations.store'), kiteInput(['prompt' => str_repeat('🪁', 4000)]))
        ->assertSessionHasNoErrors();
});

it('keeps guests out', function () {
    $this->post(route('generations.store'), kiteInput())->assertRedirect(route('login'));
    $this->postJson(route('generations.estimate'), kiteInput())->assertUnauthorized();
});
