import { router, usePage } from '@inertiajs/react';
import { AbsoluteTime } from '@/components/absolute-time';
import { SegmentedControl } from '@/components/segmented-control';
import { RowActions } from '@/components/row-actions';
import { CardToolbarActions } from '@/components/card-toolbar-actions';
import { ListFooter } from '@/components/list-footer';
import { TooltipHint } from '@/components/truncated-text';
import { cn } from '@/lib/utils';
import { SectionHeading } from '@/components/section-heading';
import { useTranslation } from 'react-i18next';
import { type ReactNode } from 'react';
import { MonitoringTime } from '@/components/monitoring';
import { Alert, AlertTitle } from '@/components/ui/alert';
import {
    Card,
    CardContent,
    CardHeader,
    CardTitle,
    CardAction,
} from '@/components/ui/card';
import {
    listCardPadding,
    SortableTableHead,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { ListSortSelect, type ListSort } from '@/components/list-table';
import { useFormat } from '@/hooks/use-format';
import { safeHttpUrl, TextLink } from '@/components/text-link';
import {
    FindingsExport,
    type FindingsExportContext,
} from '@/components/findings-export';

type Findings = Heptapod.Addons.Crawl.CrawlFindingsData;

type FindingRow = {
    url: string;
    status: ReactNode;
    source?: string | null;
    problem?: ReactNode;
    linkText?: string | null;
    since?: ReactNode;
    marker?: ReactNode;
    action?: ReactNode;
};

export type BrokenLinkFindingActions = {
    openSettings: () => void;
    edit?: (url: string, ignore: boolean) => void;
    saving: boolean;
};

/**
 * Same-origin URLs (scheme, host and port equal) read as path, query and hash; other URLs stay absolute.
 * Invalid URLs are valid sitemap findings; leave their recorded value literal.
 */
function findingUrl(value: string, origin?: string) {
    if (!origin || !URL.canParse(value)) return value;
    const url = new URL(value);
    return url.origin === new URL(origin).origin
        ? `${url.pathname}${url.search}${url.hash}`
        : value;
}

const MAX_FRAGMENT_CHARS = 200;
const MAX_DISPLAY_LINK_TEXT_CHARS = 300;

/**
 * Slices at most `maxChars` Unicode scalar values without materializing an array over an unbounded string.
 * At most two UTF-16 code units encode one scalar value, so a bounded prefix suffices before `Array.from`.
 */
function takeCodePoints(value: string, maxChars: number): [string, boolean] {
    const prefix = value.slice(0, maxChars * 2 + 2);
    const points = Array.from(prefix);
    const truncated = points.length > maxChars || prefix.length < value.length;
    return [points.slice(0, maxChars).join(''), truncated];
}

function boundedLinkText(value: string | null | undefined): string | null {
    if (!value) return null;
    const [head, truncated] = takeCodePoints(
        value,
        MAX_DISPLAY_LINK_TEXT_CHARS,
    );
    return truncated ? `${head}…` : head;
}

/**
 * At most two lines of the recorded URL (unless clamp is off). Only recorded HTTP(S) URLs may become links (href and title stay absolute);
 * remote text is never markup and other values stay literal.
 */
function FindingLink({
    value,
    origin,
    linkText,
    enabled,
    clamp = true,
}: {
    value: string;
    origin?: string;
    linkText?: string | null;
    enabled: boolean;
    /** Off where the URL continues a sentence ("Found on …") and must stay inline. */
    clamp?: boolean;
}) {
    const text = findingUrl(value, origin);
    const url = enabled ? safeHttpUrl(value) : null;
    const fragment = takeCodePoints(
        linkText?.trimStart() ?? '',
        MAX_FRAGMENT_CHARS,
    )[0].trim();
    if (url && fragment) {
        // A recorded anchor must not prevent text-fragment navigation.
        url.hash = `:~:text=${encodeURIComponent(fragment).replaceAll('-', '%2D')}`;
    }
    return (
        <span
            className={
                clamp ? 'line-clamp-2 [overflow-wrap:anywhere]' : undefined
            }
        >
            {url ? (
                <TextLink external url href={url.href} title={value}>
                    {text}
                </TextLink>
            ) : (
                <TooltipHint content={text === value ? undefined : value}>
                    <span>{text}</span>
                </TooltipHint>
            )}
        </span>
    );
}

/** Crawl and sitemap evidence share desktop columns and narrow-container cards. */
export function FindingsTable({
    rows,
    showSource = true,
    showProblem = true,
    problemLabel = 'Kind',
    stackWhenNarrow = true,
    showFindingDetails = false,
    linkUrls = true,
    muted = false,
    origin,
    empty,
    pagination,
    sorts,
    sort = '',
    onSort,
}: {
    rows: FindingRow[];
    showSource?: boolean;
    showProblem?: boolean;
    problemLabel?: string;
    stackWhenNarrow?: boolean;
    showFindingDetails?: boolean;
    /** Link http(s) URLs in the URL and found-on columns; independent of showFindingDetails. */
    linkUrls?: boolean;
    muted?: boolean;
    /** The site origin; same-origin URLs show as path. */
    origin?: string;
    /** Shown instead of the table when there are no rows. */
    empty?: string;
    /** The rows are one page of a longer list: adds the shared pager. */
    pagination?: Heptapod.Contracts.PaginationData;
    /** The columns the server sorts by (`findings_sort`); headers sort only when `onSort` is given. */
    sorts?: Partial<Record<'status' | 'source' | 'since', ListSort>>;
    /** The current sort; empty for the stored order. */
    sort?: string;
    onSort?: (sort: string) => void;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const hasActions = rows.some((row) => row.action);
    if (rows.length === 0) {
        return empty ? <p className="text-muted-foreground">{empty}</p> : null;
    }
    const cardsOnly = hasActions
        ? '@[768px]/findings:hidden'
        : '@[640px]/findings:hidden';
    const headers = {
        status: t(showFindingDetails ? 'Result' : 'Status'),
        source: t('Found on'),
        since: t('Since'),
    };
    const sortColumns = (['status', 'source', 'since'] as const).flatMap(
        (column) => {
            const columnSort = sorts?.[column];
            return columnSort
                ? [{ header: headers[column], sort: columnSort }]
                : [];
        },
    );
    const head = (
        column: keyof typeof headers,
        className?: string,
    ): ReactNode => {
        const columnSort = sorts?.[column];
        return columnSort && onSort ? (
            <SortableTableHead
                sortKey={columnSort.key}
                sort={sort}
                onSort={onSort}
                firstDirection={columnSort.firstDirection}
                className={className}
            >
                {headers[column]}
            </SortableTableHead>
        ) : (
            <TableHead className={className}>{headers[column]}</TableHead>
        );
    };
    return (
        <div className="@container/findings space-y-2">
            {/* No FilterBar here: the Sort for the cards stands above them. */}
            {stackWhenNarrow && onSort && sortColumns.length > 0 && (
                <div className={cn('flex', cardsOnly)}>
                    <ListSortSelect
                        columns={sortColumns}
                        sort={sort}
                        onSort={onSort}
                        breakpoint={null}
                    />
                </div>
            )}
            <div className="overflow-hidden rounded-lg border">
                {stackWhenNarrow && (
                    <ul className={cn('divide-y', cardsOnly)}>
                        {rows.map((row, index) => (
                            <li
                                key={`${row.url}-${index}`}
                                className={cn('space-y-2', listCardPadding)}
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <span
                                        className={
                                            muted
                                                ? 'font-mono text-xs text-muted-foreground tabular-nums'
                                                : 'font-mono text-xs text-status-down tabular-nums'
                                        }
                                    >
                                        {row.status}
                                    </span>
                                    {row.marker}
                                    {showFindingDetails && row.since && (
                                        <span className="ml-auto text-xs text-muted-foreground">
                                            {t('Since')} {row.since}
                                        </span>
                                    )}
                                </div>
                                <p className="font-mono text-xs">
                                    <FindingLink
                                        value={row.url}
                                        origin={origin}
                                        enabled={linkUrls}
                                    />
                                </p>
                                {showProblem && row.problem && (
                                    <div className="text-muted-foreground">
                                        {row.problem}
                                    </div>
                                )}
                                {showSource && (
                                    <div className="space-y-1 text-xs text-muted-foreground">
                                        <p>
                                            {t('Found on')}{' '}
                                            <span className="font-mono">
                                                {row.source ? (
                                                    <FindingLink
                                                        value={row.source}
                                                        origin={origin}
                                                        linkText={row.linkText}
                                                        enabled={linkUrls}
                                                        clamp={false}
                                                    />
                                                ) : (
                                                    t('No source page recorded')
                                                )}
                                            </span>
                                        </p>
                                        {showFindingDetails && (
                                            <p className="[overflow-wrap:anywhere]">
                                                {boundedLinkText(row.linkText)
                                                    ? `“${boundedLinkText(row.linkText)}”`
                                                    : t(
                                                          'No link text recorded',
                                                      )}
                                            </p>
                                        )}
                                    </div>
                                )}
                                {row.action && (
                                    <div className="flex justify-end">
                                        {row.action}
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                <div
                    className={
                        stackWhenNarrow
                            ? hasActions
                                ? 'hidden @[768px]/findings:block'
                                : 'hidden @[640px]/findings:block'
                            : undefined
                    }
                >
                    <Table className="table-fixed">
                        <TableHeader>
                            <TableRow>
                                <TableHead
                                    className={
                                        hasActions
                                            ? 'w-[28%]'
                                            : showSource
                                              ? 'w-[35%]'
                                              : 'w-[42%]'
                                    }
                                >
                                    {t(
                                        showFindingDetails
                                            ? 'Broken URL'
                                            : 'URL',
                                    )}
                                </TableHead>
                                {head('status', 'w-28')}
                                {showSource && head('source')}
                                {showFindingDetails ? (
                                    <>
                                        <TableHead>{t('Link text')}</TableHead>
                                        {head('since', 'w-44')}
                                    </>
                                ) : (
                                    showProblem && (
                                        <TableHead>{t(problemLabel)}</TableHead>
                                    )
                                )}
                                {hasActions && (
                                    <TableHead className="w-40">
                                        <span className="sr-only">
                                            {t('Actions')}
                                        </span>
                                    </TableHead>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((row, index) => (
                                <TableRow key={`${row.url}-${index}`}>
                                    <TableCell className="font-mono text-xs whitespace-normal">
                                        <FindingLink
                                            value={row.url}
                                            origin={origin}
                                            enabled={linkUrls}
                                        />
                                        {row.marker}
                                    </TableCell>
                                    <TableCell
                                        className={
                                            muted
                                                ? 'font-mono text-xs whitespace-normal text-muted-foreground tabular-nums'
                                                : 'font-mono text-xs whitespace-normal text-status-down tabular-nums'
                                        }
                                    >
                                        {row.status}
                                    </TableCell>
                                    {showSource && (
                                        <TableCell className="font-mono text-xs whitespace-normal">
                                            {row.source ? (
                                                <FindingLink
                                                    value={row.source}
                                                    origin={origin}
                                                    linkText={row.linkText}
                                                    enabled={linkUrls}
                                                />
                                            ) : (
                                                '—'
                                            )}
                                        </TableCell>
                                    )}
                                    {showFindingDetails ? (
                                        <>
                                            <TableCell className="text-xs [overflow-wrap:anywhere] whitespace-normal">
                                                {boundedLinkText(
                                                    row.linkText,
                                                ) ?? t('No link text recorded')}
                                            </TableCell>
                                            <TableCell className="text-xs text-muted-foreground">
                                                {row.since}
                                            </TableCell>
                                        </>
                                    ) : (
                                        showProblem && (
                                            <TableCell className="text-xs whitespace-normal">
                                                {row.problem}
                                            </TableCell>
                                        )
                                    )}
                                    {hasActions && (
                                        <TableCell className="text-right">
                                            {row.action}
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>
            {pagination && (
                <ListFooter
                    count={t('findings.count', {
                        count: pagination.total,
                        formattedCount: format.number(pagination.total),
                    })}
                    pagination={pagination}
                />
            )}
        </div>
    );
}

export function NotVerifiableFindings({
    rows,
    pagination,
    origin,
    checkType,
    findingActions,
}: {
    rows: {
        url: string;
        reason: string;
        status: number | null;
        source?: string | null;
    }[];
    pagination?: Heptapod.Contracts.PaginationData;
    /** The site origin; same-origin URLs show as path. */
    origin?: string;
    checkType: 'broken_links' | 'mixed_content' | 'sitemap';
    /** Broken links only: each row can be ignored like a broken one. */
    findingActions?: BrokenLinkFindingActions;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    if (rows.length === 0) return null;
    const translationPrefix = checkType === 'sitemap' ? 'sitemap' : 'crawl';
    return (
        <section
            className="space-y-2 text-muted-foreground"
            aria-label={t(`${translationPrefix}.not_verifiable.group`)}
        >
            <SectionHeading level={3}>
                {t(`${translationPrefix}.not_verifiable.group`)} ·{' '}
                {format.number(pagination?.total ?? rows.length)}
            </SectionHeading>
            <p className="text-xs">
                {t(
                    checkType === 'mixed_content'
                        ? 'crawl.not_verifiable.mixed_explanation'
                        : `${translationPrefix}.not_verifiable.explanation`,
                )}
            </p>
            <FindingsTable
                muted
                origin={origin}
                pagination={pagination}
                showSource={translationPrefix === 'crawl'}
                problemLabel="Result"
                rows={rows.map((finding) => ({
                    action: findingActions?.edit ? (
                        <RowActions
                            label={finding.url}
                            actions={[
                                {
                                    label: t('crawl.ignore.action'),
                                    onSelect: () =>
                                        findingActions.edit?.(
                                            finding.url,
                                            true,
                                        ),
                                    disabled: findingActions.saving,
                                },
                            ]}
                        />
                    ) : null,
                    url: finding.url,
                    status: finding.status,
                    source: finding.source,
                    problem: t(
                        `${translationPrefix}.not_verifiable.${finding.reason}`,
                    ),
                }))}
            />
        </section>
    );
}

export function CrawlFindings({
    history,
    latest,
    newSince,
    action,
    origin,
    exportContext,
    headerTime,
    findingActions,
}: {
    history: Findings;
    latest: Heptapod.Addons.Crawl.CrawlSnapshot | null;
    newSince?: string | null;
    action?: ReactNode;
    /** The site origin; same-origin URLs show as path. */
    origin?: string;
    exportContext?: FindingsExportContext;
    /** The time the page header already shows (the check page's Last checked); an equal time is not repeated here. */
    headerTime?: string | null;
    findingActions?: BrokenLinkFindingActions;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const { url } = usePage();
    const ignoredView = history.ignored_view;
    const setView = (view: string) => {
        const target = new URL(url, 'http://localhost');
        target.searchParams.delete('findings_page');
        if (view === 'ignored')
            target.searchParams.set('findings_view', 'ignored');
        else target.searchParams.delete('findings_view');
        router.get(
            target.pathname + target.search,
            {},
            { only: ['history'], preserveState: true, preserveScroll: true },
        );
    };
    // The findings' server sorts (CrawlPersistence, FindingsSort): Mixed content has only Found on.
    const findingSorts =
        history.check_type === 'broken_links'
            ? ({
                  status: { key: 'result' },
                  source: { key: 'found_on' },
                  since: { key: 'since', firstDirection: 'descending' },
              } satisfies Record<string, ListSort>)
            : { source: { key: 'found_on' } };
    const sortFindings = (sort: string) => {
        const target = new URL(url, 'http://localhost');
        target.searchParams.delete('findings_page');
        target.searchParams.set('findings_sort', sort);
        router.get(
            target.pathname + target.search,
            {},
            { only: ['history'], preserveState: true, preserveScroll: true },
        );
    };
    const isNew = (finding: Findings['findings'][number]) =>
        Boolean(
            newSince &&
            finding.after_first_complete_crawl &&
            finding.first_seen_in_retained_history_at &&
            Date.parse(finding.first_seen_in_retained_history_at) >
                Date.parse(newSince),
        );
    const notVerifiable = history.not_verifiable;
    const findings = history.findings;
    const notCrawlable = latest?.notes.some((note) =>
        note.key.startsWith('crawl.not_crawlable.'),
    );
    const incomplete = latest
        ? [
              latest.page_cap_reached &&
                  `${t('Page limit reached')} (${format.number(latest.page_cap)})`,
              latest.time_limit_reached && t('Time limit reached'),
              latest.resource_cap_reached && t('Resource limit reached'),
              latest.comparison_limit_reached && t('Comparison limit reached'),
              ...(!notCrawlable && !latest.discovery_complete
                  ? latest.notes
                        .filter((note) =>
                            note.key.startsWith('crawl.discovery.'),
                        )
                        .map((note) => format.presentationPart(note))
                  : []),
          ].filter(Boolean)
        : [];

    // Snapshot times carry whole seconds, the header's run end microseconds: the same instant compares by the second.
    const shownInHeader = (value: string | null | undefined) =>
        Boolean(
            value &&
            headerTime &&
            Math.floor(Date.parse(value) / 1000) ===
                Math.floor(Date.parse(headerTime) / 1000),
        );

    return (
        <Card className="overflow-hidden">
            <CardHeader>
                <CardTitle>
                    {t(
                        history.check_type === 'broken_links'
                            ? 'What we see now'
                            : 'Crawl findings',
                    )}
                </CardTitle>
                <CardAction>
                    <CardToolbarActions
                        exportAction={
                            exportContext &&
                            history.snapshot_run && (
                                <FindingsExport
                                    context={
                                        findingActions
                                            ? {
                                                  url: (format, query) =>
                                                      exportContext.url(
                                                          format,
                                                          {
                                                              ...query,
                                                              findings_view:
                                                                  ignoredView
                                                                      ? 'ignored'
                                                                      : 'current',
                                                          },
                                                      ),
                                              }
                                            : exportContext
                                    }
                                    run={history.snapshot_run}
                                    findings={history.findings_pagination}
                                    notVerifiable={
                                        ignoredView
                                            ? null
                                            : history.not_verifiable_pagination
                                    }
                                    sorted={history.findings_sort !== null}
                                />
                            )
                        }
                    >
                        {action}
                    </CardToolbarActions>
                </CardAction>
            </CardHeader>
            <CardContent className="space-y-4 text-sm">
                {latest?.notes
                    .filter((note) => note.key.startsWith('crawl.coverage.'))
                    .map((note) => (
                        <p key={note.key} className="text-muted-foreground">
                            {format.presentationPart(note)}
                        </p>
                    ))}
                {latest &&
                    !latest.discovery_complete &&
                    !notCrawlable &&
                    incomplete.length === 0 && (
                        <p className="text-muted-foreground">
                            {t('crawl.coverage.reason_not_recorded')}
                        </p>
                    )}
                {incomplete.length > 0 && latest && (
                    <Alert tone="info">
                        <AlertTitle>
                            {t('Latest run incomplete')} (
                            {incomplete.join(' · ')})
                            {!shownInHeader(latest.run_ended_at) && (
                                <>
                                    {' '}
                                    ·{' '}
                                    <MonitoringTime
                                        value={latest.run_ended_at}
                                    />
                                </>
                            )}
                        </AlertTitle>
                    </Alert>
                )}
                {!shownInHeader(history.observed_at) && (
                    <p className="text-muted-foreground">
                        {history.observed_at ? (
                            <>
                                {t('Findings from')}{' '}
                                <MonitoringTime value={history.observed_at} />
                            </>
                        ) : (
                            t('Awaiting first accepted crawl')
                        )}
                    </p>
                )}
                {(history.page_cap_reached ||
                    history.time_limit_reached ||
                    history.resource_cap_reached) && (
                    <p role="status" className="text-muted-foreground">
                        {t('Accepted crawl incomplete')}
                        {history.page_cap_reached &&
                            ` · ${t('Page limit reached')} (${format.number(history.page_cap)})`}
                        {history.time_limit_reached &&
                            ` · ${t('Time limit reached')}`}
                        {history.resource_cap_reached &&
                            ` · ${t('Resource limit reached')}`}
                    </p>
                )}
                {history.weekly_change && (
                    <p className="text-muted-foreground">
                        {t('Since previous crawl')}:{' '}
                        {format.number(history.weekly_change.previous)} →{' '}
                        {format.number(history.weekly_change.current)}
                    </p>
                )}
                {findingActions && history.observed_at && (
                    <SegmentedControl
                        label={t('crawl.ignore.filter')}
                        value={ignoredView ? 'ignored' : 'current'}
                        onValueChange={setView}
                        disabled={findingActions.saving}
                        options={[
                            {
                                value: 'current',
                                label: t('crawl.ignore.current'),
                            },
                            {
                                value: 'ignored',
                                label: t('crawl.ignore.ignored_count', {
                                    formattedCount: format.number(
                                        history.ignored_count,
                                    ),
                                }),
                            },
                        ]}
                    />
                )}
                {(findings.length > 0 || history.observed_at) && (
                    <FindingsTable
                        stackWhenNarrow
                        origin={origin}
                        showFindingDetails={
                            history.check_type === 'broken_links'
                        }
                        muted={ignoredView}
                        pagination={history.findings_pagination ?? undefined}
                        sorts={findingSorts}
                        sort={history.findings_sort ?? ''}
                        onSort={sortFindings}
                        rows={findings.map((finding) => ({
                            action:
                                finding.ignored_by === 'pattern' &&
                                findingActions ? (
                                    <div className="text-xs whitespace-normal text-muted-foreground">
                                        <p>{t('crawl.ignore.by_pattern')}</p>
                                        <RowActions
                                            label={finding.url}
                                            actions={[
                                                {
                                                    label: t('Check settings'),
                                                    onSelect:
                                                        findingActions.openSettings,
                                                },
                                            ]}
                                        />
                                    </div>
                                ) : findingActions?.edit ? (
                                    <RowActions
                                        label={finding.url}
                                        actions={[
                                            {
                                                label: t(
                                                    ignoredView
                                                        ? 'crawl.ignore.stop'
                                                        : 'crawl.ignore.action',
                                                ),
                                                onSelect: () =>
                                                    findingActions.edit?.(
                                                        finding.url,
                                                        !ignoredView,
                                                    ),
                                                disabled: findingActions.saving,
                                            },
                                        ]}
                                    />
                                ) : null,
                            url: finding.url,
                            status: [
                                finding.status_code ??
                                    (finding.reason_key
                                        ? t(
                                              finding.reason_key,
                                              finding.reason_params,
                                          )
                                        : t('No response')),
                                finding.current_reason_key
                                    ? t('crawl.finding.current_observation', {
                                          reason: t(finding.current_reason_key),
                                      })
                                    : null,
                            ]
                                .filter((part) => part !== null)
                                .join(' · '),
                            source: finding.found_on,
                            linkText: finding.link_text,
                            since:
                                (finding.failing_since ??
                                finding.first_seen_in_retained_history_at) ? (
                                    <AbsoluteTime
                                        mode="listTime"
                                        value={
                                            finding.failing_since ??
                                            finding.first_seen_in_retained_history_at ??
                                            ''
                                        }
                                    />
                                ) : (
                                    t('Not retained')
                                ),
                            marker: isNew(finding) ? (
                                <TooltipHint
                                    content={t(
                                        'First seen in retained history',
                                    )}
                                >
                                    <span className="rounded border px-1.5 py-0.5 font-sans text-micro">
                                        {t('New')}
                                    </span>
                                </TooltipHint>
                            ) : null,
                            problem: (
                                <>
                                    {finding.internal
                                        ? t('Internal')
                                        : t('External')}
                                    {` · ${t(finding.kind_key)}`}
                                    {finding.reason_key &&
                                        finding.reason !== 'request_failed' && (
                                            <span className="block text-muted-foreground">
                                                {t(
                                                    finding.reason_key,
                                                    finding.reason_params,
                                                )}
                                            </span>
                                        )}
                                    {finding.first_seen_in_retained_history_at && (
                                        <span className="block text-muted-foreground">
                                            {t(
                                                'First seen in retained history',
                                            )}{' '}
                                            ·{' '}
                                            <AbsoluteTime
                                                mode="listTime"
                                                value={
                                                    finding.first_seen_in_retained_history_at
                                                }
                                            />
                                        </span>
                                    )}
                                </>
                            ),
                        }))}
                        empty={t(
                            ignoredView
                                ? 'crawl.ignore.empty'
                                : history.check_type === 'broken_links'
                                  ? 'crawl.no_broken_findings'
                                  : 'No findings in accepted crawl',
                        )}
                    />
                )}
                {!ignoredView && (
                    <NotVerifiableFindings
                        origin={origin}
                        checkType={
                            history.check_type === 'mixed_content'
                                ? 'mixed_content'
                                : 'broken_links'
                        }
                        rows={notVerifiable}
                        pagination={
                            history.not_verifiable_pagination ?? undefined
                        }
                        findingActions={
                            history.check_type === 'broken_links'
                                ? findingActions
                                : undefined
                        }
                    />
                )}
            </CardContent>
        </Card>
    );
}
