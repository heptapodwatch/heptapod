<?php

declare(strict_types=1);

namespace Heptapod\Events\Notifications;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\Mail\Cell;
use Heptapod\Contracts\Mail\FactsBlock;
use Heptapod\Contracts\Mail\MailModel;
use Heptapod\Contracts\Mail\MailTone;
use Heptapod\Enums\NotificationCategory;
use Heptapod\Models\Deploy;
use Heptapod\Models\Event;
use Heptapod\Models\NotificationDestination;
use Heptapod\Settings\InstanceSettings;

/** The block mail of a deploy alert (RecordDeployAlerts): what the deploy script reported, from the event's own facts. */
final readonly class DeployAlertMail
{
    public function __construct(private InstanceSettings $settings, private MailRouting $routing, private MailAvatar $avatars) {}

    public function build(Event $event, NotificationDestination $destination): MailModel
    {
        $locale = $destination->effectiveLocale();
        $timezone = $destination->resolvedTimezone();
        $site = $event->site ?? throw new \LogicException('A deploy alert keeps its live site.');
        $client = $site->client ?? throw new \LogicException('A deploy alert site must have a client.');
        $failed = $event->type === Deploy::FailedAlert;
        $ref = is_string($event->payload['ref'] ?? null) ? $event->payload['ref'] : null;
        $message = is_string($event->payload['message'] ?? null) ? $event->payload['message'] : null;
        $variant = ($failed ? 'failed' : 'recovered').($ref === null ? '_unnamed' : '');
        $params = ['site' => $site->displayName(), 'ref' => $ref ?? ''];
        $time = static function (CarbonImmutable $at) use ($timezone, $locale): string {
            $local = $at->setTimezone($timezone);
            $local->locale($locale);

            return $local->isoFormat('ll, HH:mm z');
        };
        $rows = [['label' => __('deploys.mail.deploy', locale: $locale), 'value' => new Cell($ref ?? __('deploys.marker_unnamed', locale: $locale))]];
        if ($message !== null) {
            $rows[] = ['label' => __('deploys.mail.message', locale: $locale), 'value' => new Cell($message)];
        }
        $headline = __('deploys.alert.'.$variant.'_summary', $params, $locale);
        $footer = $this->routing->footer($destination, __('recipient_settings.category.'.NotificationCategory::Deploys->value.'.plural', locale: $locale));
        $avatar = $this->avatars->for($client, $site);

        return new MailModel(locale: $locale, subject: __('deploys.mail.'.$variant.'_subject', $params, $locale), preheader: $headline,
            headline: $headline, footerWhy: $footer['why'], instance: $this->settings->name.' · '.parse_url(config()->string('app.url'), PHP_URL_HOST),
            tone: $failed ? MailTone::Failed : MailTone::Recovered, client: $client->displayName($locale), site: $site->displayName(),
            chip: __($failed ? 'deploys.status.failed' : 'emails.check_recovered', locale: $locale), stateMeta: $time($event->occurred_at),
            blocks: [new FactsBlock('', $rows)],
            primary: ['label' => __('emails.open_site', locale: $locale), 'url' => route('sites.show', ['site' => $site->id])],
            routingLabel: __($footer['labelKey'], locale: $locale), routingUrl: $footer['url'],
            avatarPng: $avatar['png'], avatarCid: $avatar['cid'], avatarTile: $avatar['tile'], design: $this->settings->mail_design);
    }
}
