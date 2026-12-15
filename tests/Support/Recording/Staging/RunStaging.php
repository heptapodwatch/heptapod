<?php

declare(strict_types=1);

namespace Tests\Support\Recording\Staging;

use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\RunReference;

/**
 * A check type's addon datasets as the engine writes them: stage() during the attempt, keyed by run id and claim token;
 * finalize() inside the recording transaction once the run is accepted. Absent staging is a valid no-op, and a repeat for
 * the same run and token changes nothing.
 */
interface RunStaging
{
    public const array Types = [
        CheckKey::ApplicationHealth->value => ApplicationHealthStaging::class,
        CheckKey::CertificateHealth->value => CertificateHealthStaging::class,
        CheckKey::BrokenLinks->value => CrawlStaging::class,
        CheckKey::MixedContent->value => CrawlStaging::class,
        CheckKey::Cron->value => CronStaging::class,
        CheckKey::Dns->value => DnsStaging::class,
        CheckKey::Domain->value => DomainStaging::class,
        CheckKey::Lighthouse->value => LighthouseStaging::class,
        CheckKey::Sitemap->value => SitemapStaging::class,
    ];

    /** @param list<array<string, mixed>> $rows */
    public function stage(CheckContext $context, string $dataset, array $rows): void;

    public function finalize(RunReference $run, string $claimToken): void;
}
