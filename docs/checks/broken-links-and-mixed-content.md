---
title: Broken links and mixed content
description: Crawl your site daily to find broken links, unreachable assets, and insecure HTTP resources on HTTPS pages.
---

The broken-links check crawls your site's HTML pages and checks every link, image, script, stylesheet, and Open Graph image it finds. The mixed-content check reuses the same daily crawl to flag insecure `http://` resources loaded on `https://` pages. Sharing one crawl gives you both reports without hitting your site twice.

## At a glance

| Property | Value                                                                                                               |
| -------- | ------------------------------------------------------------------------------------------------------------------- |
| Default  | On (Mixed content requires an HTTPS site)                                                                           |
| Schedule | Every 24 hours (presets: 6 hours, 12 hours, 24 hours, 7 days)                                                       |
| Queue    | `checks-crawl` (can be cancelled while queued or running)                                                           |
| States   | Broken links: **OK**, **Warning**, **Failed**, **Check error** · Mixed content: **OK**, **Failed**, **Check error** |

## How both checks work

### Broken links

Heptapod starts from your site's configured URL, follows same-origin HTML links up to your depth and page limits, and status-checks the discovered URLs.

- **Internal links** are checked strictly: any HTTP error, DNS failure, TLS error, or malformed URL marks the check **Failed**.
- **External links** are checked for status only; external pages are never crawled. They are marked broken only on HTTP 4xx/5xx responses, malformed URLs, or invalid TLS certificates.
- **Persistent external DNS and TLS errors:** An external hostname that fails DNS resolution or a TLS handshake is first treated as **Not verifiable** to avoid alerting on brief internet glitches. Once the exact same failure lasts at least 3 days across runs, it becomes a broken external link (for example, `"The domain has not resolved for 4 days"`). Any other response (including a timeout) or a run that does not reach the link resets the 3-day counter.
- **Ignored schemes and paths:** Links using `javascript:`, `mailto:`, `tel:`, or `data:` are skipped. Cloudflare's `/cdn-cgi/l/email-protection` path on your site's host (or its `www`/apex alias) is also skipped by default. Spaces in link paths are percent-encoded like a browser does; invalid characters in hostnames (such as quotes) are reported as malformed URLs along with the page where they appeared.
- **Oversized responses:** A large response is not marked broken on its own. When a response exceeds 2 MiB, Heptapod retries with a `HEAD` request to confirm its status code, without extracting links from the body.

### Mixed content

Mixed content requires an HTTPS site URL. During the shared crawl, it inspects images, scripts, stylesheets, frames, media sources, and embedded objects on every HTTPS page and fails if any resource loads over `http://`. Malformed resource URLs are reported under **Broken links**, not here.

Both checks inspect static HTML only and do not execute JavaScript. For User-Agent and header rules during crawls, see [Request headers](./runs.md#request-headers).

### When a fresh crawl runs

Both checks run once a day by default and share any recent matching crawl.

- Changing crawl scope settings (depth, page cap, resource types, crawl lists, external link checking, or `robots.txt`) triggers a fresh crawl.
- Editing **Ignored URLs** re-evaluates the latest crawl if it is still cached, or starts a new crawl if not.
- Selecting **Run check** on either check always runs a fresh crawl.

## Settings

Configure crawl scope and filters in **Broken links** settings (mixed content shares the crawl scope automatically).

| Setting                  | API key                        | Default | Values / limit                                                        | Effect                                                                                          |
| ------------------------ | ------------------------------ | ------- | --------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------- |
| **Maximum pages**        | `max_pages`                    | `2,000` | `1–10,000`                                                            | Maximum same-origin HTML pages crawled per run.                                                 |
| **Maximum depth**        | `max_depth`                    | `5`     | `0–20`                                                                | Maximum link hops from the start page.                                                          |
| **Check external links** | `check_include_external_links` | On      | Boolean                                                               | Status-check links to external domains (external pages are never crawled).                      |
| **Resource types**       | `types`                        | All     | **Link**, **Image**, **Script**, **Stylesheet**, **Open Graph image** | Element types status-checked by Broken links. Mixed content always inspects all resource types. |
| **Respect robots.txt**   | `respect_robots`               | On      | Boolean                                                               | Follow `robots.txt` rules for same-origin pages and resources.                                  |
| **Do not crawl URLs**    | `do_not_crawl_urls`            | Empty   | Up to `2,000` entries                                                 | Full URLs or `*` wildcard patterns skipped during crawling.                                     |
| **Always crawl URLs**    | `force_crawl_urls`             | Empty   | Up to `1,000` entries                                                 | Full URLs or `*` patterns crawled even if `robots.txt` or another rule excludes them.           |
| **Ignored URLs**         | `whitelisted_urls`             | Empty   | Up to `1,000` entries                                                 | Full HTTP(S) URLs or `*` patterns excluded from Broken links findings and results.              |
| **Only new links**       | `new_links_only`               | Off     | Boolean                                                               | Kept for Oh Dear API compatibility; does not affect crawls or results.                          |

### Ignoring specific links

Some links—such as pages behind aggressive bot protection or vendor portals—cannot be checked reliably. You can exclude them directly from the report:

1. On the **Broken links** check page, select **Ignore** next to any broken, unchecked, or not-verifiable link. It disappears from the current report immediately.
2. To restore it later, switch the findings view to **Ignored** and select **Stop ignoring**. Links excluded by a wildcard pattern must be edited in **Check settings**.

Only users who can edit the check's settings can ignore or restore links. The check status re-evaluates within about a minute, and normal recovery alert rules apply if ignoring a link resolves an incident. **Send to client** reports omit ignored links.

Pattern matching rules for **Ignored URLs**:

- Entries match the full URL. Scheme and host casing, spaces in paths, and trailing slashes are normalized; path and query casing stay intact, and `#fragments` are ignored.
- `*` matches across path and query characters (for example, `*/news/sample?edition=*`). Exact entries require an exact query string.
- If a pattern begins with `*`, write the hostname in lowercase.
- Invalid exact entries are skipped and noted in the run details without echoing the invalid text.

## Results

| Result          | Broken links                                                                                                                           | Mixed content                                   |
| --------------- | -------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------- |
| **OK**          | No broken links found.                                                                                                                 | No `http://` resources found on HTTPS pages.    |
| **Warning**     | Broken external links, links that could not be checked, or rate-limited URLs.                                                          | —                                               |
| **Failed**      | One or more broken internal links.                                                                                                     | One or more `http://` resources on HTTPS pages. |
| **Check error** | The start page could not be crawled (network error, login wall, non-HTML, `robots.txt` disallow, bot protection, or crawl time limit). | Same as Broken links.                           |

Findings stay open until a later crawl checks the URL again and confirms it is fixed or removed from that page.

### Links not counted as broken

Links that could not be conclusively verified appear in separate groups rather than as broken links:

- **Could not be checked:** The request timed out, failed to connect, or was reset, and retries were inconclusive. These turn an otherwise clean Broken links run into a **Warning**.
- **Not verifiable:** Links blocked by bot protection or rate limiting, or pointing to a private network address. For external links only, this group also covers login requirements (`401`/`403`), untrusted certificate chains, and DNS or TLS handshake failures during their first 3 days. (Those same errors on internal links count as broken.)

### Reading check details

Findings are paginated on the check page—50 rows per page by default, selectable between 10, 20, 50, and 100 per page. Each broken link displays when it was first seen within retained history. Once a crawl from at least 7 days earlier exists, the check also shows counts of new and fixed findings.

## Retries and limits

### Automatic retries

Temporary network hiccups are retried at the end of a crawl before reporting a finding:

- **What gets retried:** Timeouts, connection failures or resets, and HTTP 5xx errors other than `503`. HTTP `429` and `503` are retried only on resources and external links with a `Retry-After` header of 60 seconds or less (whole seconds or an IMF HTTP date). The start page is never retried.
- **Timing and caps:** Each URL gets up to **2 retries**, waiting at least **2 seconds** before the first and **10 seconds** before the second (longer if `Retry-After` requests it). Retries use a **30-second** timeout (three times the normal 10-second timeout) and run one at a time per host. Retries stop at **10 retries per host** or when the remaining crawl time budget would be exceeded.
- **Outcomes:** Only a conclusive `2xx` (after redirects) or a missing page (`404`/`410`) replaces the original result. Anything else keeps the first outcome, and oversized retry responses do not trigger a `HEAD` fallback. Pages that only respond on a retry are not parsed for further links, so the crawl is marked incomplete.

### Limits and environment variables

| Limit                                           | Default                                   | How to change                                    |
| ----------------------------------------------- | ----------------------------------------- | ------------------------------------------------ |
| Pages per crawl                                 | `2,000`                                   | **Maximum pages** check setting (up to `10,000`) |
| Same-origin resources and external URLs (each)  | `10,000`                                  | `HEPTAPOD_CRAWL_MAX_STATUS_URLS` (`1–25,000`)    |
| Run time budget                                 | `1,200` seconds                           | `HEPTAPOD_CRAWL_TIMEOUT_SECONDS` (`1–1,200`)     |
| Request timeout                                 | `10` seconds (`30` seconds on retry)      | Fixed                                            |
| Parallel requests                               | `5`                                       | Fixed                                            |
| Response body size                              | `2 MiB` (falls back to `HEAD` for status) | Fixed                                            |
| Malformed URLs per page                         | `100`                                     | Fixed                                            |
| Comparison cap (pages, resources, and findings) | `25,000` items                            | Fixed                                            |

To raise an environment limit, update `.env.prod`, refresh the configuration cache, and restart your workers. Larger crawl budgets increase memory usage and run duration; see [Configuration](../deploy/configuration.md) for worker sizing.

### Incomplete crawls

When a crawl stops early because of a limit, timeout, unavailable page, or rate limit, Heptapod marks it incomplete (for example, `"Crawl incomplete (cap 2000 reached)"`). During a run, progress displays `"N pages checked · M URLs discovered · limit reached"`, where `M` counts pages, resources, and external URLs together.

- **Page or resource limit reached:** Confirmed new failures still report and can open or escalate incidents. Existing findings that were rechecked and fixed (or removed from their source page) clear; unreached findings stay open.
- **Time limit or comparison limit reached:** Heptapod preserves all previous findings without opening new incidents, escalating, or sending change events, so partial data does not cause alert churn.
- **Rate-limited links:** Rate limiting makes a crawl incomplete unless those URLs are ignored. However, if only external links were rate-limited and none of them were already broken, the crawl can still resolve an existing incident.
- **Clean but incomplete runs:** A crawl that hits a limit with no broken links reports **OK** with an incomplete note. It resolves an earlier incident containing only check errors, provided it verified at least one link.
