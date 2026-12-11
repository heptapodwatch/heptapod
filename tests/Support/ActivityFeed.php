<?php

declare(strict_types=1);

use Heptapod\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;

/**
 * GET /api/activity as $user (by default the signed-in user), newest first: the cross-site event feed that stays after the
 * Activity page was cut. Each row is a group head: `event_id`, `event_type`, `display_headline` (the presenter's message)
 * and the API's other fields. ApiTestCase validates against the pinned Oh Dear spec, which has no activity endpoint;
 * the kernel is called directly.
 *
 * @return list<array<string, mixed>>
 */
function activityFeed(?User $user = null, string $query = '?days=90&limit=100'): array
{
    $user ??= auth()->user();
    if (! $user instanceof User) {
        throw new LogicException('The activity feed needs a user.');
    }
    // One token per user, so repeated reads in one test act as the same client.
    static $tokens = new WeakMap;
    $token = $tokens[$user] ??= $user->createToken('activity', ['activity:read'])->plainTextToken;
    $web = auth()->guard('web')->user();
    app('auth')->forgetGuards();
    $response = app(HttpKernel::class)->handle(Request::create('/api/activity'.$query, server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json']));
    app('auth')->forgetGuards();
    if ($web !== null) {
        auth()->guard('web')->setUser($web);
    }
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());
    $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

    return array_map(static fn (array $row): array => ['event_id' => (int) substr($row['latest_event_ref'], strlen('event:')), ...$row], $body['data']);
}
