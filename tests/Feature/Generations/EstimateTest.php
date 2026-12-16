<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Images;
use Tests\Fixtures\Pixelforge;

beforeEach(function () {
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
});

function workedExample(): array
{
    // The docs' worked example: 400 characters, 2 reference images, high, 1536x1024.
    return [
        'prompt' => str_repeat('a', 400),
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
    ];
}

it('prices the docs worked example: $0.373875 at most from Pixelforge, so up to $0.4673 to the user', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse())]);
    $user = User::factory()->withBalance(1_000_000_000)->create();

    $this->actingAs($user)->postJson(route('generations.estimate'), workedExample())
        ->assertOk()
        ->assertJson([
            'min' => ['usd' => '0.357781250', 'display' => '$0.3578'],
            'max' => ['usd' => '0.467343750', 'display' => '$0.4673'],
            'tokens' => [
                'min' => ['input_text_tokens' => 85, 'input_image_tokens' => 1530, 'output_tokens' => 6450, 'reasoning_tokens' => 1000],
                'max' => ['input_text_tokens' => 115, 'input_image_tokens' => 1530, 'output_tokens' => 6450, 'reasoning_tokens' => 8000],
            ],
            'rates' => Pixelforge::rates(),
            'available' => ['usd' => '1.000000000'],
            'affordable' => true,
        ]);
});

it('says when the maximum price is more than the user has available', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse())]);
    $user = User::factory()->withBalance(467_343_749)->create();

    $this->actingAs($user)->postJson(route('generations.estimate'), workedExample())
        ->assertOk()
        ->assertJson(['affordable' => false, 'available' => ['display' => '$0.4673']]);
});

it('estimates while the prompt is still empty', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse())]);
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('generations.estimate'), ['prompt' => '', 'size' => '1024x1024', 'quality' => 'low'])
        ->assertOk()
        ->assertJsonPath('tokens.max.input_text_tokens', 0);
});

it('answers 503 with a reason when pricing cannot be read', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response('<html>down</html>', 502)]);
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('generations.estimate'), workedExample())
        ->assertStatus(503)
        ->assertJsonPath('message', 'Pixelforge pricing is unavailable right now, so new generations are paused. Please try again shortly.');
});

it('rejects options Pixelforge does not offer', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('generations.estimate'), ['prompt' => 'x', 'size' => '640x480', 'quality' => 'high'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('size');
});

it('flags an uploaded image whose link has expired, so the form shows it before submitting', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse())]);
    config()->set('app.reference_uploads', true);
    $user = User::factory()->create();
    $url = Images::uploadAs($this, $user);
    $this->travel(25)->hours();

    $this->actingAs($user)->postJson(route('generations.estimate'), [...workedExample(), 'reference_images' => [$url]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reference_images.0' => 'This uploaded image has expired. Upload it again.']);
});
