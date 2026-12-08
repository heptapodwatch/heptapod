---
title: Sitemap
description: Validate a site's sitemap once a day and check a rotating share of its URLs on each run.
sidebar:
    order: 2
---

The sitemap check reads the site's sitemap, follows sitemap indexes and checks that the listed URLs are reachable. Large sitemaps are covered over several runs.

## Settings

| Setting                               | API key        | Default           | Values                                                                                  |
| ------------------------------------- | -------------- | ----------------- | --------------------------------------------------------------------------------------- |
| **Sitemap path**                      | `path`         | `/sitemap.xml`    | A site-relative path starting with `/`                                                  |
| **URLs checked per run**              | `urls_per_run` | `500`             | `0`, `100`, `500`, `1000`, `max`                                                        |
| **Additional delay between requests** | `speed`        | `default` (25 ms) | `fastest` (0 ms), `fast` (10 ms), `default` (25 ms), `slow` (50 ms), `slowest` (100 ms) |

**URLs checked per run**:

- **Structure only (no page requests)** (`0`) fetches and validates the sitemap files only. Its OK result reads "Sitemap is valid. URLs were not requested (structure only)."
- `100`, `500` or `1000` checks that many listed URLs per run.
- **As many as fit** (`max`) checks URLs in batches of 100 while the run time allows. A new batch starts only while the remaining time is at least twice the last batch plus 10 seconds. Stopping there is planned, not an error, and the run notes how many URLs it checked. A batch can still take longer than planned, for example when many URLs answer slowly; see [Runs that reach the time limit](#runs-that-reach-the-time-limit).

## Limits

| Limit                       | Default                                   | Change it with                               |
| --------------------------- | ----------------------------------------- | -------------------------------------------- |
| URLs read per run           | 50,000                                    | `HEPTAPOD_SITEMAP_MAX_URLS`, 1–1,000,000     |
| Sitemap files per run       | 100                                       | `HEPTAPOD_SITEMAP_MAX_SITEMAPS`, 1–50,000    |
| Sitemap file data per run   | 100 MiB of XML                            | `HEPTAPOD_SITEMAP_MAX_TOTAL_XML_MB`, 1–4,096 |
| Listed URL data per run     | 16 MiB                                    | `HEPTAPOD_SITEMAP_MAX_TOTAL_URL_MB`, 1–1,024 |
| Size read per sitemap file  | 50 MB                                     | Fixed                                        |
| Download of robots.txt      | 2 MiB                                     | Fixed                                        |
| Index depth                 | 5                                         | Fixed                                        |
| Run time                    | 300 seconds                               | Fixed                                        |
| Time per request            | 10 seconds, within the remaining run time | Fixed                                        |
| Requests in flight per host | 4                                         | Fixed                                        |
| Gap between request starts  | 110 ms plus the additional delay          | Fixed                                        |

To change an environment limit, set it in the production environment, rebuild the configuration cache and restart the workers. A value outside its range stops the configuration from loading. Higher limits cost run time and crawl worker memory: with the defaults, a crawl worker peaks at about 260 MiB on a 50 MB sitemap file with 50,000 URLs. Size workers with the [capacity table](../deploy/operations.md#installation-and-capacity).

Sitemap file data counts the uncompressed XML, for `.xml.gz` files and compressed responses alike. A file larger than 50 MB, compressed or not, is not read. The sitemap documents, redirects and HEAD-to-GET retries share the request gap. The sitemap check requests listed URLs without applying robots.txt.

### Sitemap protocol limits

A single sitemap file may list up to 50,000 URLs and be up to 50 MB uncompressed, as the [sitemap protocol](https://www.sitemaps.org/protocol.html) allows. A file that lists more than 50,000 URLs is a sitemap issue, and the run is Failed.

### When a run reaches a limit of Heptapod

A run that reaches one of Heptapod's limits leaves the rest of the sitemap unread and says so in a note, for example "Read 50,000 URLs from 9 of 14 known sitemap files; the rest was not read · Heptapod's limit: 50,000 URLs per run". When an index stopped before all its entries were counted, the note says "of at least N sitemap files".

- The note is no issue of the site. A sitemap whose only finding is the note is OK.
- A file larger than the size read per file is not read and proves nothing about the file. If that is the sitemap itself or robots.txt, the run says Not checked.
- Real issues in the files that were read still make the run Failed.
- Findings on URLs and files that were not read stay open.

## How runs cover the sitemap

- Each run first rechecks the listed URLs that have an open finding, in the order of the sitemap. They count against the URLs checked per run and take at most half of them.
- **As many as fit** (`max`) works in batches of 100: each batch rechecks at most 50 open findings and fills the rest from the rotation.
- The rotation fills the remaining places with the next URLs not yet checked in this run. It continues where the previous accepted run stopped and starts again at the first URL at the end of the list.
- With N URLs, S per run and no open findings, every URL is checked within ⌈N/S⌉ runs. At 500 per run and one run a day, 1,663 URLs take 4 days. Open findings slow the rotation to at most ⌈2N/S⌉ runs.
- URLs keep the order of their first listing. Each URL counts once.
- When the sitemap changes, the next run continues at the same position in the new list, or at the start if the list got shorter.
- A run that ends with a check error does not move the position. A run cut short while checking URLs moves it to the start of the unfinished batch. A run cut short while reading the files keeps it.
- Over-long URLs and URLs with credentials are reported as sitemap issues on every run. They are never requested and take no place in the window.

## When a finding clears

- A broken URL stays open until a later run finds it reachable, or the sitemap stops listing it. Because open findings are rechecked first, a fixed URL clears in the next run.
- A still-broken URL that is rechecked counts as a finding of that run.
- A rechecked URL that answers with a rate limit or bot protection proves nothing. Its finding stays open and is marked **Not rechecked in this run**.
- Open findings beyond the recheck share, and all page findings of a structure-only run, stay open. The run lists them with its own issues, marked **Not rechecked in this run**, and counts them in its result.
- A structure-only run requests no listed page. Its page findings clear only when the sitemap stops listing the URL, or after you switch to a mode that checks URLs.
- A Failed incident resolves only when every known broken URL is reachable again or has left the sitemap.
- URLs outside the current window are unchecked, not healthy or broken. So are refused requests and requests cut short by the run time.
- The findings export lists unchecked URLs as **Not checked** for the check's two latest runs only. An export of an older run keeps its findings and leaves them out.

## Runs that reach the time limit

The run time of 300 seconds is one of Heptapod's limits, not an error. A run that reaches it ends with the result of what it found so far and a note, for example "Time budget reached after checking 900 of 18,000 URLs; the rest was not checked in this run". When the time runs out while the sitemap files are read, the note names the files read instead, and no listed URL is checked in that run.

- Real issues found before the time ran out make the run Failed, as in any other run.
- Findings on files and URLs the run did not reach stay open, marked **Not rechecked in this run**.
- A request that the run time cut short is unchecked. A URL that does not answer within its own 10 seconds is a finding.
- Such a run never resolves an incident, and a run that only reached the time limit opens none.
- While the run reads the sitemap files, its progress counts the files read; then it counts the checked URLs.
