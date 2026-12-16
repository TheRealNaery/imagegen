<?php

use App\Generations\GenerationStateMachine;
use App\Generations\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\ReferenceUpload;
use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use App\References\ReferenceLink;
use App\References\StoreReferenceUpload;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\Images;
use Tests\Fixtures\Pixelforge;

// What the form's upload request asks for: a JSON answer, errors included.
$asJson = ['Accept' => 'application/json'];

beforeEach(function () {
    config()->set('services.pixelforge.api_key', 'pf_test_key');
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
    config()->set('app.reference_uploads', true);
});

it('stores a re-saved copy, no bigger than 2048 pixels, and returns a link signed for 24 hours', function () use ($asJson) {
    $this->freezeTime();
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->post(route('references.store'), ['image' => Images::upload(Images::png(3000, 1500), 'wide.png')], $asJson)
        ->assertCreated()
        ->assertJson(['width' => 2048, 'height' => 1024, 'expires_at' => now()->addDay()->toIso8601String()]);

    $upload = ReferenceUpload::sole();
    expect($upload->user_id)->toBe($user->id)
        ->and([$upload->width, $upload->height])->toBe([2048, 1024])
        ->and(substr(base64_decode($upload->data), 8, 4))->toBe('WEBP');

    $link = parse_url($response->json('url'));
    parse_str($link['query'], $query);
    expect($link['path'])->toBe("/references/{$upload->ulid}")
        ->and((int) $query['expires'])->toBe(now()->addDay()->getTimestamp())
        ->and($query)->toHaveKey('signature');
});

it('drops hidden metadata, and turns a phone photo the right way up first', function () use ($asJson) {
    $this->actingAs(User::factory()->create())
        ->post(route('references.store'), ['image' => Images::upload(Images::sidewaysPhoto('Secret Street 12'), 'portrait.jpg')], $asJson)
        ->assertCreated();

    $upload = ReferenceUpload::sole();
    $webp = base64_decode($upload->data);
    expect([$upload->width, $upload->height])->toBe([20, 40])
        ->and($webp)->not->toContain('Exif')
        ->and($webp)->not->toContain('Secret Street');

    // Turned clockwise: what was on the left is now at the top.
    $image = imagecreatefromstring($webp);
    $top = imagecolorsforindex($image, imagecolorat($image, 10, 5));
    $bottom = imagecolorsforindex($image, imagecolorat($image, 10, 34));
    expect($top['red'])->toBeGreaterThan(200)->and($top['blue'])->toBeLessThan(80)
        ->and($bottom['blue'])->toBeGreaterThan(200)->and($bottom['red'])->toBeLessThan(80);
});

it('refuses files it cannot use, and stores nothing', function (Closure $file) use ($asJson) {
    $this->actingAs(User::factory()->create())
        ->post(route('references.store'), ['image' => $file()], $asJson)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('image');

    expect(ReferenceUpload::count())->toBe(0);
})->with([
    'an SVG, which can carry scripts' => fn () => Images::upload('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'logo.svg'),
    'a PDF' => fn () => Images::upload("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF", 'brief.pdf'),
    'text named .jpg' => fn () => Images::upload('just some text', 'photo.jpg'),
    'a GIF' => fn () => Images::upload(Images::gif(), 'loop.gif'),
    'more than 5 MB' => fn () => Images::upload(Images::png(10, 10).str_repeat("\0", 5 * 1024 * 1024), 'huge.png'),
    'wider than 4096 pixels' => fn () => Images::upload(Images::png(4097, 8), 'panorama.png'),
]);

it('serves the image to anyone with the link, privately and not for search engines', function () {
    $url = Images::uploadAs($this, User::factory()->create());
    $this->app['auth']->forgetGuards();

    $response = $this->get($url)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Robots-Tag', 'noindex');

    $this->assertGuest();
    expect($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->getContent())->toBe(base64_decode(ReferenceUpload::sole()->data));
});

it('refuses a changed or expired link, and answers 404 once the image is gone', function () {
    $user = User::factory()->create();
    $url = Images::uploadAs($this, $user);

    $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();
    $this->travel(24)->hours();
    $this->travel(1)->minutes();
    $this->get($url)->assertForbidden();

    $this->travelBack();
    $gone = Images::uploadAs($this, $user);
    ReferenceUpload::query()->latest('id')->firstOrFail()->delete();
    $this->get($gone)->assertNotFound();
});

it('checks the signature before it reads the image', function () {
    $url = Images::uploadAs($this, User::factory()->create());
    $this->app['auth']->forgetGuards();
    $read = 0;
    DB::listen(function (QueryExecuted $query) use (&$read) {
        $read += str_contains($query->sql, 'reference_uploads') ? 1 : 0;
    });

    $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();

    expect($read)->toBe(0);
});

it('limits each visitor to 60 image requests a minute', function () {
    $url = Images::uploadAs($this, User::factory()->create());
    $this->app['auth']->forgetGuards();

    foreach (range(1, 60) as $ignored) {
        $this->get($url)->assertOk();
    }

    $this->get($url)->assertTooManyRequests();
});

it('decodes one image at a time, and asks a waiting upload to try again', function () use ($asJson) {
    // The largest image allowed takes about 112 MB to decode: in parallel they would add
    // up past the container's memory.
    $this->app->instance(StoreReferenceUpload::class, new StoreReferenceUpload(decodeWaitSeconds: 0));
    $busy = Cache::lock('reference-uploads:decode', 30);
    expect($busy->get())->toBeTrue();

    $this->actingAs(User::factory()->create())
        ->post(route('references.store'), ['image' => Images::upload(Images::png(16, 16), 'style.png')], $asJson)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['image' => 'Lots of images are being uploaded right now. Try again in a moment.']);
    expect(ReferenceUpload::count())->toBe(0);

    $busy->release();
});

it('recognises its own links however the host is spelled', function () {
    $url = Images::uploadAs($this, User::factory()->create());
    $this->travel(25)->hours();

    expect(ReferenceLink::isDead($url))->toBeTrue()
        ->and(ReferenceLink::isDead(str_replace('://localhost', '://LOCALHOST', $url)))->toBeTrue()
        ->and(ReferenceLink::isDead(str_replace('://localhost', '://localhost.', $url)))->toBeTrue()
        ->and(ReferenceLink::isDead('https://example.com/references/'.ReferenceUpload::sole()->ulid))->toBeFalse();
});

it('prices and submits an uploaded link like a pasted URL', function () {
    Queue::fake();
    Http::fake([
        'pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse()),
        'pixelforge.test/v1/generations' => Http::response(Pixelforge::generation('queued'), 202),
    ]);
    $user = User::factory()->withBalance(1_000_000_000)->create();
    $url = Images::uploadAs($this, $user);
    $input = ['prompt' => 'A red kite over the paddy fields', 'size' => '1024x1024', 'quality' => 'medium', 'reference_images' => [$url]];

    $this->actingAs($user)->postJson(route('generations.estimate'), $input)
        ->assertOk()
        ->assertJsonPath('tokens.max.input_image_tokens', 765);
    $this->actingAs($user)->post(route('generations.store'), $input)->assertSessionHasNoErrors();

    $generation = Generation::sole();
    expect($generation->reference_images)->toBe([$url]);

    (new SubmitGenerationToPixelforge($generation->id))->withFakeQueueInteractions()
        ->handle(app(PixelforgeClient::class), app(GenerationStateMachine::class));
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/generations')
        && $request['reference_images'] === [$url]);
});

it('sends the same payload when it resends after the upload has expired and been removed', function () {
    // Pixelforge refuses a changed body under the same Idempotency-Key, so a resend must
    // never re-check or re-sign the link: only the form checks that it still works.
    $user = User::factory()->create();
    $url = Images::uploadAs($this, $user);
    $generation = Generation::factory()->for($user)->create([
        'reference_images' => [$url],
        'status' => GenerationStatus::Pending,
        'submit_outcome_unknown' => true,
        'submit_attempts' => 1,
    ]);

    $this->travel(2)->days();
    $this->artisan('model:prune', ['--model' => [ReferenceUpload::class]])->assertSuccessful();
    expect(ReferenceUpload::count())->toBe(0);

    Http::fake(['pixelforge.test/v1/generations' => Http::response(Pixelforge::generation('queued'), 202)]);
    (new SubmitGenerationToPixelforge($generation->id))->withFakeQueueInteractions()
        ->handle(app(PixelforgeClient::class), app(GenerationStateMachine::class));

    Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', $generation->ulid)
        && $request['reference_images'] === [$url]);
    expect($generation->fresh()->status)->toBe(GenerationStatus::Queued);
});

it('refuses an expired upload at submit, before holding any credits', function () {
    $user = User::factory()->withBalance(1_000_000_000)->create();
    $url = Images::uploadAs($this, $user);
    $this->travel(25)->hours();

    $this->actingAs($user)->from(route('dashboard'))
        ->post(route('generations.store'), [
            'prompt' => 'A red kite over the paddy fields',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => ['https://example.com/style.png', $url],
        ])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasErrors(['reference_images.1' => 'This uploaded image has expired. Upload it again.'])
        ->assertSessionDoesntHaveErrors('reference_images.0');

    expect(Generation::count())->toBe(0);
});

it('caps uploads at 30 a day for each user, and in total', function () use ($asJson) {
    $user = User::factory()->create();
    ReferenceUpload::factory()->for($user)->count(StoreReferenceUpload::PER_USER_PER_DAY)->create();
    $upload = fn () => $this->actingAs($user)
        ->post(route('references.store'), ['image' => Images::upload(Images::png(16, 16), 'style.png')], $asJson);

    $upload()->assertUnprocessable()
        ->assertJsonValidationErrors(['image' => "You've uploaded 30 images today. Paste a link instead, or try again tomorrow."]);

    // Uploads more than a day old no longer count.
    ReferenceUpload::query()->update(['created_at' => now()->subDay()->subMinute()]);
    $upload()->assertCreated();

    $this->app->instance(StoreReferenceUpload::class, new StoreReferenceUpload(maxStoredBytes: 10));
    $upload()->assertUnprocessable()
        ->assertJsonValidationErrors(['image' => 'Uploads are full right now. Paste a link to the image instead.']);
});

it('gives each account 20 MB of uploads a day, so a few accounts cannot fill the storage', function () use ($asJson) {
    $this->app->instance(StoreReferenceUpload::class, new StoreReferenceUpload(perUserStoredBytes: 2_000_000));
    $user = User::factory()->create();
    ReferenceUpload::factory()->for($user)->create(['data' => str_repeat('A', 2_000_000)]);
    $upload = fn (User $as) => $this->actingAs($as)
        ->post(route('references.store'), ['image' => Images::upload(Images::png(16, 16), 'style.png')], $asJson);

    $upload($user)->assertUnprocessable()
        ->assertJsonValidationErrors(['image' => "You've used your 2 MB of uploads for today. Paste a link instead, or try again tomorrow."]);
    $upload(User::factory()->create())->assertCreated();

    // Uploads more than a day old no longer count.
    ReferenceUpload::query()->where('user_id', $user->id)->update(['created_at' => now()->subDay()->subMinute()]);
    $upload($user)->assertCreated();
});

it('counts the new image itself against the budget', function () use ($asJson) {
    $this->app->instance(StoreReferenceUpload::class, new StoreReferenceUpload(perUserStoredBytes: 2_000_000));
    $user = User::factory()->create();
    // Ten bytes under: the check before decoding lets it through, the one after refuses it.
    ReferenceUpload::factory()->for($user)->create(['data' => str_repeat('A', 1_999_990)]);

    $this->actingAs($user)
        ->post(route('references.store'), ['image' => Images::upload(Images::png(16, 16), 'style.png')], $asJson)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['image' => "You've used your 2 MB of uploads for today. Paste a link instead, or try again tomorrow."]);
    expect(ReferenceUpload::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('can be switched off, leaving pasted links working', function () use ($asJson) {
    $user = User::factory()->withBalance(1_000_000_000)->create();
    $url = Images::uploadAs($this, $user);
    config()->set('app.reference_uploads', false);

    $this->actingAs($user)
        ->post(route('references.store'), ['image' => Images::upload(Images::png(16, 16), 'style.png')], $asJson)
        ->assertNotFound();
    $this->get($url)->assertNotFound();
    $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('options.uploads_enabled', false));

    Http::fake(['pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse())]);
    $this->actingAs($user)->postJson(route('generations.estimate'), [
        'prompt' => 'A red kite', 'size' => '1024x1024', 'quality' => 'medium',
        'reference_images' => ['https://example.com/style.png'],
    ])->assertOk()->assertJsonPath('tokens.max.input_image_tokens', 765);
});

it('tells the page when uploads are on, and their limits', function () {
    $this->actingAs(User::factory()->create())->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('options.uploads_enabled', true)
            ->where('options.max_upload_megabytes', 5));
});

it('needs a signed-in user', function () {
    $this->post(route('references.store'), ['image' => Images::upload(Images::png(16, 16), 'style.png')])
        ->assertRedirect(route('login'));

    expect(ReferenceUpload::count())->toBe(0);
});

it('needs a confirmed email, like the rest of the app', function () use ($asJson) {
    $this->actingAs(User::factory()->unverified()->create())
        ->post(route('references.store'), ['image' => Images::upload(Images::png(16, 16), 'style.png')], $asJson)
        ->assertForbidden();

    expect(ReferenceUpload::count())->toBe(0);
});
