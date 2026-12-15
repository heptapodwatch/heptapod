<?php

declare(strict_types=1);

namespace Heptapod\Events\Notifications;

use Carbon\CarbonImmutable;
use Heptapod\Actions\BuildAlertMailContext;
use Heptapod\Checks\CheckRunPresentations;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\Mail\AlertMailContext;
use Heptapod\Contracts\Mail\MailEvidenceProvider;
use Heptapod\Contracts\Notifications\AlertMessage;
use Heptapod\Contracts\Notifications\AlertSeverity;
use Heptapod\Contracts\SecretRedactor;
use Heptapod\Enums\NotificationCategory;
use Heptapod\Enums\RecipientKind;
use Heptapod\Enums\RetainedAlert;
use Heptapod\Events\EventFacts;
use Heptapod\Incidents\UptimeDependencies;
use Heptapod\Models\Deploy;
use Heptapod\Models\Event;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\Site;
use Heptapod\Models\SiteRepository;
use Heptapod\Queries\DeployReader;
use Heptapod\Support\RedactionContext;

final readonly class NotificationMessage
{
    public function __construct(private NotificationEventTypes $types, private UptimeDependencies $dependencies, private BuildAlertMailContext $mailContexts, private CheckRunPresentations $presentations, private DigestMail $digests, private CatchUpMail $catchUps, private RetainedEventMail $retainedMails, private CheckRegistry $registry, private DeployReader $deploys, private DeployAlertMail $deployMails) {}

    /** Alerts whose live mail evidence cannot be shown honestly get the retained-facts mail; null means the add-on evidence mail. */
    private function retainedAlert(Event $event, AlertSeverity $severity): ?RetainedAlert
    {
        // DeliveryPlan sends no alert whose check was removed, and an incident (the preview's subject) goes with its check.
        $type = ($event->check ?? throw new \LogicException('An alert mail is built for an existing check.'))->type;

        return match (true) {
            // Stopped monitoring and a check with nothing left to check close the incident without a measured recovery.
            $event->type === 'incident.resolved' && isset(EventFacts::fromEvent($event)->summaryParams['resolution_key']) => RetainedAlert::ClosedWithoutRecovery,
            ! in_array($type, $this->registry->keys(), true) || ! $this->registry->get($type) instanceof MailEvidenceProvider => RetainedAlert::EvidenceUnavailable,
            // New reminders are uptime outages only; a retained non-uptime or check-error reminder keeps a reminder tone.
            $event->type === 'incident.still_down' && ($type !== CheckKey::Uptime || $severity !== AlertSeverity::Down) => RetainedAlert::Reminder,
            default => null,
        };
    }

    /**
     * The site's repository links for the team's and personal channels; a client channel never gets them.
     *
     * @return list<array{url: string, label: string|null}>
     */
    private function repositories(Site $site, ?NotificationDestination $destination): array
    {
        if (! $destination instanceof NotificationDestination || $destination->recipient_kind === RecipientKind::Client) {
            return [];
        }

        return array_values($site->repositories()->get()->map(static fn (SiteRepository $repository): array => ['url' => $repository->url, 'label' => $repository->label])->all());
    }

    /** A deploy alert (RecordDeployAlerts): no check and no incident, the site and the ref of the deploy only. */
    private function deployAlert(Event $event, Site $site, ?NotificationDestination $destination): AlertMessage
    {
        $failed = $event->type === Deploy::FailedAlert;
        $ref = is_string($event->payload['ref'] ?? null) ? $event->payload['ref'] : null;
        $variant = ($failed ? 'failed' : 'recovered').($ref === null ? '_unnamed' : '');
        $refParam = $ref === null ? [] : ['ref' => $ref];
        $client = $site->client ?? throw new \LogicException('Alert site must have a client.');
        $context = RedactionContext::forSite($site, null);

        return new AlertMessage($event->id, $failed ? AlertSeverity::Down : AlertSeverity::Recovered, 'deploys.alert.'.$variant.'_title',
            ['site' => $site->displayName(), ...$refParam], 'deploys.alert.'.$variant.'_summary', $refParam, $site->id, $site->displayName(),
            SecretRedactor::redact($site->url, $context->secrets, $context->urls), null, $event->occurred_at->utc(), null, $failed ? 'failed' : null,
            route('sites.show', ['site' => $site->id]),
            clientName: $destination?->channel === 'mail' ? $client->displayName($destination->effectiveLocale()) : $client->name,
            mail: $destination?->channel === 'mail' ? $this->deployMails->build($event, $destination) : null,
            repositories: $this->repositories($site, $destination));
    }

    /** $category is the delivery's retained category; it outlives an uninstalled add-on, whose routing keys are gone. */
    public function build(Event $event, ?NotificationDestination $destination = null, ?NotificationCategory $category = null, bool $foldedRecovery = false): AlertMessage
    {
        if ($event->type === 'notification.digest') {
            $count = $event->payload['count'] ?? null;
            $sites = $event->payload['sites'] ?? null;
            if (! is_int($count) || ! is_string($sites)) {
                throw new \LogicException('Invalid digest payload.');
            }

            $remaining = $event->payload['remaining_sites'] ?? 0;
            if (! is_int($remaining) || $remaining < 0) {
                throw new \LogicException('Invalid digest remaining-site count.');
            }

            return new AlertMessage($event->id, AlertSeverity::Info, 'notifications.digest_title', [],
                $remaining > 0 ? 'notifications.digest_summary_more' : 'notifications.digest_summary', ['count' => $count, 'sites' => $sites, 'remaining' => $remaining],
                0, 'Heptapod', config()->string('app.url'), null, $event->occurred_at->utc(), null, null, route('status'),
                mail: $destination?->channel === 'mail' ? $this->digests->build($event, $destination) : null);
        }
        // DeliveryPlan sends no alert whose site was deleted.
        $site = $event->site ?? throw new \LogicException('An alert is built for an existing site.');
        if (in_array($event->type, Deploy::AlertTypes, true)) {
            return $this->deployAlert($event, $site, $destination);
        }
        if (($event->type === 'maintenance.catch_up' && ($event->payload['uptime_episode'] ?? false) === true)
            || ($event->type === 'incident.still_down' && ($event->payload['maintenance_first_alert'] ?? false) === true)) {
            // Keep the audit event type; render the first post-maintenance episode alert through the normal opener template.
            $opening = clone $event;
            $incident = $event->incident ?? throw new \LogicException('An uptime catch-up needs its incident.');
            $opening->type = 'incident.opened';
            $opening->payload = [...$event->payload, 'summary' => $incident->evidence['summary'] ?? null,
                'summary_params' => $incident->evidence['summary_params'] ?? []];

            return $this->build($opening, $destination, $category, $foldedRecovery);
        }
        if ($event->type === 'maintenance.catch_up') {
            $incidents = CatchUpIncidents::of($event, $this->registry);
            $client = $site->client ?? throw new \LogicException('Alert site must have a client.');
            $context = RedactionContext::forSite($site, null);

            return new AlertMessage($event->id, AlertSeverity::Down, 'notifications.maintenance_catch_up_title',
                ['site' => $site->displayName()], 'notifications.maintenance_catch_up_summary',
                ['count' => count($incidents->incidents), 'checks' => ''], $site->id, $site->displayName(),
                SecretRedactor::redact($site->url, $context->secrets, $context->urls), null,
                $incidents->since()->utc(), null, 'failed', route('sites.show', ['site' => $site->id]), clientName: $destination?->channel === 'mail' ? $client->displayName($destination->effectiveLocale()) : $client->name,
                checkTypes: array_map(static fn (CheckKey $key): string => $key->value, $incidents->checkKeys()),
                mail: $destination?->channel === 'mail' ? $this->catchUps->build($event, $destination, $incidents) : null,
                repositories: $this->repositories($site, $destination));
        }
        $lateFold = $foldedRecovery && $event->incident?->resolved_at !== null;
        $severity = $lateFold ? AlertSeverity::Recovered : $this->types->severity($event);
        $title = $lateFold ? 'notifications.late_fold_title' : match ($severity) {
            AlertSeverity::Down => $this->types->key($event) === 'site.down' ? 'notifications.down_title' : 'notifications.failing_title',
            AlertSeverity::Recovered => 'notifications.recovered_title',
            AlertSeverity::Warning => 'notifications.warning_title',
            AlertSeverity::Error => 'notifications.errored_title',
            AlertSeverity::Info => 'notifications.info_title',
        };
        $facts = EventFacts::fromEvent($event);
        $component = $event->component_type !== null;
        $since = $facts->failureStartedAt ?? $event->occurred_at;
        $recovered = $lateFold ? $event->incident->resolved_at : $facts->recoveredAt;
        $downtime = $severity === AlertSeverity::Recovered ? $facts->durationSeconds : null;
        if (UptimeAlertEpisode::appliesTo($event->incident)) {
            $since = UptimeAlertEpisode::start($event->incident ?? throw new \LogicException('An episode requires its incident.'));
            if ($severity === AlertSeverity::Recovered && $recovered instanceof CarbonImmutable) {
                $downtime = (int) $since->diffInSeconds($recovered);
            }
        } elseif ($lateFold) {
            $downtime = (int) $since->diffInSeconds($recovered);
        }
        $label = $site->displayName();
        $client = $site->client ?? throw new \LogicException('Alert site must have a client.');
        $check = ($event->check->type ?? $event->check_type)?->value;

        $params = ['site' => $label, 'check' => $check ?? ''];
        if ($event->type === 'incident.still_down') {
            $incident = $event->incident ?? throw new \LogicException('A reminder must have an incident.');
            $title = 'notifications.still_down_title';
            $params['hours'] = max(1, (int) floor($incident->opened_at->diffInSeconds($event->occurred_at) / 3600));
        }
        $summary = 'notifications.'.$severity->value.'_summary';
        $summaryParams = [];
        if ($component) {
            $name = $facts->componentName ?? throw new \LogicException('A component notification must have an identity.');
            $params['component'] = $name;
            $title = 'notifications.component_'.$severity->value.'_title';
            $summary = $recovered instanceof CarbonImmutable ? 'notifications.component_recovered_summary' : 'notifications.component_summary';
            $summaryParams = ['component' => $name, 'at' => ($recovered ?? $event->occurred_at)->toIso8601String()];
        }

        if (! $component && $event->check !== null) {
            $event->check->setRelation('site', $site);
            if ($facts->summaryKey !== null) {
                $summary = $facts->summaryKey;
                $summaryParams = $facts->summaryParams;
            }
            foreach ($summaryParams as $value) {
                if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                    throw new \LogicException('Notification summary parameters must be scalar text or numbers.');
                }
            }
        }

        $context = RedactionContext::forSite($site, $event->check);
        $summaryParams = SecretRedactor::redactStringValues($summaryParams, $context);

        $affectedChecks = ! $lateFold && $event->check?->type === CheckKey::Uptime && $event->incident !== null
            && in_array($event->type, ['incident.opened', 'incident.cause_changed', 'incident.still_down'], true)
            ? $this->dependencies->affected($event->incident) : [];

        $recheckingChecks = $event->check?->type === CheckKey::Uptime && $event->incident !== null && ($event->type === 'incident.resolved' || $lateFold)
            ? $this->dependencies->rechecking($event->incident) : [];

        $mailContext = null;
        $mail = null;
        if ($destination?->channel === 'mail') {
            $retained = $this->retainedAlert($event, $severity);
            if (! $retained instanceof RetainedAlert) {
                $mailContext = ($this->mailContexts)($event, $severity, $affectedChecks, $recheckingChecks, $destination, foldedRecovery: $lateFold);
                $retained = $mailContext instanceof AlertMailContext ? null : RetainedAlert::ComponentDetailsPruned;
            }
            $mail = $retained instanceof RetainedAlert ? $this->retainedMails->build($event, $severity, $retained, $destination, $category ?? NotificationCategory::of($event)) : null;
        }

        return new AlertMessage($event->id, $severity, $title, $params,
            $summary, $summaryParams,
            $site->id, $label, SecretRedactor::redact($site->url, $context->secrets, $context->urls), $check, $since->utc(), $downtime,
            $severity === AlertSeverity::Error ? 'errored' : ($severity === AlertSeverity::Down ? 'failed' : null),
            $event->incident_id !== null ? route('incidents.show', ['incident' => $event->incident_id]) : route('sites.show', ['site' => $site->id]),
            clientName: $destination?->channel === 'mail' ? $client->displayName($destination->effectiveLocale()) : $client->name,
            affectedChecks: $affectedChecks,
            recheckingChecks: $recheckingChecks,
            mailContext: $mailContext,
            mail: $mail,
            presentation: $this->presentations->forEvent($event),
            maintenanceEnded: ($event->payload['uptime_episode'] ?? false) === true || ($event->payload['maintenance_first_alert'] ?? false) === true,
            repositories: $this->repositories($site, $destination),
            recoveredAt: $lateFold ? $recovered->utc() : null,
            // Openings and reminders name the deploy; a recovery does not.
            deploy: $event->incident === null || $severity === AlertSeverity::Recovered ? null : $this->deploys->attribution($site->id, $event->incident->first_failure_at));
    }
}
