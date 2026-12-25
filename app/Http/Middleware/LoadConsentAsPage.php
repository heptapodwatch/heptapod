<?php

declare(strict_types=1);

namespace Heptapod\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final readonly class LoadConsentAsPage
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // The sign-in pages follow the intended URL by XHR, but this route may answer with the app's own address.
        if ($request->header('X-Inertia') !== null) {
            return Inertia::location($request->fullUrl());
        }
        // Passport skips the consent of an app that still holds a token; asking every time is how its access changes.
        $request->query->set('prompt', 'consent');

        return $next($request);
    }
}
