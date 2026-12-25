<?php

declare(strict_types=1);

use Heptapod\Http\Controllers\OAuth\AuthorizationController;
use Heptapod\Http\Controllers\OAuth\TokenController;
use Heptapod\Http\Middleware\AuthenticateMcp;
use Heptapod\Http\Middleware\LoadConsentAsPage;
use Heptapod\Http\Middleware\RequireApiToken;
use Heptapod\Mcp\HeptapodServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

// laravel/mcp loads this file. Switched off, every path here answers like an unknown one (InstanceFeature::Mcp->gatedPaths()).
// The route names passport.* are the ones laravel/mcp looks up for its metadata and its framing headers.
Route::middleware(['web', 'auth', 'verified', LoadConsentAsPage::class])->get('oauth/authorize', [AuthorizationController::class, 'show'])->name('passport.authorizations.authorize');
Route::middleware(['web', 'auth', 'verified'])->group(static function (): void {
    Route::post('oauth/authorize', [AuthorizationController::class, 'store'])->name('passport.authorizations.approve');
    Route::delete('oauth/authorize', [AuthorizationController::class, 'destroy'])->name('passport.authorizations.deny');
});
Route::post('oauth/token', TokenController::class)->middleware('throttle:oauth-token')->name('passport.token');
Route::post('oauth/register', OAuthRegisterController::class)->middleware('throttle:oauth-register')->name('mcp.oauth.register');
Mcp::oauthRoutes(registration: false);

// The api entry throttle bounds every message. A tool call is one request of its API route, which counts it in the api limit.
Mcp::web('api/mcp', HeptapodServer::class)->middleware([AuthenticateMcp::class, RequireApiToken::class]);
