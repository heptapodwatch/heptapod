<?php

declare(strict_types=1);

$bounded = static function (string $name, int $default, int $max): int {
    $value = filter_var(env($name, $default), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
    if ($value === false) {
        throw new InvalidArgumentException($name.' must be an integer from 1 to '.$max.'.');
    }

    return $value;
};

// Totals per run. A single sitemap file may always be as large as the sitemap protocol allows (SitemapDocumentReader).
return [
    'max_urls' => $bounded('HEPTAPOD_SITEMAP_MAX_URLS', 50000, 1000000),
    'max_sitemaps' => $bounded('HEPTAPOD_SITEMAP_MAX_SITEMAPS', 100, 50000),
    'max_depth' => 5,
    'max_total_xml_bytes' => $bounded('HEPTAPOD_SITEMAP_MAX_TOTAL_XML_MB', 100, 4096) * 1024 * 1024,
    'max_total_url_bytes' => $bounded('HEPTAPOD_SITEMAP_MAX_TOTAL_URL_MB', 16, 1024) * 1024 * 1024,
];
