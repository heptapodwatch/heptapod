<?php

declare(strict_types=1);

namespace Heptapod\Addons\Sitemap;

use XMLReader;

final readonly class SitemapDocumentReader
{
    /** The sitemaps.org maximum per sitemap file: 50 MB uncompressed. */
    public const int MaxBytes = 52_428_800;

    /** The sitemaps.org maximum of URLs per sitemap file, and of sitemaps per index. */
    public const int MaxEntries = 50_000;

    /** Location text kept per entry; anything longer is an over-long URL (2,048 bytes) either way, so its tail is never needed. */
    private const int MaxLocationBytes = 8192;

    /**
     * The XML of a fetched sitemap file: a bare gzip file is decoded here, so every file is measured as decoded XML.
     * Null when it is larger than the check reads per file.
     */
    public function decode(string $body): string|SitemapXmlProblem|null
    {
        if (strlen($body) > self::MaxBytes) {
            return null;
        }
        // A bare .xml.gz file is not HTTP Content-Encoding; only file-format decoding belongs here.
        if (! str_starts_with($body, "\x1f\x8b")) {
            return $body;
        }
        $inflater = inflate_init(ZLIB_ENCODING_GZIP);
        if ($inflater === false) {
            throw new \RuntimeException('Cannot initialise gzip inflater.');
        }
        $xml = '';
        for ($offset = 0, $length = strlen($body); $offset < $length; $offset += 1024) {
            $chunk = @inflate_add($inflater, substr($body, $offset, 1024), $offset + 1024 >= $length ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
            if ($chunk === false) {
                return new SitemapXmlProblem(SitemapXmlReason::Gzip);
            }
            if (strlen($xml) + strlen($chunk) > self::MaxBytes) {
                return null;
            }
            $xml .= $chunk;
        }

        return inflate_get_status($inflater) === ZLIB_STREAM_END ? $xml : new SitemapXmlProblem(SitemapXmlReason::Gzip);
    }

    /**
     * Steps through the document without building it: per entry only its location text is kept (the XML parser bounds one
     * text node to 10 MB), and a later pass finds the line of a rejected element.
     */
    public function parse(string $xml): SitemapDocument|SitemapXmlProblem
    {
        if (trim($xml) === '') {
            return new SitemapXmlProblem(SitemapXmlReason::EmptyBody);
        }
        // Detect common HTML error pages before parsing or rejecting their DOCTYPE; a leading XML declaration or comments may precede the markup.
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*(?:<\?xml[^>]*\?>\s*)?(?:<!--.*?-->\s*)*(?:<!doctype\s+html\b|<html\b)/is', $xml) === 1) {
            return new SitemapXmlProblem(SitemapXmlReason::Html);
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            // Without LIBXML_NOENT or DTD loading, entities stay unexpanded and nothing is fetched.
            $reader = XMLReader::fromString($xml, flags: LIBXML_NONET | LIBXML_BIGLINES);
            /** @var array{reason: SitemapXmlReason, line?: int, child?: int, location?: bool, element?: string}|null $problem The line, or the root child (or its location) whose line a second pass finds. */
            $problem = null;
            $rootNamespace = '';
            $itemName = null;
            $children = 0;
            $entryCount = 0;
            $locations = [];
            $cutLocations = [];
            $rootClosed = false;
            $moved = $reader->read();
            while ($moved) {
                $rootClosed = $rootClosed || ($reader->depth === 0 && ($reader->nodeType === XMLReader::END_ELEMENT || $reader->isEmptyElement));
                // After the first structural problem, keep reading: a later syntax error takes precedence, as in a full parse.
                if ($problem !== null || ! in_array($reader->nodeType, [XMLReader::ELEMENT, XMLReader::DOC_TYPE], true)) {
                    $moved = $reader->read();

                    continue;
                }
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return new SitemapXmlProblem(SitemapXmlReason::DocumentType, $this->lineOf($xml, '<!DOCTYPE'));
                }
                if ($reader->depth === 0) {
                    $rootNamespace = $reader->namespaceURI;
                    $line = $this->lineOf($xml, '<'.$reader->name);
                    if (! in_array($reader->localName, ['urlset', 'sitemapindex'], true)) {
                        $problem = $reader->localName === 'html' ? ['reason' => SitemapXmlReason::Html, 'line' => $line]
                            : ['reason' => SitemapXmlReason::Root, 'line' => $line, 'element' => $reader->name];
                    } elseif (! in_array($rootNamespace, ['', 'http://www.sitemaps.org/schemas/sitemap/0.9'], true)) {
                        $problem = ['reason' => SitemapXmlReason::Namespace, 'line' => $line];
                    }
                    $itemName = $reader->localName === 'urlset' ? 'url' : 'sitemap';
                    $moved = $reader->read();

                    continue;
                }
                // Root children only: entries and extension elements are consumed as whole subtrees.
                $children++;
                if ($reader->namespaceURI !== $rootNamespace) {
                    // Extension namespaces are metadata, never sitemap documents or page locations.
                    $moved = $reader->next();

                    continue;
                }
                if ($reader->localName !== $itemName) {
                    $problem = ['reason' => SitemapXmlReason::Child, 'child' => $children, 'element' => $reader->name];

                    continue;
                }
                if (++$entryCount > self::MaxEntries) {
                    return new SitemapXmlProblem(SitemapXmlReason::TooManyEntries, $this->childLine($xml, $children));
                }
                $location = $this->entryLocation($reader, $rootNamespace);
                if ($location === null) {
                    break;
                }
                if (is_array($location)) {
                    $cutLocations[] = $location['cut'];
                } elseif (is_string($location)) {
                    $locations[$location] ??= $location;
                } else {
                    $problem = ['reason' => $location, 'child' => $children, 'location' => $location === SitemapXmlReason::InvalidLocation];
                }
                $moved = $reader->read();
            }
            $errors = libxml_get_errors();
            if ($errors !== []) {
                $error = $errors[0];

                return new SitemapXmlProblem(match (true) {
                    // A stream that ends inside an element reports "extra content" (5) where a full parse reports 77.
                    $error->code === 77, $error->code === 5 && ! $rootClosed => SitemapXmlReason::TagNotClosed,
                    $error->code === 76 => SitemapXmlReason::MismatchedTag,
                    // 9 is "Input is not proper UTF-8" (e.g. a Latin-1 byte in a UTF-8 document).
                    in_array($error->code, [9, 31, 32, 81], true) => SitemapXmlReason::InvalidEncoding,
                    default => SitemapXmlReason::Syntax,
                }, $error->line);
            }
            if ($problem !== null) {
                return new SitemapXmlProblem($problem['reason'], $problem['line'] ?? $this->childLine($xml, $problem['child'] ?? 1, $problem['location'] ?? false), $problem['element'] ?? null);
            }
            if ($itemName === null) {
                return new SitemapXmlProblem(SitemapXmlReason::Syntax);
            }

            return new SitemapDocument($itemName === 'sitemap', array_values($locations), $cutLocations);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Steps to the end of the entry the reader is on and returns its one direct location, the reason it has none, or null
     * when the document breaks off inside it. The location text is read node by node and kept up to MaxLocationBytes;
     * a location longer than that comes back as its cut text.
     *
     * @return string|SitemapXmlReason|array{cut: string}|null
     */
    private function entryLocation(XMLReader $reader, string $namespace): string|SitemapXmlReason|array|null
    {
        if ($reader->isEmptyElement) {
            return SitemapXmlReason::MissingLocation;
        }
        $entryDepth = $reader->depth;
        $count = 0;
        $direct = false;
        $url = '';
        $truncated = false;
        $locationDepth = null;
        $moved = $reader->read();
        while ($moved && $reader->depth > $entryDepth) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->namespaceURI !== $namespace) {
                // Extension elements are metadata, also inside a location.
                $moved = $reader->next();

                continue;
            }
            if ($locationDepth !== null && $reader->depth <= $locationDepth) {
                $locationDepth = null;
            }
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'loc' && $locationDepth === null && ++$count === 1) {
                $direct = $reader->depth === $entryDepth + 1;
                $locationDepth = $reader->isEmptyElement ? null : $reader->depth;
            } elseif ($locationDepth !== null && $count === 1 && ! $truncated && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $url = $url === '' ? ltrim($reader->value) : $url.$reader->value;
                $truncated = strlen($url) > self::MaxLocationBytes;
                $url = substr($url, 0, self::MaxLocationBytes);
            }
            $moved = $reader->read();
        }
        if (! $moved) {
            return null;
        }
        if ($count !== 1 || ! $direct) {
            return $count > 1 ? SitemapXmlReason::DuplicateLocation : SitemapXmlReason::MissingLocation;
        }
        if ($truncated) {
            // Kept as cut, never trimmed or parsed: past MaxLocationBytes it is an over-long URL, not a shorter URL hidden in its prefix.
            return ['cut' => $url];
        }
        $url = rtrim($url);
        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return SitemapXmlReason::InvalidLocation;
        }

        return $url;
    }

    /** The streaming reader has no line numbers; a second streaming pass gives the line of the n-th root child or of its location. */
    private function childLine(string $xml, int $index, bool $location = false): int
    {
        $parser = xml_parser_create();
        xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);
        $depth = 0;
        $seen = 0;
        $line = null;
        xml_set_element_handler($parser, static function (\XMLParser $parser, string $name) use (&$depth, &$seen, &$line, $index, $location): void {
            $depth++;
            $seen += $depth === 2 ? 1 : 0;
            $local = substr($name, (int) strrpos(':'.$name, ':'));
            if ($line === null && $seen === $index && ($location ? $depth === 3 && $local === 'loc' : $depth === 2)) {
                $line = xml_get_current_line_number($parser);
            }
        }, static function () use (&$depth): void {
            $depth--;
        });
        for ($offset = 0, $length = strlen($xml); $offset < $length && $line === null && $seen <= $index; $offset += 65536) {
            if (xml_parse($parser, substr($xml, $offset, 65536), $offset + 65536 >= $length) !== 1) {
                break;
            }
        }

        return max(1, $line ?? 1);
    }

    /** A streamed root or document type declaration has no node line; its first occurrence in the source gives it. */
    private function lineOf(string $xml, string $needle): int
    {
        $position = stripos($xml, $needle);

        return $position === false ? 1 : substr_count($xml, "\n", 0, $position) + 1;
    }
}
