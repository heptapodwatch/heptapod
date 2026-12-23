<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Http;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Actions\EvaluateServerIssues;
use Heptapod\Addons\Servers\Actions\RecordServerReport;
use Heptapod\Addons\Servers\Actions\ServerReportOutcome;
use Heptapod\Addons\Servers\Server;
use Heptapod\Addons\Servers\ServerToken;
use Heptapod\Contracts\HostServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/** POST /agent/v1/report: one agent sample, exactly per the ingest contract v1. Refusals are AgentResponses words. */
final class ServerReportController
{
    /** The web server refuses larger bodies before PHP reads them (request_body in the Caddyfiles); this is the second line. */
    private const int MaxBodyBytes = 16 * 1024;

    private const int StaleMinutes = 10;

    private const int FutureMinutes = 2;

    private const int SecondsPerReport = 20;

    /** Contract v1: JSON nested deeper than this is rejected with 422 (a report needs four levels). */
    private const int MaxJsonDepth = 16;

    /** Strings the agent sends are single-line text; NUL and other control characters never reach PostgreSQL. */
    private const string Text = 'not_regex:/[\x00-\x1F\x7F]/';

    /** RFC 3339 in UTC with trailing Z. */
    private const array Timestamp = ['string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?Z$/D', 'date'];

    public function __invoke(Request $request, RecordServerReport $record, HostServer $host): JsonResponse
    {
        if (strlen($request->getContent()) > self::MaxBodyBytes) {
            return AgentResponses::error(413);
        }
        $mediaType = array_map(trim(...), explode(';', strtolower((string) $request->headers->get('Content-Type'))));
        if ($mediaType !== ['application/json'] && $mediaType !== ['application/json', 'charset=utf-8']) {
            return AgentResponses::error(415);
        }
        $token = ServerToken::parse($request->bearerToken());
        if (! $token instanceof ServerToken) {
            return AgentResponses::error(401);
        }
        $server = Server::query()->where('public_id', $token->publicId)->first();
        if ($server === null || ($server->own_host && ! $host->monitored())) {
            return AgentResponses::error(404);
        }
        if (! $token->matches($server->token_hash)) {
            return AgentResponses::error(401);
        }
        // After authentication and keyed by the server: a wrong or rotated-out token cannot use up its budget, and a
        // rotation does not reset it. One increment is the check and the hit at once (a single Redis script in
        // production), so two concurrent reports cannot both pass.
        $limit = 'servers:report:'.$server->id;
        if (RateLimiter::hit($limit, self::SecondsPerReport) > 1) {
            return AgentResponses::error(429, ['Retry-After' => (string) max(1, RateLimiter::availableIn($limit))]);
        }

        // The raw body, decoded here: the framework's input layer (trimming, empty strings to null) never touches it.
        try {
            $decoded = json_decode($request->getContent(), true, self::MaxJsonDepth, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return AgentResponses::error(422);
        }
        // Anything but a JSON object fails the required fields.
        $validator = Validator::make(is_array($decoded) ? $decoded : [], $this->rules());
        if ($validator->fails()) {
            return AgentResponses::error(422);
        }
        /** @var array{sample_id: string, observed_at: string, agent: array{version: string, os: string, arch: string, distro: string, kernel: string}, host: array{hostname: string, uptime_seconds: int, reboot_required: bool|null, ips: list<string>}, cpu: array{cores: int, used_percent: int|float}, load: array{1: int|float, 5: int|float, 15: int|float}, memory: array{total_bytes: int, available_bytes: int}, filesystems: list<array{mount: string, total_bytes: int, free_bytes: int}>, updates: array{pending: int|null, security: int|null}, pressure?: array{cpu?: array{some: int|float, full?: int|float}, memory?: array{some: int|float, full?: int|float}, io?: array{some: int|float, full?: int|float}}, services?: list<array{unit: string, state: 'failed'|'restarting', result: string, failed_at: string|null, restarts: int, timer: bool}>|null} $report */
        $report = $validator->validated();
        // Agents before this field send none.
        if (is_array($decoded) && array_key_exists('services', $decoded)) {
            $report['services'] = $this->services($decoded['services'], $server->id, $report['agent']['version']);
        }
        $now = CarbonImmutable::now();
        $observedAt = CarbonImmutable::parse($report['observed_at']);
        if ($observedAt->lt($now->subMinutes(self::StaleMinutes)) || $observedAt->gt($now->addMinutes(self::FutureMinutes))) {
            return AgentResponses::error(422);
        }
        $interval = ['interval_seconds' => config()->integer('servers.interval_seconds')];

        return match ($record($token, $server->id, $report, $observedAt, $now)) {
            ServerReportOutcome::Stored => response()->json($interval, 202),
            ServerReportOutcome::Duplicate => response()->json($interval, 200),
            ServerReportOutcome::Unauthorized => AgentResponses::error(401),
            ServerReportOutcome::Removed => AgentResponses::error(404),
        };
    }

    /** @return array<string, list<string|\Closure>> */
    private function rules(): array
    {
        $nonNegativeInteger = ['required', 'integer:strict', 'min:0'];
        $load = ['required', 'numeric:strict', 'min:0'];
        $count = ['present', 'nullable', 'integer:strict', 'min:0'];
        $text = static fn (int $max): array => ['required', 'string', 'max:'.$max, self::Text];
        // Optional percentages: agents before PSI support and kernels without it send no pressure, the agent leaves out a
        // resource it has no two comparable reads of, and a kernel before 5.13 has no cpu "full". Objects only: the body is
        // decoded to arrays, so a non-empty JSON list would otherwise pass as one.
        $percent = ['numeric:strict', 'min:0', 'max:100'];
        $object = static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_array($value) && $value !== [] && array_is_list($value)) {
                $fail('object');
            }
        };
        $pressure = ['pressure' => ['sometimes', 'array', $object]];
        foreach (['cpu', 'memory', 'io'] as $resource) {
            $pressure += ["pressure.{$resource}" => ['sometimes', 'array', $object], "pressure.{$resource}.some" => ["required_with:pressure.{$resource}", ...$percent],
                "pressure.{$resource}.full" => ['sometimes', 'filled', ...$percent]];
        }

        return [
            'sample_id' => ['required', 'string', 'uuid'],
            'observed_at' => ['required', ...self::Timestamp],
            'agent' => ['required', 'array'],
            'agent.version' => $text(32),
            'agent.os' => $text(32),
            'agent.arch' => $text(32),
            'agent.distro' => $text(64),
            'agent.kernel' => $text(128),
            'host' => ['required', 'array'],
            'host.hostname' => $text(253),
            'host.uptime_seconds' => $nonNegativeInteger,
            'host.reboot_required' => ['present', 'nullable', 'boolean:strict'],
            'host.ips' => ['present', 'array', 'list', 'max:16'],
            'host.ips.*' => ['required', 'string', 'ip'],
            'cpu' => ['required', 'array'],
            'cpu.cores' => ['required', 'integer:strict', 'min:1', 'max:4096'],
            'cpu.used_percent' => ['required', 'numeric:strict', 'min:0', 'max:100'],
            'load' => ['required', 'array'],
            'load.1' => $load,
            'load.5' => $load,
            'load.15' => $load,
            'memory' => ['required', 'array'],
            'memory.total_bytes' => $nonNegativeInteger,
            'memory.available_bytes' => $nonNegativeInteger,
            'filesystems' => ['present', 'array', 'list', 'max:16'],
            'filesystems.*' => ['required', 'array'],
            // One entry per mount (the agent reports the visible mount per mount point), so a day counts each report once.
            'filesystems.*.mount' => [...$text(256), 'starts_with:/', 'distinct:strict'],
            'filesystems.*.total_bytes' => $nonNegativeInteger,
            'filesystems.*.free_bytes' => $nonNegativeInteger,
            'updates' => ['required', 'array'],
            'updates.pending' => $count,
            'updates.security' => $count,
            ...$pressure,
        ];
    }

    /**
     * The report's services, or null (unknown) when they are not what this version expects: a newer agent may report states or
     * units it does not know, and CPU, memory and disks must still count. Logged once a day per server, without the content.
     *
     * @return list<array{unit: string, state: 'failed'|'restarting', result: string, failed_at: string|null, restarts: int, timer: bool}>|null
     */
    private function services(mixed $services, int $serverId, string $agentVersion): ?array
    {
        $validator = Validator::make(['services' => $services], [
            'services' => ['present', 'nullable', 'array', 'list', 'max:'.EvaluateServerIssues::MaxServices],
            'services.*' => ['required', 'array'],
            'services.*.unit' => ['required', 'string', 'max:255', EvaluateServerIssues::ServiceUnit, 'distinct:strict'],
            'services.*.state' => ['required', 'string', 'in:failed,restarting'],
            'services.*.result' => ['required', 'string', 'regex:/^[a-z-]{1,32}$/D'],
            'services.*.failed_at' => ['present', 'required_if:services.*.state,failed', 'prohibited_if:services.*.state,restarting', 'nullable', ...self::Timestamp],
            'services.*.restarts' => ['required', 'integer:strict', 'min:0', 'max:1000000000'],
            'services.*.timer' => ['required', 'boolean:strict'],
        ]);
        if ($validator->fails()) {
            if (Cache::add('servers:unreadable-services:'.$serverId, true, now()->addDay())) {
                Log::warning('A server agent reported services this version cannot read; they count as unknown.', ['server_id' => $serverId, 'agent_version' => $agentVersion]);
            }

            return null;
        }
        /** @var array{services: list<array{unit: string, state: 'failed'|'restarting', result: string, failed_at: string|null, restarts: int, timer: bool}>|null} $valid */
        $valid = $validator->validated();

        return $valid['services'];
    }
}
