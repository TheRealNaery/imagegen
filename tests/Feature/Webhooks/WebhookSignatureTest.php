<?php

use App\Models\WebhookEvent;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\Pixelforge;

const SIGNING_SECRET = 'whsec_test_secret';

beforeEach(function () {
    config()->set('services.pixelforge.webhook_secret', SIGNING_SECRET);
    $this->body = json_encode(Pixelforge::event('evt_sig_1', 'ping', []), JSON_THROW_ON_ERROR);
});

function postWebhook(string $body, ?string $signature): TestResponse
{
    $headers = ['Content-Type' => 'application/json', 'Pixelforge-Event-Id' => 'evt_sig_1'];

    if ($signature !== null) {
        $headers['Pixelforge-Signature'] = $signature;
    }

    return test()->call('POST', '/webhooks/pixelforge', [], [], [], test()->transformHeadersToServerVars($headers), $body);
}

it('accepts a correctly signed event', function () {
    postWebhook($this->body, Pixelforge::signature($this->body, SIGNING_SECRET))->assertOk();

    expect(WebhookEvent::find('evt_sig_1')?->outcome)->toBe(WebhookEvent::PING);
});

it('rejects an event with no signature and stores nothing', function () {
    postWebhook($this->body, null)->assertStatus(400);

    expect(WebhookEvent::count())->toBe(0);
});

it('rejects an event signed with another secret', function () {
    postWebhook($this->body, Pixelforge::signature($this->body, 'whsec_someone_else'))->assertStatus(400);

    expect(WebhookEvent::count())->toBe(0);
});

it('rejects a body that was changed after signing', function () {
    $signature = Pixelforge::signature($this->body, SIGNING_SECRET);
    $tampered = str_replace('ping', 'generation.succeeded', $this->body);

    postWebhook($tampered, $signature)->assertStatus(400);

    expect(WebhookEvent::count())->toBe(0);
});

it('rejects a replay whose signed timestamp is more than five minutes old', function () {
    postWebhook($this->body, Pixelforge::signature($this->body, SIGNING_SECRET, time() - 301))->assertStatus(400);

    expect(WebhookEvent::count())->toBe(0);
});

it('rejects a timestamp more than five minutes in the future', function () {
    postWebhook($this->body, Pixelforge::signature($this->body, SIGNING_SECRET, time() + 301))->assertStatus(400);
});

it('accepts a timestamp inside the five-minute window', function () {
    postWebhook($this->body, Pixelforge::signature($this->body, SIGNING_SECRET, time() - 290))->assertOk();
});

it('accepts the event if any of several v1 signatures matches, as during a secret rotation', function () {
    $timestamp = time();
    $good = hash_hmac('sha256', $timestamp.'.'.$this->body, SIGNING_SECRET);
    $header = "t={$timestamp},v1=".str_repeat('0', 64).",v1={$good}";

    postWebhook($this->body, $header)->assertOk();
});

it('rejects everything when no signing secret is configured', function () {
    config()->set('services.pixelforge.webhook_secret', null);

    postWebhook($this->body, Pixelforge::signature($this->body, ''))->assertStatus(400);
});

it('needs no CSRF token or session', function () {
    // The route lives outside the web group; this request carries no cookie or token.
    postWebhook($this->body, Pixelforge::signature($this->body, SIGNING_SECRET))
        ->assertOk()
        ->assertCookieMissing(config('session.cookie'));
});
