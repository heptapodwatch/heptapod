<?php

declare(strict_types=1);

namespace Heptapod\Http\Resources\OhDear;

use Carbon\CarbonImmutable;
use Heptapod\Checks\FreshnessSnapshot;
use Heptapod\Checks\History\RollupReader;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\ServersAccess;
use Heptapod\Contracts\SiteServers;
use Heptapod\Events\Notifications\EffectiveAlertSensitivity;
use Heptapod\Http\DeployApi;
use Heptapod\Models\Check;
use Heptapod\Models\Deploy;
use Heptapod\Models\Site;
use Heptapod\Models\SiteRepository;
use Heptapod\Models\User;
use Heptapod\Queries\DeployReader;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Spatie\Tags\Tag;

/** @mixin Site */
final class MonitorResource extends JsonResource
{
    #[\Override]
    public static $wrap;

    /**
     * @param  array<int, float|null>|null  $responseTimes
     * @param  array<int, array{id: int, name: string}>|null  $servers  of servers(), for a page of monitors
     * @param  array{latest: array<int, Deploy>, counts: array<int, int>}|array{}|null  $deploys  of deploys(), for a page of monitors
     */
    public function __construct(mixed $resource, private readonly ?array $responseTimes = null, private readonly ?FreshnessSnapshot $freshness = null,
        private readonly ?array $servers = null, private readonly ?array $deploys = null)
    {
        parent::__construct($resource);
    }

    /** One monitor with everything the resource shows. */
    public static function of(Site $site): self
    {
        return new self($site->load(['checks' => static function (Relation $checks): void {
            $checks->getQuery()->getQuery()->orderBy('id');
        }, 'checks.snoozes', 'tags', 'client', 'repositories']));
    }

    /**
     * The newest deploy and the 30-day count by site id, for tokens with `deploys:read` while deploys are on; empty otherwise.
     *
     * @param  Collection<int, Site>  $sites
     * @return array{latest: array<int, Deploy>, counts: array<int, int>}|array{}
     */
    public static function deploys(Request $request, Collection $sites): array
    {
        $user = $request->user();
        if (! $user instanceof User || ! InstanceFeature::Deploys->enabled() || ! $user->tokenCan('deploys:read')) {
            return [];
        }
        $ids = array_values($sites->map(static fn (Site $site): int => $site->id)->all());
        $reader = app(DeployReader::class);

        return ['latest' => $reader->latest($ids), 'counts' => $reader->recentCounts($ids, CarbonImmutable::now('UTC'))];
    }

    /**
     * @param  Collection<int, Site>  $sites
     * @return array<int, float|null>
     */
    public static function responseTimes(Collection $sites): array
    {
        $uptimeIds = [];
        foreach ($sites as $site) {
            if ($site->checks->contains('type', CheckKey::Performance)) {
                $uptime = $site->checks->firstWhere('type', CheckKey::Uptime);
                if ($uptime instanceof Check) {
                    $uptimeIds[$site->id] = $uptime->id;
                }
            }
        }
        $now = CarbonImmutable::now('UTC');
        $averages = app(RollupReader::class)->recentResponseTimes(array_values($uptimeIds), $now->subMinutes(15), $now);
        $times = [];
        foreach ($uptimeIds as $siteId => $checkId) {
            $times[$siteId] = $averages[$checkId] ?? null;
        }

        return $times;
    }

    /**
     * The server each site runs on, by site id (Gap 2 of the servers addon): only for Owner and Admin tokens with
     * `servers:read`, never one limited to a client.
     *
     * @param  Collection<int, Site>  $sites
     * @return array<int, array{id: int, name: string}>
     */
    public static function servers(Request $request, Collection $sites): array
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->tokenCan('servers:read') || ! app(ServersAccess::class)->allows($user)) {
            return [];
        }

        return app(SiteServers::class)->serversOfSites(array_values($sites->map(static fn (Site $site): int => $site->id)->all()));
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Site $site */
        $site = $this->resource;
        $checks = $site->checks;
        foreach ($checks as $check) {
            $check->setRelation('site', $site);
        }
        $sensitivity = EffectiveAlertSensitivity::for($site, app(InstanceSettings::class));
        $responseTimes = $this->responseTimes ?? self::responseTimes(collect([$site]));
        $result = CheckResult::Pending;
        foreach ([CheckResult::Failed, CheckResult::Errored, CheckResult::Warning, CheckResult::Succeeded, CheckResult::Pending] as $candidate) {
            if ($checks->where('enabled', true)->contains('latest_run_result', $candidate)) {
                $result = $candidate;
                break;
            }
        }
        $tags = $site->tags;
        /** @var CarbonImmutable|null $latest */
        $latest = $checks->max('latest_run_ended_at');
        $sortUrl = preg_replace('~^https?://~i', '', $site->url);
        $data = ['id' => $site->id, 'team_id' => 1, 'type' => 'http', 'url' => $site->url, 'uses_https' => strtolower((string) parse_url($site->url, PHP_URL_SCHEME)) === 'https',
            'sort_url' => $sortUrl, 'label' => $site->friendly_name ?? $sortUrl, 'group_name' => $site->group_name,
            'client_ref' => 'client:'.$site->client_id, 'client_name' => ($site->client ?? throw new \LogicException('Monitor client missing.'))->name,
            'tags' => $tags->map(function (Tag $tag): string {
                $name = $tag->getTranslation('name', 'en');
                if (! is_string($name)) {
                    throw new \LogicException('Canonical tag name must be a string');
                }

                return $name;
            })->values()->all(), 'description' => $site->description, 'notes' => $site->notes,
            'latest_run_date' => $latest?->utc()->format('Y-m-d H:i:s'), 'summarized_check_result' => $result->value,
            'alert_sensitivity' => ['preset' => $sensitivity->preset?->value, 'alert_after_minutes' => $sensitivity->alertAfterMinutes,
                'recovery_checks' => $sensitivity->recoveryChecks, 'confirms_other_checks' => $sensitivity->confirmsOtherChecks,
                'reminders' => $sensitivity->reminders->value, 'inherited' => $sensitivity->inherited],
            'repositories' => $site->repositories->map(static fn (SiteRepository $repository): array => ['url' => $repository->url, 'label' => $repository->label])->values()->all(),
            'checks' => $checks->map(fn (Check $check): array => new CheckResource($check, $responseTimes, $this->freshness)->resolve($request))->all(),
            'badge_id' => $site->badge_id, 'paused_at' => $site->paused_at?->utc()->format('Y-m-d H:i:s'), 'resume_at' => $site->resume_at?->utc()->format('Y-m-d H:i:s'), 'marked_for_deletion_at' => $site->marked_for_deletion_at?->utc()->format('Y-m-d H:i:s'),
            'crawler_headers' => null, 'send_report_to_emails' => $site->send_report_to_emails, 'include_check_types_in_report' => $site->include_check_types_in_report,
            'created_at' => $site->created_at?->utc()->format('Y-m-d H:i:s'), 'updated_at' => $site->updated_at?->utc()->format('Y-m-d H:i:s')];
        $server = ($this->servers ?? self::servers($request, collect([$site])))[$site->id] ?? null;
        if ($server !== null) {
            $data['server'] = $server;
        }
        $deploys = $this->deploys ?? self::deploys($request, collect([$site]));
        if ($deploys !== []) {
            $latest = $deploys['latest'][$site->id] ?? null;
            $data['last_deploy'] = $latest === null ? null : DeployApi::body($latest);
            $data['deploys_30d'] = $deploys['counts'][$site->id] ?? 0;
        }
        foreach ($checks as $check) {
            if (! in_array($check->type, [CheckKey::MixedContent, CheckKey::Cron], true)) {
                $data[$check->type->value.'_check_settings'] = (object) CheckResource::settings($check);
            }
        }

        return $data;
    }
}
