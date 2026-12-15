<?php

declare(strict_types=1);

namespace Heptapod\Addons\Crawl;

use Uri\InvalidUriException;
use Uri\Rfc3986\Uri;
use Uri\WhatWg\Url;

final class BrowserUrl
{
    /** Only the comparison form is encoded; stored evidence keeps the redaction mask readable. */
    public static function comparableRedacted(string $url): string
    {
        return str_replace('[redacted]', '%5Bredacted%5D', $url);
    }

    public static function normalize(string $url, ?string $base = null): ?string
    {
        try {
            $parsed = new Url($url, $base === null ? null : new Url($base));
            if (! in_array($parsed->getScheme(), ['http', 'https'], true)) {
                return null;
            }

            // Evidence uses RFC 3986 URIs; WHATWG alone accepts malformed percent escapes.
            return new Uri($parsed->withFragment(null)->toAsciiString())->toRawString();
        } catch (InvalidUriException) {
            return null;
        }
    }
}
