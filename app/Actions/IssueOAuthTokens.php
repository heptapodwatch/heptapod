<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Exchanges a code or a refresh token as one unit: ConnectionLock holds its row until everything is stored, and a failure
 * in between leaves the app with the login it had.
 */
final class IssueOAuthTokens
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $issue
     * @return TResult
     */
    public function __invoke(Closure $issue): mixed
    {
        return DB::transaction($issue);
    }
}
