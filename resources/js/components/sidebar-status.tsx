import { useTranslation } from 'react-i18next';
import {
    runOutcomeWord,
    runProgress,
    useRunDetail,
    type RunLifecycle,
    type RunOutcome,
    type RunProgress,
} from '@/components/run-family';
import { useFormat } from '@/hooks/use-format';
import { useRunningNow } from '@/hooks/use-running-now';
import { checkTypes } from '@/lib/check-types';
import { index as runsIndex } from '@/routes/system/runs';

export const manualRunsHref = runsIndex.url({ query: { started: 'manual' } });

/** One run in flight or just finished, whatever ran: a check run, an import or a backup. */
type FooterRun = {
    key: string;
    lifecycle: RunLifecycle;
    outcome: RunOutcome | undefined;
    progress: RunProgress | undefined;
    label: string;
    secondary: string | undefined;
    mine: boolean;
    href: string;
};

/** Every run, in order: the viewer's results first, then the viewer's runs in flight, then everyone else's. */
export function useFooterRuns(): { rows: FooterRun[]; total: number } {
    const { t } = useTranslation();
    const format = useFormat();
    const detail = useRunDetail();
    const { runs, activeChecks } = useRunningNow();
    const rows = runs
        .map((run): FooterRun => ({
            key: run.key,
            lifecycle: run.lifecycle,
            outcome: run.outcome,
            progress: run.state ? runProgress(run.state) : undefined,
            label: run.check
                ? `${t(checkTypes[run.check.check_type].label)} · ${run.check.site_name}`
                : run.kind === 'import'
                  ? t('run.import')
                  : t('run.backup'),
            secondary:
                run.lifecycle === 'finished'
                    ? t(runOutcomeWord[run.outcome!])
                    : run.state
                      ? detail(run.state, { narrow: true })
                      : run.lifecycle === 'running' && run.at
                        ? t('run.since', { time: format.time(run.at) })
                        : undefined,
            mine: run.mine,
            href: run.href,
        }))
        .sort((a, b) => rank(a) - rank(b));
    const shownChecks = runs.filter((run) => run.state).length;
    // Check runs beyond the shared page of rows count too; imports and the backup are all in the data.
    return {
        rows,
        total: rows.length + Math.max(0, activeChecks - shownChecks),
    };
}

const rank = (row: FooterRun) =>
    row.lifecycle === 'finished' ? 0 : row.mine ? 1 : 2;

/**
 * Says to screen readers what runs and what just finished; the phone header shows the same runs as one glyph. Only this
 * summary is announced, never each progress tick. It stays mounted while idle, so the first run is announced; a region
 * that mounts filled may not be.
 */
export function RunAnnouncer() {
    const { t } = useTranslation();
    const { rows } = useFooterRuns();
    const count = (lifecycle: RunLifecycle) =>
        rows.filter((row) => row.lifecycle === lifecycle).length;
    const summary = [
        ...rows
            .filter((row) => row.lifecycle === 'finished')
            .map((row) => `${row.label}: ${row.secondary}`),
        ...(count('running')
            ? [t('run.summary.running', { count: count('running') })]
            : []),
        ...(count('queued')
            ? [t('run.summary.queued', { count: count('queued') })]
            : []),
    ].join(' · ');
    return (
        <p role="status" aria-live="polite" className="sr-only">
            {summary}
        </p>
    );
}
