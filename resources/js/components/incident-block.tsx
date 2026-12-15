import { TooltipHint, TruncatedText } from '@/components/truncated-text';
import InputError, { fieldErrorProps } from '@/components/input-error';
import { AbsoluteTime } from '@/components/absolute-time';
import { router, useForm, usePage } from '@inertiajs/react';
import {
    Fragment,
    useEffect,
    useMemo,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import { Mail, MessageSquareText, Repeat, Rocket, Shuffle } from 'lucide-react';
import { useDeployFacts, useDeployTitle } from '@/hooks/use-deploy-text';
import { useTranslation } from 'react-i18next';
import { EvidenceFacts } from '@/components/evidence-facts';
import {
    IncidentDeliveryRow,
    IncidentNotificationGroup,
} from '@/components/incident-notification-group';
import { StatusBadge, StatusDot } from '@/components/monitoring';
import { listCardPadding } from '@/components/ui/table';
import { SectionHeading } from '@/components/section-heading';
import { PageHeaderAction } from '@/components/page-header-actions';
import { CardToolbarActions } from '@/components/card-toolbar-actions';
import { PendingChanges } from '@/components/pending-changes';
import {
    Card,
    CardAction,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { FormSecondaryAction } from '@/components/form-section';
import { SheetForm } from '@/components/sheet-form';
import { SendToClientSheet } from '@/components/send-to-client-sheet';
import { Sheet } from '@/components/ui/sheet';
import {
    DropdownMenu,
    DropdownMenuTrigger,
    DropdownMenuContent,
    DropdownMenuItem,
} from '@/components/ui/dropdown-menu';
import { useBufferedChanges } from '@/hooks/use-buffered-changes';
import { ListFooter } from '@/components/list-footer';
import { useFormat } from '@/hooks/use-format';
import { type OwnRunResult } from '@/hooks/use-requested-run';
import { incidentCauseState, runState, statusLabels } from '@/lib/status';
import { incidentUrl } from '@/lib/incident-url';
import {
    alertPreview,
    note as saveNote,
    unsnooze,
    snooze,
} from '@/routes/incidents';
import { cn } from '@/lib/utils';
import { TextLink } from '@/components/text-link';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { index as maintenanceIndex } from '@/routes/maintenance';

type Preview = {
    subject: string;
    html: string;
    destination: {
        id: number;
        label: string;
        address: string;
        locale: string;
        timezone: string;
    };
};

/**
 * The incident block of a check page (heptapod-ui-rules Incident block): one episode, open or resolved, with its
 * timeline, internal note and Send incident to client. The check page around it shows the check's current state.
 */
export function IncidentBlock({
    block,
    site,
    client,
    mailDesign,
    maintenance,
    ownRun,
    focusOnMount,
}: {
    block: Heptapod.Data.Ui.IncidentBlockData;
    site: Heptapod.Data.Ui.SiteRowData;
    client: Heptapod.Data.Ui.ClientData;
    /** The site's current or next maintenance window: an open incident names an active one. */
    maintenance: Heptapod.Data.Ui.MaintenanceSiteHeaderData | null;
    /** The instance mail design: the preset of a new message in Send incident to client. */
    mailDesign: Heptapod.Contracts.Mail.MailDesign;
    ownRun: OwnRunResult | null;
    /** The page was opened for this incident (`?incident=`): scroll the block into view and focus its heading. */
    focusOnMount: boolean;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const { auth } = usePage().props;
    const [noteOpen, setNoteOpen] = useState(false);
    const [sendOpen, setSendOpen] = useState(false);
    const [actionsOpen, setActionsOpen] = useState(false);
    const [snoozeOpen, setSnoozeOpen] = useState(false);
    const [now, setNow] = useState(Date.now());
    const heading = useRef<HTMLHeadingElement>(null);
    // The incident is a single record: after the own run it shows the refetched state.
    const incidentRows = useMemo(() => [block.incident], [block.incident]);
    const incidentState = useBufferedChanges(
        incidentRows,
        (row) => row.id,
        block.incident.id,
        (row) => JSON.stringify({ ...row, duration_seconds: 0 }),
        'incident_block.incident',
        ownRun && { token: ownRun.attemptId, accepts: () => true },
    );
    const incident = incidentState.rows[0];
    if (!incident) throw new Error('Incident state missing.');
    const resolved = incident.resolved_at !== null;
    const deployTitle = useDeployTitle();
    const deployFacts = useDeployFacts();
    const timeline = useBufferedChanges(
        block.timeline,
        (entry) => entry.id,
        incident.id,
        (entry) => JSON.stringify(entry),
        'incident_block.timeline',
        ownRun && {
            token: ownRun.attemptId,
            accepts: (entry) =>
                ownRun.checkRunId !== null &&
                entry.event?.run_id === ownRun.checkRunId,
        },
    );
    const otherDeliveries = useBufferedChanges(
        block.other_deliveries,
        (delivery) => delivery.id,
        incident.id,
        (delivery) => JSON.stringify(delivery),
        'incident_block.other_deliveries',
        ownRun && { token: ownRun.attemptId, accepts: () => true },
    );
    const snoozedUntil =
        incident.snoozed_until && Date.parse(incident.snoozed_until) > now
            ? incident.snoozed_until
            : null;
    // An archived client's incidents stay readable but take no note or snooze (their write routes refuse them).
    const readOnly = client.archived_at !== null;
    const canSnooze = !readOnly && block.can_snooze && snoozedUntil === null;
    const canUnsnooze =
        !readOnly && block.can_unsnooze && snoozedUntil !== null;
    // No client holds the sites without a customer: there is no one to write to.
    const canSend = auth.canManageChannels && !client.is_internal;
    useEffect(() => {
        if (!focusOnMount) return;
        const block = heading.current?.closest('[data-incident-block]');
        if (!block) return;
        const scroll = () => block.scrollIntoView({ block: 'start' });
        scroll();
        heading.current?.focus({ preventScroll: true });
        // Lazy evidence above the block (cron tasks, charts) grows after the first paint: keep the block in view while
        // the page settles, until the user scrolls themselves.
        const resizes = new ResizeObserver(scroll);
        resizes.observe(document.body);
        const stop = () => resizes.disconnect();
        const timer = window.setTimeout(stop, 3000);
        const userScroll = ['wheel', 'touchmove', 'keydown'] as const;
        userScroll.forEach((type) =>
            window.addEventListener(type, stop, { once: true }),
        );
        return () => {
            stop();
            window.clearTimeout(timer);
            userScroll.forEach((type) =>
                window.removeEventListener(type, stop),
            );
        };
    }, []);
    useEffect(() => {
        // The "Snooze reminders" link of a reminder mail opens the choice.
        const openFromHash = () => {
            if (window.location.hash === '#snooze' && canSnooze) {
                setActionsOpen(true);
                setSnoozeOpen(true);
            }
        };
        openFromHash();
        window.addEventListener('hashchange', openFromHash);
        return () => window.removeEventListener('hashchange', openFromHash);
    }, [incident.id, canSnooze]);
    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 1000);
        return () => window.clearInterval(timer);
    }, []);
    const preview = useAlertPreview(incident.id);
    const duration = resolved
        ? incident.duration_seconds
        : Math.max(
              0,
              Math.floor(
                  (now - new Date(incident.started_at).getTime()) / 1000,
              ),
          );
    // A disabled check, a paused/deleted site or a move to another client closes an incident without a recovery (docs/ui.md).
    const closed =
        resolved &&
        (block.evidence.recovery_summary?.startsWith('incidents.resolution.') ??
            false);
    const opening = block.opening_presentation
        ? format.presentation(block.opening_presentation)
        : block.evidence.summary
          ? format.summary(
                block.evidence.summary,
                block.evidence.summary_params,
            )
          : null;
    const uptimeCheck = site.checks.find((check) => check.key === 'uptime');
    const day = (time: string) => format.date(time, { dateStyle: 'full' });
    // The window's end in its own time zone, when that differs from the viewer's.
    const maintenanceSourceTime = maintenance?.endsAt
        ? format.instantSourceTime(maintenance.endsAt, maintenance.timezone)
        : null;
    const pendingCount = Math.max(
        timeline.pendingCount,
        incidentState.pendingCount,
        otherDeliveries.pendingCount,
    );
    const notices = [
        incident.uptime_parent_incident_id !== null && uptimeCheck && (
            <TextLink
                key="uptime"
                className="text-sm"
                href={incidentUrl(site.id, {
                    id: incident.uptime_parent_incident_id,
                    check_id: uptimeCheck.id,
                })}
            >
                {t('View the uptime incident')}
            </TextLink>
        ),
        incident.affected_checks.length > 0 && (
            <p key="affected" className="text-sm text-muted-foreground">
                {t(
                    resolved
                        ? 'notifications.rechecking'
                        : 'notifications.also_affected',
                    {
                        checks: incident.affected_checks
                            .map((key) => t(`checks.${key}.label`))
                            .join(', '),
                    },
                )}
            </p>
        ),
        block.deploy_attribution && (
            <p
                key="deploy"
                className="text-sm break-words text-muted-foreground"
                data-deploy-attribution
            >
                {block.deploy_attribution.ref
                    ? t('deploys.attribution', {
                          minutes: format.number(
                              block.deploy_attribution.minutes,
                          ),
                          ref: block.deploy_attribution.ref,
                      })
                    : t('deploys.attribution_unnamed', {
                          minutes: format.number(
                              block.deploy_attribution.minutes,
                          ),
                      })}
            </p>
        ),
        block.opened_during_maintenance && (
            <p key="maintenance" className="text-sm text-muted-foreground">
                {t('Opened during maintenance (alerts muted)')}
            </p>
        ),
        !resolved && maintenance?.state === 'active' && (
            <Alert
                key="maintenance-active"
                tone="info"
                action={
                    <TextLink
                        href={maintenanceIndex.url({
                            query: { site_id: site.id },
                        })}
                    >
                        {t('Show maintenance windows')}
                    </TextLink>
                }
            >
                <AlertTitle>{t('Maintenance active')}</AlertTitle>
                <AlertDescription>
                    <p>
                        {maintenance.endsAt && (
                            <>
                                {t('Ends')}{' '}
                                <AbsoluteTime value={maintenance.endsAt} />
                                {maintenanceSourceTime &&
                                    ` ${maintenanceSourceTime}`}
                                {' · '}
                            </>
                        )}
                        {t(
                            maintenance.muteAlerts
                                ? 'Active maintenance mutes alerts.'
                                : 'Active maintenance does not mute alerts.',
                        )}
                    </p>
                </AlertDescription>
            </Alert>
        ),
    ].filter(Boolean);
    return (
        <Card
            className="scroll-mt-4 overflow-hidden"
            data-incident-block={incident.id}
        >
            <CardHeader>
                <CardTitle>
                    <SectionHeading
                        ref={heading}
                        tabIndex={-1}
                        className="outline-none"
                    >
                        {t('Incident #:id', {
                            id: format.number(incident.id),
                        })}
                    </SectionHeading>
                    {resolved ? (
                        <StatusBadge
                            state="ok"
                            label={closed ? 'Closed' : 'Resolved'}
                        />
                    ) : (
                        <StatusBadge state={incidentCauseState(incident)} />
                    )}
                </CardTitle>
                <CardDescription>
                    <EpisodeMetaFacts
                        facts={
                            resolved
                                ? [
                                      <>
                                          {t(
                                              closed
                                                  ? 'Closed after'
                                                  : 'Resolved after',
                                          )}{' '}
                                          <span className="font-mono tabular-nums">
                                              {format.duration(duration)}
                                          </span>
                                      </>,
                                      <>
                                          <AbsoluteTime
                                              value={incident.started_at}
                                          />{' '}
                                          →{' '}
                                          <AbsoluteTime
                                              value={incident.resolved_at ?? ''}
                                          />
                                      </>,
                                  ]
                                : [
                                      <>
                                          {t('incidents.state.open')}{' '}
                                          <span
                                              className="font-mono tabular-nums"
                                              data-incident-duration
                                          >
                                              {format.duration(duration)}
                                          </span>
                                      </>,
                                      <>
                                          {t('Since').toLocaleLowerCase()}{' '}
                                          <AbsoluteTime
                                              value={incident.started_at}
                                          />
                                      </>,
                                  ]
                        }
                    />
                </CardDescription>
                {(canSnooze || canUnsnooze || canSend) && (
                    <CardAction>
                        <CardToolbarActions
                            menu={{
                                open: actionsOpen,
                                setOpen: setActionsOpen,
                            }}
                        >
                            {canSnooze && (
                                <DropdownMenu
                                    open={snoozeOpen}
                                    onOpenChange={setSnoozeOpen}
                                    modal={false}
                                >
                                    <DropdownMenuTrigger asChild>
                                        <PageHeaderAction variant="outline">
                                            {t('Snooze reminders')}
                                        </PageHeaderAction>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        {(
                                            [
                                                ['1 hour', 60],
                                                ['1 day', 1440],
                                                ['7 days', 10080],
                                            ] as const
                                        ).map(([label, minutes]) => (
                                            <DropdownMenuItem
                                                key={minutes}
                                                onSelect={() =>
                                                    router.post(
                                                        snooze.url(incident.id),
                                                        { minutes },
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                {t(label)}
                                            </DropdownMenuItem>
                                        ))}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                            {canUnsnooze && (
                                <PageHeaderAction
                                    variant="outline"
                                    onClick={() =>
                                        router.delete(
                                            unsnooze.url(incident.id),
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {t('Resume reminders')}
                                </PageHeaderAction>
                            )}
                            {canSend && (
                                <PageHeaderAction
                                    variant="outline"
                                    onClick={() => setSendOpen(true)}
                                >
                                    {t('client_messages.send_incident_action')}
                                </PageHeaderAction>
                            )}
                        </CardToolbarActions>
                    </CardAction>
                )}
            </CardHeader>
            {(notices.length > 0 || pendingCount > 0) && (
                <EpisodeSection className="space-y-2">
                    {notices}
                    <PendingChanges
                        count={pendingCount}
                        apply={() => {
                            timeline.apply();
                            incidentState.apply();
                            otherDeliveries.apply();
                        }}
                    />
                </EpisodeSection>
            )}
            {resolved && (
                <EpisodeEvidence
                    block={block}
                    closed={closed}
                    opening={opening}
                />
            )}
            <EpisodeSection
                title={t('Timeline')}
                aside={
                    <span className="text-xs text-muted-foreground">
                        <AbsoluteTime
                            value={incident.started_at}
                            mode="calendarDate"
                        />{' '}
                        →{' '}
                        {incident.resolved_at ? (
                            <AbsoluteTime
                                value={incident.resolved_at}
                                mode="calendarDate"
                            />
                        ) : (
                            t('Now')
                        )}
                    </span>
                }
            >
                {incident.held_after_recovery && incident.next_run_at && (
                    <TooltipHint content={format.exact(incident.next_run_at)}>
                        <p
                            role="status"
                            className="text-sm text-muted-foreground"
                        >
                            {t('Re-checking after recovery · next run :time', {
                                time: format.timestamp(incident.next_run_at),
                            })}
                        </p>
                    </TooltipHint>
                )}
                {snoozedUntil && (
                    <p role="status" className="text-sm text-muted-foreground">
                        {t('Reminders snoozed until')} ·{' '}
                        <AbsoluteTime value={snoozedUntil} />
                    </p>
                )}
                <ol>
                    {timeline.rows.map((entry, index) => {
                        const previous = timeline.rows[index - 1];
                        const Icon = entry.notification_group
                            ? entry.notification_group.event_type ===
                              'incident.still_down'
                                ? Repeat
                                : Mail
                            : entry.deploy
                              ? Rocket
                              : entry.note !== null
                                ? MessageSquareText
                                : Shuffle;
                        return (
                            <li key={entry.id}>
                                {(!previous ||
                                    day(previous.time) !== day(entry.time)) && (
                                    <h3 className="pt-2 pb-3 text-xs font-medium text-muted-foreground">
                                        {day(entry.time)}
                                    </h3>
                                )}
                                <div className="grid grid-cols-[4rem_1.25rem_minmax(0,1fr)] gap-x-3 pb-5">
                                    <AbsoluteTime
                                        value={entry.time}
                                        mode="eventTime"
                                        className="pt-0.5 text-right font-mono text-xs text-muted-foreground"
                                    />
                                    <div className="relative flex justify-center border-l">
                                        <span className="absolute -left-2.5 flex size-5 items-center justify-center bg-card">
                                            {entry.event?.type ===
                                            'incident.opened' ? (
                                                <StatusDot
                                                    state={incidentCauseState({
                                                        check: incident.check,
                                                        cause:
                                                            entry.event
                                                                .severity ===
                                                            'error'
                                                                ? 'errored'
                                                                : 'failed',
                                                    })}
                                                    label={t('incident.opened')}
                                                />
                                            ) : entry.event?.type ===
                                              'incident.resolved' ? (
                                                <StatusDot
                                                    state="ok"
                                                    label={t(
                                                        'incident.resolved',
                                                    )}
                                                />
                                            ) : (
                                                <Icon
                                                    className="size-3.5 text-muted-foreground"
                                                    aria-hidden="true"
                                                />
                                            )}
                                        </span>
                                    </div>
                                    {entry.notification_group ? (
                                        <IncidentNotificationGroup
                                            group={entry.notification_group}
                                            incident={incident}
                                            expanded={
                                                block.expanded_notifications
                                            }
                                            previewAvailable={
                                                block.alert_preview_available
                                            }
                                            onPreview={preview.show}
                                        />
                                    ) : entry.event ? (
                                        <div className="space-y-1 text-sm">
                                            <p className="font-medium">
                                                {t(entry.event.type)}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {entry.event.type ===
                                                    'incident.opened' && opening
                                                    ? `${t('Observed at opening')}: ${opening}`
                                                    : entry.event.message}
                                            </p>
                                        </div>
                                    ) : entry.deploy ? (
                                        <div className="space-y-1 text-sm">
                                            <p className="font-medium break-words">
                                                {deployTitle(entry.deploy)}
                                            </p>
                                            <p className="text-xs break-words text-muted-foreground">
                                                {deployFacts(entry.deploy)}
                                            </p>
                                        </div>
                                    ) : entry.note !== null ? (
                                        <div className="space-y-1 text-sm">
                                            <p className="font-medium">
                                                {t('Note by {{name}}', {
                                                    name:
                                                        entry.note_author ??
                                                        t('Team'),
                                                })}
                                            </p>
                                            <p className="border-l-2 pl-3 text-xs break-words whitespace-pre-wrap text-muted-foreground">
                                                {entry.note}
                                            </p>
                                        </div>
                                    ) : null}
                                </div>
                            </li>
                        );
                    })}
                </ol>
                {!resolved && (
                    <div className="flex items-center gap-3 border-t pt-3 text-xs text-muted-foreground">
                        <AbsoluteTime
                            value={new Date(now).toISOString()}
                            mode="time"
                            className="font-mono"
                        />
                        <StatusDot state="pending" label={t('Now')} />
                        <span>
                            {t('Now')} · {t('incidents.state.open')}{' '}
                            {format.duration(duration)}
                        </span>
                    </div>
                )}
            </EpisodeSection>
            <EpisodeSection
                title={t('Internal note')}
                aside={
                    !readOnly && (
                        <FormSecondaryAction onClick={() => setNoteOpen(true)}>
                            {t(block.internal_note ? 'Edit note' : 'Add note')}
                        </FormSecondaryAction>
                    )
                }
            >
                {block.internal_note ? (
                    <p className="text-sm break-words whitespace-pre-wrap">
                        {block.internal_note}
                    </p>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        {t('No note yet.')}
                    </p>
                )}
                {block.internal_note !== null && block.note_updated_at && (
                    <p className="text-xs text-muted-foreground">
                        {t('Note by {{name}}', {
                            name: block.note_author ?? t('Team'),
                        })}{' '}
                        · <AbsoluteTime value={block.note_updated_at} />
                    </p>
                )}
                <p className="text-xs text-muted-foreground">
                    {t('Team only. Never sent to the client.')}
                </p>
            </EpisodeSection>
            {otherDeliveries.rows.length > 0 && (
                <EpisodeSection title={t('Other notifications')}>
                    <ol className="space-y-4 text-sm">
                        {otherDeliveries.rows.map((delivery) => (
                            <li key={delivery.id}>
                                <IncidentDeliveryRow
                                    delivery={delivery}
                                    previewAvailable={
                                        block.alert_preview_available
                                    }
                                    onPreview={preview.show}
                                />
                            </li>
                        ))}
                    </ol>
                    <ListFooter
                        count={t('{{count}} notifications', {
                            count: block.other_deliveries_pagination.total,
                            formattedCount: format.number(
                                block.other_deliveries_pagination.total,
                            ),
                        })}
                        pagination={block.other_deliveries_pagination}
                        only={[
                            'incident_block.other_deliveries',
                            'incident_block.other_deliveries_pagination',
                        ]}
                    />
                </EpisodeSection>
            )}
            {noteOpen && (
                <IncidentNoteSheet
                    incidentId={incident.id}
                    note={block.internal_note ?? ''}
                    onClose={() => setNoteOpen(false)}
                />
            )}
            {canSend && sendOpen && (
                <SendToClientSheet
                    open
                    onOpenChange={setSendOpen}
                    client={client}
                    subject={{ kind: 'incident', incident_id: incident.id }}
                    initialDesign={mailDesign}
                />
            )}
            {preview.dialog}
        </Card>
    );
}

/** One part of the block below its header: an optional heading with its control, then the content. */
function EpisodeSection({
    title,
    aside,
    className,
    children,
}: {
    title?: string;
    aside?: ReactNode;
    className?: string;
    children: ReactNode;
}) {
    return (
        <section
            className={cn(
                'space-y-3 border-t border-border-soft p-4 first-of-type:border-t-0',
                className,
            )}
        >
            {title && (
                <div className="flex min-h-8 items-center justify-between gap-3">
                    <SectionHeading level={3}>{title}</SectionHeading>
                    {aside}
                </div>
            )}
            {children}
        </section>
    );
}

/** The alert email of a timeline event, regenerated by the server and shown in a sandboxed frame. */
function useAlertPreview(incidentId: number) {
    const { t } = useTranslation();
    const [preview, setPreview] = useState<Preview | null>(null);
    const [error, setError] = useState(false);
    const [loading, setLoading] = useState(false);
    const [open, setOpen] = useState(false);
    const request = useRef<AbortController | null>(null);
    useEffect(() => () => request.current?.abort(), []);
    const show = async (eventId: number) => {
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        setOpen(true);
        setLoading(true);
        setPreview(null);
        setError(false);
        try {
            const response = await fetch(
                alertPreview.url({ incident: incidentId, event: eventId }),
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                },
            );
            if (!response.ok)
                throw new Error(`Alert preview failed: ${response.status}`);
            const value: unknown = await response.json();
            if (
                value === null ||
                typeof value !== 'object' ||
                !('subject' in value) ||
                typeof value.subject !== 'string' ||
                !('html' in value) ||
                typeof value.html !== 'string' ||
                !('destination' in value) ||
                value.destination === null ||
                typeof value.destination !== 'object' ||
                !('address' in value.destination) ||
                typeof value.destination.address !== 'string'
            )
                throw new Error('Alert preview response is invalid.');
            if (!controller.signal.aborted) setPreview(value as Preview);
        } catch (failure) {
            if (!controller.signal.aborted) {
                console.error(failure);
                setError(true);
            }
        } finally {
            if (request.current === controller) setLoading(false);
        }
    };
    const dialog = (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) request.current?.abort();
                setOpen(next);
            }}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-4xl">
                <DialogHeader>
                    <DialogTitle>{t('Alert email preview')}</DialogTitle>
                    <DialogDescription>
                        {t(
                            'Email preview generated from this event. Historical sent content may differ.',
                        )}
                        {preview && (
                            <span className="mt-1 block">
                                {`${preview.destination.label} · ${preview.destination.address} · ${preview.destination.timezone}`}
                            </span>
                        )}
                    </DialogDescription>
                </DialogHeader>
                {loading && (
                    <p className="text-sm text-muted-foreground">
                        {t('Loading')}
                    </p>
                )}
                <InputError
                    message={error ? 'Alert preview could not load.' : null}
                />
                {preview && (
                    <>
                        <p className="text-sm font-medium break-words">
                            {preview.subject}
                        </p>
                        <iframe
                            sandbox=""
                            srcDoc={preview.html}
                            title={t('Alert email preview')}
                            className="h-[55vh] w-full rounded-md border bg-white"
                        />
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
    return { show: (eventId: number) => void show(eventId), dialog };
}

function IncidentNoteSheet({
    incidentId,
    note,
    onClose,
}: {
    incidentId: number;
    note: string;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const form = useForm({ note });
    return (
        <Sheet
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) onClose();
            }}
        >
            <SheetForm
                title={t('Internal note')}
                description={t(
                    'Only your team sees this note; clients never do.',
                )}
                aria-busy={form.processing}
                onSubmit={(event) => {
                    event.preventDefault();
                    form.put(saveNote.url(incidentId), {
                        preserveScroll: true,
                        onSuccess: onClose,
                    });
                }}
                actions={{
                    kind: 'edit',
                    dirty: form.isDirty,
                    busy: form.processing,
                    onCancel: onClose,
                }}
            >
                <Textarea
                    id="incident-note"
                    aria-label={t('Internal note')}
                    {...fieldErrorProps('incident-note', form.errors.note)}
                    value={form.data.note}
                    maxLength={10000}
                    onChange={(event) =>
                        form.setData('note', event.target.value)
                    }
                    placeholder={t('What happened, what did you try?')}
                />
                <InputError field="incident-note" message={form.errors.note} />
            </SheetForm>
        </Sheet>
    );
}

/**
 * The episode meta facts on one text line: " · " only between facts. Each separator stays with the fact before it, so a
 * wrapped line never starts with a separator.
 */
function EpisodeMetaFacts({ facts }: { facts: ReactNode[] }) {
    return (
        <span>
            {facts.map((fact, index) => (
                <Fragment key={index}>
                    <span className="whitespace-nowrap">
                        {fact}
                        {index < facts.length - 1 && (
                            <span aria-hidden="true">{'\u00a0·'}</span>
                        )}
                    </span>{' '}
                </Fragment>
            ))}
        </span>
    );
}

/**
 * Episode-scoped evidence built only from the incident's retained facts: the opening snapshot, the recovery or
 * administrative close, and the check results between first failure and close. Never the check's current state.
 */
function EpisodeEvidence({
    block,
    closed,
    opening,
}: {
    block: Heptapod.Data.Ui.IncidentBlockData;
    closed: boolean;
    opening: string | null;
}) {
    const { t } = useTranslation();
    const format = useFormat();
    const { evidence } = block;
    const goodResults = evidence.retained_good_results_since_recovery;
    const rows = [
        ...(opening
            ? [{ label: t('Observed at opening'), value: opening }]
            : []),
        ...(evidence.opened_at
            ? [
                  {
                      label: t('Opening run'),
                      mono: true,
                      value: <AbsoluteTime value={evidence.opened_at} />,
                  },
              ]
            : []),
        ...(evidence.recovered_at
            ? [
                  {
                      label: t(closed ? 'Closed at' : 'First good result'),
                      mono: true,
                      value: <AbsoluteTime value={evidence.recovered_at} />,
                  },
              ]
            : []),
        ...(evidence.recovery_summary
            ? [
                  {
                      label: t(closed ? 'Resolution reason' : 'Observed'),
                      value: format.summary(
                          evidence.recovery_summary,
                          evidence.recovery_summary_params,
                      ),
                  },
              ]
            : []),
        ...(!closed && goodResults !== null
            ? [
                  {
                      label: t('Retained good results'),
                      mono: true,
                      value: `${format.number(goodResults)}${evidence.good_results_capped ? '+' : ''}`,
                  },
              ]
            : []),
    ];
    return (
        <EpisodeSection title={t('Evidence at close')}>
            {rows.length > 0 ? (
                <EvidenceFacts rows={rows} />
            ) : (
                <p className="text-sm text-muted-foreground">
                    {t('No evidence retained for this incident.')}
                </p>
            )}
            {block.runs.length > 0 && (
                <div className="space-y-2">
                    <SectionHeading level={4}>
                        {t('Results during the incident')}
                    </SectionHeading>
                    <ul className="divide-y rounded-lg border">
                        {block.runs.map((run) => {
                            const text = run.presentation
                                ? format.presentation(run.presentation)
                                : run.summary
                                  ? format.summary(
                                        run.summary,
                                        run.summary_params,
                                    )
                                  : t('No result');
                            const state = runState(
                                block.incident.check,
                                run.result,
                            );
                            return (
                                <li
                                    key={run.id}
                                    className={cn(
                                        'flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-xs',
                                        listCardPadding,
                                    )}
                                >
                                    <AbsoluteTime
                                        value={run.ended_at}
                                        className="text-muted-foreground"
                                    />
                                    <StatusDot
                                        state={state}
                                        label={t(statusLabels[state])}
                                    />
                                    <TruncatedText content={text}>
                                        <span className="min-w-0 flex-1 truncate">
                                            {text}
                                        </span>
                                    </TruncatedText>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}
        </EpisodeSection>
    );
}
