<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Pixelforge;

// Laravel's unnamed throttle keys only on the user, so limits on different routes would
// share one count: typing a prompt (an estimate per pause) would use up Generate.
it('keeps each route\'s limit to itself, so estimating while typing never blocks Generate or Credits', function () {
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse())]);
    Queue::fake();
    $user = User::factory()->withBalance(1_000_000_000)->create();
    $input = ['prompt' => 'A red kite over the paddy fields', 'size' => '1024x1024', 'quality' => 'medium', 'reference_images' => []];

    foreach (range(1, 25) as $ignored) {
        $this->actingAs($user)->postJson(route('generations.estimate'), $input)->assertOk();
    }

    $this->actingAs($user)->post(route('generations.store'), $input)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard'));
    $this->actingAs($user)->post(route('credits.store'), ['pack' => 5])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
});
