<?php

declare(strict_types=1);

$positive = static function (string $name, int $default): int {
    $value = filter_var(env($name, $default), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($value === false) {
        throw new InvalidArgumentException($name.' must be a positive integer.');
    }

    return $value;
};

// Totals per run. A single sitemap file may always be as large as the sitemap protocol allows (SitemapDocumentReader).
return [
    'max_urls' => $positive('HEPTAPOD_SITEMAP_MAX_URLS', 50000),
    'max_sitemaps' => $positive('HEPTAPOD_SITEMAP_MAX_SITEMAPS', 100),
    'max_depth' => 5,
    'max_total_xml_bytes' => $positive('HEPTAPOD_SITEMAP_MAX_TOTAL_XML_MB', 100) * 1024 * 1024,
    'max_total_url_bytes' => $positive('HEPTAPOD_SITEMAP_MAX_TOTAL_URL_MB', 16) * 1024 * 1024,
];
