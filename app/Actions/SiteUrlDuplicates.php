<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class SiteUrlDuplicates
{
    public function __construct(private NormaliseSiteUrl $normalise, private SitePolicy $policy) {}

    public function find(string $url, ?int $exceptId = null): ?Site
    {
        return Site::query()->where('id', '!=', $exceptId ?? 0)->where('url_key', $this->normalise->key($url))->first();
    }

    public function visible(Site $site): bool
    {
        $user = Auth::user();

        return $user instanceof User && $this->policy->view($user, $site)->allowed();
    }

    public function message(Site $site): string
    {
        return $this->visible($site) ? __('sites.url_duplicate_named', ['name' => $site->displayName()]) : __('sites.url_duplicate');
    }

    public function warning(string $url, ?int $exceptId = null): ?Site
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        $apex = preg_replace('/^www\./', '', (string) $host);
        foreach ($this->policy->visibleSites($user, includeArchived: true)->where('id', '!=', $exceptId ?? 0)->lazyById(500) as $site) {
            try {
                $other = $this->normalise->__invoke($site->url);
            } catch (ValidationException) {
                continue;
            }
            $otherHost = parse_url($other, PHP_URL_HOST);
            if ($host === $otherHost || ($apex === preg_replace('/^www\./', '', (string) $otherHost)
                && parse_url($url, PHP_URL_PATH) === parse_url($other, PHP_URL_PATH)
                && parse_url($url, PHP_URL_QUERY) === parse_url($other, PHP_URL_QUERY)
                && parse_url($url, PHP_URL_PORT) === parse_url($other, PHP_URL_PORT))) {
                return $site;
            }
        }

        return null;
    }
}
