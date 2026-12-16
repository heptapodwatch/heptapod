<?php

declare(strict_types=1);

use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;

use function Amp\delay;

function waitForBrowserPath(PendingAwaitablePage|AwaitableWebpage $page, string $destination): void
{
    // Pest's Playwright waitForURL does not consume its request; blocking retry sleeps also starve the HTTP server.
    for ($attempt = 0; $attempt < 100; $attempt++) {
        if ($page->script('location.pathname') === $destination) {
            return;
        }
        delay(0.1);
    }
    expect($page->script('location.pathname'))->toBe($destination);
}
