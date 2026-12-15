<?php

declare(strict_types=1);

namespace Heptapod\Http;

use Heptapod\Models\Deploy;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;
use Illuminate\Validation\ValidationException;

/** What the deploy API controllers share: the site a request names, and a deploy as they return it. */
final readonly class DeployApi
{
    /** The lower-case host of sites.url: after the scheme and any credentials, before a port, path, query or fragment. */
    private const string HostSql = "lower(substring(sites.url from '^[A-Za-z][A-Za-z0-9+.-]*://(?:[^/@?#]*@)?([^/:?#]+)'))";

    public function __construct(private SitePolicy $sites) {}

    /**
     * The site among those the token can see: a monitor ID, or a host name that exactly one of them has. A hidden site
     * fails like a missing one.
     */
    public function site(User $user, string $site): Site
    {
        $visible = $this->sites->visibleSites($user, includeArchived: true);
        if (ctype_digit($site)) {
            $visible->getQuery()->where('sites.id', (int) $site);
        } else {
            $visible->getQuery()->whereRaw(self::HostSql.' = ?', [rtrim(mb_strtolower($site), '.')]);
        }
        $visible->getQuery()->limit(2);
        $matches = $visible->get();
        if ($matches->count() !== 1) {
            throw ValidationException::withMessages(['site' => __($matches->isEmpty() ? 'deploys.site_not_found' : 'deploys.site_ambiguous')]);
        }

        return $matches->firstOrFail();
    }

    /** @return array<string, mixed> the Deploy component of DeploysApiDocument */
    public static function body(Deploy $deploy): array
    {
        return ['id' => $deploy->id, 'monitor_id' => $deploy->site_id, 'started_at' => $deploy->started_at->utc()->toIso8601String(),
            'finished_at' => $deploy->finished_at?->utc()->toIso8601String(), 'grace_until' => $deploy->grace_until->utc()->toIso8601String(),
            'grace_minutes' => max(0, (int) ceil($deploy->started_at->diffInSeconds($deploy->grace_until) / 60)), 'ref' => $deploy->ref, 'message' => $deploy->message];
    }
}
