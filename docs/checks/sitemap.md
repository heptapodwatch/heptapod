---
title: Sitemap
description: Validate your XML sitemaps and sitemap indexes daily, and check listed URLs for errors on a rotating schedule.
---

The sitemap check fetches your site's XML sitemap, follows nested sitemap indexes (including `.xml.gz` files), validates the XML against the sitemap protocol, and verifies that listed URLs return HTTP 200. For large sites, Heptapod rotates through the URL list across consecutive runs so you get full coverage without overloading your server.

## At a glance

| Property | Value                                                         |
| -------- | ------------------------------------------------------------- |
| Default  | On                                                            |
| Schedule | Every 24 hours (presets: 6 hours, 12 hours, 24 hours, 7 days) |
| Queue    | `checks-crawl` (cannot be cancelled once started)             |
| States   | **OK**, **Failed**, **Check error**                           |

## Settings

| Setting                               | API key        | Default                       | Values                                                                                                                                        | Effect                                                                                                               |
| ------------------------------------- | -------------- | ----------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------- |
| **Sitemap path**                      | `path`         | `/sitemap.xml`                | Site-relative path starting with `/` (cannot contain `?` or `#`)                                                                              | Location of the root sitemap or sitemap index. Send credentials via site crawler headers rather than a query string. |
| **URLs checked per run**              | `urls_per_run` | `500`                         | `0` (**Structure only (no page requests)**), `100`, `500`, `1,000` (`1000`), `max` (**As many as fit**)                                       | How many listed URLs to request per run.                                                                             |
| **Additional delay between requests** | `speed`        | `Default (25 ms)` (`default`) | `Fastest (0 ms)` (`fastest`), `Fast (10 ms)` (`fast`), `Default (25 ms)` (`default`), `Slow (50 ms)` (`slow`), `Slowest (100 ms)` (`slowest`) | Extra pause added on top of Heptapod's 110 ms base spacing between requests.                                         |

Choosing **Structure only (no page requests)** (`0`) validates the sitemap XML files without requesting any listed pages; a clean run reports `"Sitemap is valid. URLs were not requested (structure only)."`

Choosing **As many as fit** (`max`) checks URLs in batches of 100 for as long as the 300-second run budget allows. Heptapod starts a new batch only when the remaining time is at least twice the duration of the previous batch plus 10 seconds. Stopping at that point is planned and not an error.

## Results

| Result          | When it happens                                                                                                                                                                                                                          | Notes                                                                                                                                                                                                                                               |
| --------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **OK**          | The sitemap is valid and every checked URL returned HTTP 200.                                                                                                                                                                            | Also **OK** (`"No sitemap published."`) when using the default `/sitemap.xml` path and both `/sitemap.xml` and `robots.txt` list no sitemap. Bot-protected or rate-limited listed URLs appear under **Not verifiable** rather than failing the run. |
| **Failed**      | A custom sitemap path returns `404`, a sitemap has invalid XML or HTML, or a single file exceeds 50,000 entries. Also fails when a listed URL is not HTTP 200, contains credentials, exceeds 2,048 bytes, or has a `<loc>` over 8 KB.    | Issues stay open until a later run confirms the URL is reachable again or removed from the sitemap.                                                                                                                                                 |
| **Check error** | The root sitemap or `robots.txt` could not be read due to a network error, bot protection, or rate limiting. Also occurs when a file exceeds the size cap (50 MB sitemap, 2 MiB `robots.txt`) or the time budget expires during reading. | Existing open findings stay open.                                                                                                                                                                                                                   |

:::note
When **Sitemap path** is left at the default `/sitemap.xml` and that URL returns `404`, Heptapod automatically checks `/robots.txt` for `Sitemap:` directives. If you configure a custom path instead and it returns `404`, the check fails immediately.
:::

A listed URL that does not answer within 10 seconds is requested once more in the same run, with a 30-second timeout, and the second answer counts. This applies to the first 10 timeouts per run; any further URL that times out becomes a finding right away.

The sitemap check does not apply `robots.txt` disallow rules when requesting listed URLs. For User-Agent and header handling, see [Request headers](./runs.md#request-headers).

## How large sitemaps rotate

When a sitemap lists more URLs than **URLs checked per run**, Heptapod spreads coverage evenly across runs instead of rechecking only the top of the file:

- **Open findings get priority:** Each run first rechecks URLs with an open finding, using up to half of its URL budget. In **As many as fit** mode, that cap is 50 URLs per 100-URL batch. Fixed URLs clear on the very next run.
- **The rotation continues where it left off:** The remaining budget checks the next unchecked URLs in discovery order and wraps back to the beginning at the end. At 500 URLs per daily run, a 1,663-URL sitemap finishes a full pass in 4 days (up to twice as long while half the budget rechecks open findings).
- **Duplicates and malformed entries:** Each unique URL counts once in its first listed position. Entries with credentials or URLs over 2,048 bytes are reported on every run without being requested and do not use up rotation slots.
- **When the sitemap changes:** The next run resumes at the same offset in the updated list, or resets to the start if the list shrank. A check error leaves the cursor unchanged; a run stopped mid-batch by the time budget resumes from the start of that unfinished batch.

### Carried findings and exports

Sometimes a run cannot recheck an earlier broken URL. This happens when it hits the 50% recheck share, bot protection, rate limiting, structure-only mode, or the time budget. That finding stays open as **Not rechecked in this run**. A **Failed** incident only resolves once every known broken URL is confirmed reachable or removed from the sitemap.

URLs outside the current run's rotation window are unchecked (neither healthy nor broken). Findings exports include unchecked URLs (marked **Not checked**) for the check's two latest runs; exports of older runs contain findings only.

### Reaching the 300-second time budget

If a run reaches its 300-second time budget, it stops cleanly and adds a coverage note (for example, `"Time budget reached after checking 900 of 18,000 URLs; the rest was not checked in this run"`). Any real issues already discovered still mark the run **Failed**, and unreached findings stay open as **Not rechecked in this run**. Requests cut short by the run timer are left unchecked, and so is a URL that timed out when no time is left to request it again. A time-limited run never resolves an existing incident and does not open an incident on its own.

## Limits and environment variables

### Configurable limits

You can adjust four per-run reading limits in `.env.prod`. After changing them, refresh the configuration cache and restart your workers. Out-of-range values stop the configuration from loading.

| Limit                                         | Default   | Environment variable                | Allowed range |
| --------------------------------------------- | --------- | ----------------------------------- | ------------- |
| URLs read per run                             | `50,000`  | `HEPTAPOD_SITEMAP_MAX_URLS`         | `1–1,000,000` |
| Sitemap files per run                         | `100`     | `HEPTAPOD_SITEMAP_MAX_SITEMAPS`     | `1–50,000`    |
| Total sitemap XML read per run (uncompressed) | `100 MiB` | `HEPTAPOD_SITEMAP_MAX_TOTAL_XML_MB` | `1–4,096`     |
| Total listed URL bytes read per run           | `16 MiB`  | `HEPTAPOD_SITEMAP_MAX_TOTAL_URL_MB` | `1–1,024`     |

Higher limits increase crawl memory and run duration.

When a run hits one of Heptapod's reading limits, it leaves the remaining files unread and records a coverage note (for example, `"Read 50,000 URLs from 9 of 14 known sitemap files; the rest was not read"`). The coverage note is not a site error. A sitemap with no other issues stays **OK**, real issues in read files still mark the run **Failed**, and earlier findings in unread files stay open.

### Fixed safety limits

| Limit                           | Value                                                                                                               |
| ------------------------------- | ------------------------------------------------------------------------------------------------------------------- |
| Sitemap protocol cap per file   | `50,000` entries and `50 MB` uncompressed (files over 50,000 entries fail the check; files over 50 MB are not read) |
| `robots.txt` download size      | `2 MiB`                                                                                                             |
| Sitemap index nesting depth     | `5` levels                                                                                                          |
| Run time budget                 | `300` seconds                                                                                                       |
| Timeout per HTTP request        | `10` seconds, `30` for the second request after a timeout (bounded by remaining run time)                           |
| Second requests after a timeout | `10` per run                                                                                                        |
| Concurrent requests per host    | `4`                                                                                                                 |
| Base gap between request starts | `110 ms` plus the configured speed delay (shared across sitemaps, redirects, and second requests)                   |
