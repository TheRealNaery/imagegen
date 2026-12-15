<?php

// nginx buffers at most 4 KB of an upstream's headers by default (CapRover's
// proxy included) and answers 502 beyond that. Vite's preload Link header grows
// with every asset a page loads, so a full page must stay well under the limit.
it('keeps a full page\'s response headers well under the 4 KB proxy buffer', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
    expect(strlen((string) $response->headers))->toBeLessThan(3072);
});
