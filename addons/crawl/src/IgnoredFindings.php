<?php

declare(strict_types=1);

namespace Heptapod\Addons\Crawl;

use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\SiteCheckSettingsReader;
use Illuminate\Database\Query\Builder;

/** The findings a site's current list of ignored URLs hides, for the check page and the findings API alike. */
final readonly class IgnoredFindings
{
    public function __construct(private SiteCheckSettingsReader $settingsReader) {}

    public function whitelist(int $siteId): ?CrawlWhitelist
    {
        $settings = $this->settingsReader->read($siteId, CheckKey::BrokenLinks);
        /** @var list<string> $entries */
        $entries = $settings->config['whitelisted_urls'] ?? [];

        return $entries === [] ? null : new CrawlWhitelist(CrawlWhitelist::redact($entries, $settings->crawlerSecrets ?? [], $settings->siteUrl ?? ''));
    }

    /**
     * Ignored URLs cover every reported class: broken, unchecked and not verifiable.
     *
     * @param  Builder  $findings  rows of crawl_findings, one snapshot's
     * @param  literal-string  $legacy
     * @return array<int, string> finding ID => what matched it, an exact entry or a pattern
     */
    public function among(Builder $findings, ?CrawlWhitelist $whitelist, string $legacy): array
    {
        $ignored = [];
        if ($whitelist instanceof CrawlWhitelist) {
            foreach ((clone $findings)->select(['id', 'crawled_url'])->addSelect(LinkClassificationPolicy::labelSql($legacy))->cursor() as $row) {
                /** @var \stdClass&object{id: int, crawled_url: string, error_message: string|null} $row */
                if ($row->error_message !== 'invalid URL' && ($kind = $whitelist->match($row->crawled_url)) !== null) {
                    $ignored[$row->id] = $kind;
                }
            }
        }

        return $ignored;
    }
}
