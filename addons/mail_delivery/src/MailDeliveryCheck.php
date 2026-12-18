<?php

declare(strict_types=1);

namespace Heptapod\Addons\MailDelivery;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckAvailability;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckHistoryProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckType;
use Heptapod\Contracts\MailCanaryAddress;
use Heptapod\Contracts\ReportsAvailabilitySql;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldPresentation;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;
use Heptapod\Contracts\StoredValue;
use Illuminate\Support\Facades\DB;

/**
 * "Can this app send mail?": the app sends a canary mail on a schedule, the mail relay reports each one that arrives, and
 * this check compares the latest arrival with the expected interval plus grace. Arrival is what it proves; a sent mail
 * only means "handed off".
 */
final readonly class MailDeliveryCheck implements CheckHistoryProvider, CheckRunPresenter, CheckType, ReportsAvailabilitySql
{
    /** Expected interval option => minutes. */
    public const array Intervals = ['hourly' => 60, 'six_hours' => 360, 'daily' => 1440, 'weekly' => 10080];

    public function __construct(private DatabaseMailCanaryInbox $inboxes, private MailCanaryAddress $address) {}

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(
            CheckKey::MailDelivery, 'checks.mail_delivery.label', 'mail', 'checks-fast', 10, 300, 1,
            new Schema([
                'expected_interval' => new Field(FieldType::String, ['sometimes', 'in:'.implode(',', array_keys(self::Intervals))],
                    presentation: new FieldPresentation('mail_delivery.expected_interval', 'mail_delivery.expected_interval_help', options: [
                        'hourly' => 'mail_delivery.interval.hourly', 'six_hours' => 'mail_delivery.interval.six_hours',
                        'daily' => 'mail_delivery.interval.daily', 'weekly' => 'mail_delivery.interval.weekly',
                    ]), default: 'daily'),
                'grace_minutes' => new Field(FieldType::Integer, ['sometimes', 'between:5,1440'],
                    presentation: new FieldPresentation('mail_delivery.grace', 'mail_delivery.grace_help', unit: 'min'), default: 60),
            ]),
            new Schema(['seconds_since_last_mail' => new Field(FieldType::Integer, ['present', 'nullable', 'min:0'])]),
            recommended: false,
            intervalPresetsMinutes: [5],
            fixedInterval: true,
        );
    }

    public function persistence(): ?RunPersistence
    {
        return null;
    }

    /** Without a canary address and relay secret no mail can arrive, so it does not run. */
    public function availability(): CheckAvailability
    {
        return $this->address->relayConfigured() ? new CheckAvailability : new CheckAvailability('mail_delivery.relay_not_configured');
    }

    /**
     * availability() as SQL, the same rule as the engine's `mail_delivery_ready`: a canary address and a stored relay secret.
     * Unlike both it does not decrypt the secret, so it differs only after an APP_KEY rotation without APP_PREVIOUS_KEYS.
     */
    public function availableSql(): string
    {
        return <<<'SQL'
            (EXISTS (SELECT 1 FROM settings WHERE "group" = 'instance' AND name = 'canary_mail_address' AND payload::jsonb <> 'null'::jsonb)
                AND EXISTS (SELECT 1 FROM settings WHERE "group" = 'canary_mail_relay' AND name = 'secret' AND jsonb_typeof(payload::jsonb) = 'string'))
            SQL;
    }

    public function presentRun(CheckRunPresentationInput $run): ?CheckRunPresentationData
    {
        if ($run->result === RunResult::Errored || ! str_starts_with($run->summary, 'mail_delivery.')) {
            return null;
        }

        // The failed checks are SPF, DKIM or DMARC, never mail content.
        return new CheckRunPresentationData([new CheckRunPresentationPartData($run->summary, $run->summaryParams, trusted: ['checks'])]);
    }

    public function namesCheck(string $key): bool
    {
        return false;
    }

    public function history(int $checkId, bool $canViewCapabilities = false): MailDeliveryDetailData
    {
        $inbox = $this->inboxes->inbox($checkId);
        $config = DB::table('checks')->where('id', $checkId)->value('config');
        /** @var array<string, mixed> $values */
        $values = is_string($config) ? json_decode($config, true, 16, JSON_THROW_ON_ERROR) : [];
        $settings = $this->settings($values);
        $address = $this->address->for($inbox->token);

        return new MailDeliveryDetailData(
            $canViewCapabilities || $address === null ? $address : '********',
            $settings['interval'], $settings['grace_minutes'], $inbox->lastMail, $inbox->lastMailAt?->toIso8601String(),
            $this->missingSince($inbox->lastMailAt, $inbox->watchingSince)?->addMinutes($settings['interval_minutes'] + $settings['grace_minutes'])->toIso8601String(),
        );
    }

    /**
     * Since when the next mail is awaited: the later of the last arrival and the watch start (every restart sets it to now),
     * so time without a relay or without evaluations never counts as missing mail. The mail is due one interval plus grace
     * later; the evaluation, the check page's "Next mail due" and the failure headline all use this instant.
     *
     * @return ($watchingSince is null ? CarbonImmutable|null : CarbonImmutable)
     */
    private function missingSince(?CarbonImmutable $lastMailAt, ?CarbonImmutable $watchingSince): ?CarbonImmutable
    {
        return $lastMailAt instanceof CarbonImmutable && $watchingSince instanceof CarbonImmutable ? $lastMailAt->max($watchingSince) : $lastMailAt ?? $watchingSince;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{interval: string, interval_minutes: int, grace_minutes: int}
     */
    private function settings(array $config): array
    {
        $defaults = $this->definition()->configSchema->defaults();
        $interval = $config['expected_interval'] ?? $defaults['expected_interval'];
        // An interval only a newer release offers reads as the default instead of failing the check page.
        if (! is_string($interval) || ! isset(self::Intervals[$interval])) {
            StoredValue::unknown('config.expected_interval', is_string($interval) ? $interval : gettype($interval));
            $interval = $defaults['expected_interval'];
        }
        $grace = $config['grace_minutes'] ?? $defaults['grace_minutes'];
        if (! is_string($interval) || ! isset(self::Intervals[$interval]) || ! is_int($grace)) {
            throw new \LogicException('Mail delivery needs a known expected interval and whole grace minutes.');
        }

        return ['interval' => $interval, 'interval_minutes' => self::Intervals[$interval], 'grace_minutes' => $grace];
    }
}
