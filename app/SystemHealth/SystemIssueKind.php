<?php

declare(strict_types=1);

namespace Heptapod\SystemHealth;

use Heptapod\Enums\Capability;
use Heptapod\Enums\HealthStatus;
use Heptapod\Models\User;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A condition of the instance itself that Owners must hear about. Open and recovery rules live in EvaluateSystemIssues. */
#[TypeScript]
enum SystemIssueKind: string
{
    case CheckNotFresh = 'check_not_fresh';
    case DiskSpaceLow = 'disk_space_low';
    case MaintenanceFailed = 'maintenance_failed';
    case BackupFailed = 'backup_failed';
    case BackupStale = 'backup_stale';
    case SchedulerStale = 'scheduler_stale';
    case ChecksNotRunning = 'checks_not_running';
    case MailLogOnly = 'mail_log_only';
    case MailTransportDead = 'mail_transport_dead';
    case NotificationsStalled = 'notifications_stalled';
    case ChannelFailing = 'channel_failing';
    case MonitorOutage = 'monitor_outage';
    case SiteDeletionStuck = 'site_deletion_stuck';
    case ChecksWaitingForEngine = 'checks_waiting_for_engine';
    // Heptapod's own host (System → Server): its open server issues, mirrored (HostServer). Scope: the mount, else empty.
    case HostNoReport = 'host_no_report';
    case HostDiskFull = 'host_disk_full';
    case HostMemoryLow = 'host_memory_low';
    case HostLoadHigh = 'host_load_high';
    // A reboot the own host has needed for its reboot_pending_days: a quiet Warning (quiet()).
    case HostRebootPending = 'host_reboot_pending';

    /** @param array<string, int|string|null> $details */
    public function titleKey(array $details = []): string
    {
        return match ($this) {
            self::CheckNotFresh => 'system_issue.check_not_fresh.title',
            self::DiskSpaceLow => ($details['severity'] ?? null) === 'unreadable' ? 'system_issue.disk_space.unreadable.title' : 'system_issue.disk_space.low.title',
            self::MaintenanceFailed => 'Check history maintenance is failing or stuck',
            self::BackupFailed => 'The last backup failed',
            self::BackupStale => 'No successful backup for more than 26 hours',
            self::SchedulerStale => 'The scheduler or the check dispatcher stopped',
            self::ChecksNotRunning => 'No check has finished for more than ten minutes',
            self::MailLogOnly => ($details['mode'] ?? 'local') === 'mixed' ? 'Some email may only be logged' : 'Email delivery is not configured',
            self::MailTransportDead => 'Email delivery is failing',
            self::NotificationsStalled => 'Notifications are not being sent',
            self::ChannelFailing => 'A notification channel has failed for 24 hours',
            self::MonitorOutage => ($details['mode'] ?? null) === 'dns'
                ? 'system_issue.monitor_outage.dns.title'
                : 'system_issue.monitor_outage.network.title',
            self::SiteDeletionStuck => 'A site deletion is not finishing',
            self::ChecksWaitingForEngine => 'Checks wait for the stopped check engine',
            self::HostNoReport, self::HostDiskFull, self::HostMemoryLow, self::HostLoadHigh, self::HostRebootPending => 'system_issue.'.$this->value.'.title',
        };
    }

    /** @param array<string, int|string|null> $details */
    public function actionKey(array $details = []): string
    {
        return match ($this) {
            self::CheckNotFresh => 'system_issue.check_not_fresh.action',
            // An unreadable path names its typed reason (DiskReadFailure), the same sentence System health shows.
            self::DiskSpaceLow => ($details['severity'] ?? null) === 'unreadable'
                ? 'disk.read_failure.'.(is_string($details['reason'] ?? null) ? $details['reason'] : DiskReadFailure::ReadFailed->value)
                : 'Check the path and its free space. Warning below 20%; critical below 10%.',
            self::MaintenanceFailed => 'Rollups and retention stop until a run succeeds. Read the scheduler log for the maintain-check-data command.',
            self::BackupFailed => 'Check the backup disk and its credentials, then start a backup in System › Updates & backups.',
            self::BackupStale => 'Backups run daily at 02:30 UTC. Check that the scheduler runs and the backup disk is reachable.',
            self::SchedulerStale => 'Checks, maintenance and backups do not run. Restart the scheduler and dispatcher services.',
            self::ChecksNotRunning => 'Checks are due but no results arrive. Check that the worker service exists and is running.',
            self::MailLogOnly => ($details['mode'] ?? 'local') === 'mixed' ? 'Remove log and array members from the mail transport to guarantee real delivery attempts.' : 'Set MAIL_MAILER to an SMTP or API transport. Until then no email leaves this instance.',
            self::MailTransportDead => 'No email reaches anyone. Check the SMTP host, port and credentials. A recovery email follows when sending works again.',
            self::NotificationsStalled => 'Alerts have waited more than ten minutes to be sent. Check that the worker service is running and read its log for errors.',
            self::ChannelFailing => 'Every send to this channel has failed for a day. Check its settings and use Send test. Alerts that fail for 24 hours are given up.',
            self::MonitorOutage => ($details['mode'] ?? null) === 'dns'
                ? 'system_issue.monitor_outage.dns.action'
                : 'system_issue.monitor_outage.network.action',
            self::SiteDeletionStuck => 'A deleted site stays paused until its history is removed. Check that the worker service is running and read its log for PurgeDeletedSite.',
            self::ChecksWaitingForEngine => 'Broken link, mixed content and sitemap checks wait until the check engine runs again, because no PHP worker runs them. Start the engine service, or set HEPTAPOD_CRAWL_CONCURRENCY to 1 or more.',
            self::HostNoReport, self::HostDiskFull, self::HostMemoryLow, self::HostLoadHigh, self::HostRebootPending => 'system_issue.'.$this->value.'.action',
        };
    }

    /** @return array{action_key: string, href: string} */
    public function navigationAction(?User $user): array
    {
        if ($this === self::MailLogOnly && $user instanceof User && Capability::ManageInstance->allows($user)) {
            return ['action_key' => 'Open mail settings', 'href' => route('settings.email.edit')];
        }
        if ($user instanceof User && Capability::Manage->allows($user)) {
            return $this->onHost()
                ? ['action_key' => 'system_issue.open_host_server', 'href' => route('system.server.show')]
                : ['action_key' => 'Open System health', 'href' => route('system.health')];
        }

        return ['action_key' => 'Learn more', 'href' => $this === self::MailLogOnly
            ? 'https://heptapod.app/docs/notifications#email-setup'
            : 'https://heptapod.app/docs/deploy/hetzner'];
    }

    public function severity(): HealthStatus
    {
        return match ($this) {
            // A full disk can stop PostgreSQL and so all monitoring; memory, load and a silent agent only warn.
            self::SchedulerStale, self::ChecksNotRunning, self::MailTransportDead, self::NotificationsStalled, self::MonitorOutage, self::HostDiskFull => HealthStatus::Down,
            default => HealthStatus::Warn,
        };
    }

    /** An issue of the own host (the one Heptapod runs on), mirrored from its server issues (HostServer). */
    public function onHost(): bool
    {
        return in_array($this, [self::HostNoReport, self::HostDiskFull, self::HostMemoryLow, self::HostLoadHigh, self::HostRebootPending], true);
    }

    /**
     * A Warning that only System health and System → Server show: routine maintenance left undone, not a fault. Its
     * opening reaches no channel, and it is not in the mark, on Status or among Incidents.
     */
    public function quiet(): bool
    {
        return $this === self::HostRebootPending;
    }

    /** @return list<string> the values of the quiet() kinds, for queries */
    public static function quietValues(): array
    {
        return array_values(array_map(static fn (self $kind): string => $kind->value, array_filter(self::cases(), static fn (self $kind): bool => $kind->quiet())));
    }

    /**
     * A log/array mailer and a dead transport cannot deliver the opening mail, so those kinds open on non-mail System
     * channels only. A recovered log-only mailer was never announced by mail, so its recovery is not mailed either.
     */
    public function mailsOnOpen(): bool
    {
        return ! in_array($this, [self::MailLogOnly, self::MailTransportDead], true);
    }
}
