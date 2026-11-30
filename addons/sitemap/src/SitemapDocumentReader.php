<?php

declare(strict_types=1);

namespace Heptapod\Addons\Sitemap;

use DOMDocument;
use DOMElement;
use DOMXPath;
use XMLReader;

final readonly class SitemapDocumentReader
{
    /** The sitemaps.org maximum per sitemap file: 50 MB uncompressed. */
    public const int MaxBytes = 52_428_800;

    /** The sitemaps.org maximum of URLs per sitemap file, and of sitemaps per index. */
    public const int MaxEntries = 50_000;

    public function read(string $body): SitemapDocument|SitemapXmlProblem
    {
        $body = $this->xmlBody($body);

        return $body instanceof SitemapXmlProblem ? $body : $this->parse($body);
    }

    private function xmlBody(string $body): string|SitemapXmlProblem
    {
        if (strlen($body) > self::MaxBytes) {
            return new SitemapXmlProblem(SitemapXmlReason::TooLarge);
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
                return new SitemapXmlProblem(SitemapXmlReason::TooLarge);
            }
            $xml .= $chunk;
        }

        return inflate_get_status($inflater) === ZLIB_STREAM_END ? $xml : new SitemapXmlProblem(SitemapXmlReason::Gzip);
    }

    /** Streams the document so a protocol-size file never becomes a whole DOM; each entry is expanded and checked on its own. */
    private function parse(string $body): SitemapDocument|SitemapXmlProblem
    {
        if (trim($body) === '') {
            return new SitemapXmlProblem(SitemapXmlReason::EmptyBody);
        }
        // Detect common HTML error pages before parsing or rejecting their DOCTYPE; a leading XML declaration or comments may precede the markup.
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*(?:<\?xml[^>]*\?>\s*)?(?:<!--.*?-->\s*)*(?:<!doctype\s+html\b|<html\b)/is', $body) === 1) {
            return new SitemapXmlProblem(SitemapXmlReason::Html);
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            // Without LIBXML_NOENT or DTD loading, entities stay unexpanded and nothing is fetched.
            $reader = XMLReader::fromString($body, flags: LIBXML_NONET | LIBXML_BIGLINES);
            $entries = new DOMDocument;
            $problem = null;
            $rootNamespace = null;
            $itemName = null;
            $entryCount = 0;
            $locations = [];
            $rootClosed = false;
            $moved = $reader->read();
            while ($moved) {
                $rootClosed = $rootClosed || ($reader->depth === 0 && ($reader->nodeType === XMLReader::END_ELEMENT || $reader->isEmptyElement));
                // After the first structural problem, keep reading: a later syntax error takes precedence, as in a full parse.
                if ($problem instanceof SitemapXmlProblem || ! in_array($reader->nodeType, [XMLReader::ELEMENT, XMLReader::DOC_TYPE], true)) {
                    $moved = $reader->read();

                    continue;
                }
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return new SitemapXmlProblem(SitemapXmlReason::DocumentType, $this->lineOf($body, '<!DOCTYPE'));
                }
                if ($reader->depth === 0) {
                    $rootNamespace = $reader->namespaceURI;
                    $line = $this->lineOf($body, '<'.$reader->name);
                    if (! in_array($reader->localName, ['urlset', 'sitemapindex'], true)) {
                        $problem = $reader->localName === 'html'
                            ? new SitemapXmlProblem(SitemapXmlReason::Html, $line)
                            : new SitemapXmlProblem(SitemapXmlReason::Root, $line, $reader->name);
                    } elseif (! in_array($rootNamespace, ['', 'http://www.sitemaps.org/schemas/sitemap/0.9'], true)) {
                        $problem = new SitemapXmlProblem(SitemapXmlReason::Namespace, $line);
                    }
                    $itemName = $reader->localName === 'urlset' ? 'url' : 'sitemap';
                    $moved = $reader->read();

                    continue;
                }
                // Root children only: entries and extension elements are consumed as whole subtrees.
                $isExtension = $reader->namespaceURI !== $rootNamespace;
                if (! $isExtension) {
                    $entry = $reader->expand($entries);
                    if (! $entry instanceof DOMElement) {
                        break;
                    }
                    if ($reader->localName !== $itemName) {
                        $problem = new SitemapXmlProblem(SitemapXmlReason::Child, $entry->getLineNo(), $reader->name);

                        continue;
                    }
                    if (++$entryCount > self::MaxEntries) {
                        return new SitemapXmlProblem(SitemapXmlReason::TooManyEntries, $entry->getLineNo());
                    }
                    $location = $this->location($entry, $rootNamespace);
                    if ($location instanceof SitemapXmlProblem) {
                        $problem = $location;

                        continue;
                    }
                    $locations[$location] ??= $location;
                }
                $moved = $reader->next();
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
            if ($problem instanceof SitemapXmlProblem) {
                return $problem;
            }
            if ($itemName === null) {
                return new SitemapXmlProblem(SitemapXmlReason::Syntax);
            }

            return new SitemapDocument($itemName === 'sitemap', array_values($locations));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** The one direct location element of an entry; extension elements such as image locations do not count. */
    private function location(DOMElement $entry, string $namespace): string|SitemapXmlProblem
    {
        // Extension namespaces are metadata, never sitemap documents or page locations.
        $extensions = new DOMXPath($entry->ownerDocument ?? throw new \LogicException('Expanded entry needs a document.'))
            ->query('.//*[namespace-uri() != "'.$namespace.'"]', $entry);
        if ($extensions === false) {
            throw new \RuntimeException('Cannot select sitemap extension elements.');
        }
        foreach ($extensions as $extension) {
            /** @var DOMElement $extension */
            $extension->parentNode?->removeChild($extension);
        }
        $locations = $entry->getElementsByTagNameNS($namespace, 'loc');
        $location = $locations->item(0);
        if ($locations->length === 0) {
            return new SitemapXmlProblem(SitemapXmlReason::MissingLocation, $entry->getLineNo());
        }
        if ($locations->length > 1) {
            return new SitemapXmlProblem(SitemapXmlReason::DuplicateLocation, $entry->getLineNo());
        }
        if (! $location instanceof DOMElement || $location->parentNode !== $entry) {
            return new SitemapXmlProblem(SitemapXmlReason::MissingLocation, $entry->getLineNo());
        }
        $url = trim($location->textContent);
        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            // Even malformed URLs can contain credentials or tokens; retain only the line.
            return new SitemapXmlProblem(SitemapXmlReason::InvalidLocation, $location->getLineNo());
        }

        return $url;
    }

    /** A streamed root or document type declaration has no node line; its first occurrence in the source gives it. */
    private function lineOf(string $body, string $needle): int
    {
        $position = stripos($body, $needle);

        return $position === false ? 1 : substr_count($body, "\n", 0, $position) + 1;
    }
}
