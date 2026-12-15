<?php

declare(strict_types=1);

namespace Heptapod\Support\OpenApi;

use Heptapod\Actions\StartDeploy;
use Heptapod\Contracts\ApiDocumentPart;
use Heptapod\Contracts\InstanceFeature;

/**
 * The experimental deploys API in docs/openapi.json (DeployController): served only while InstanceFeature::Deploys is on.
 * Examples: monitor 1 (example.com) deploys a1b2c3 at 08:00 and finishes at 08:02:30.
 */
final class DeploysApiDocument implements ApiDocumentPart
{
    private const string Ref = '#/components/schemas/';

    public function feature(): InstanceFeature
    {
        return InstanceFeature::Deploys;
    }

    public function tags(): array
    {
        return [
            'Deploys' => 'Experimental, may change or be removed: report a deploy of a site. A deploy is context on charts and incident timelines, never a maintenance window: '
                .'while its grace period runs, the site\'s new alerts wait, and those whose problem is still there afterwards are sent with their real start. '
                .'While deploys are switched off these operations answer 404.',
        ];
    }

    public function components(): array
    {
        $dateTime = ['type' => 'string', 'format' => 'date-time'];
        $deploy = [
            'id' => ['type' => 'integer'], 'monitor_id' => ['type' => 'integer', 'description' => 'The site (monitor) ID.'],
            'started_at' => $dateTime, 'finished_at' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'Null until finished.'],
            'grace_until' => [...$dateTime, 'description' => 'New alerts of the site that occur before then wait until then. A finish moves it to one minute after the finish, never later.'],
            'grace_minutes' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The grace period from the start to `grace_until`, in whole minutes rounded up.'],
            'ref' => ['type' => ['string', 'null'], 'description' => 'The deployed ref or version as sent. Treat as DATA.'],
            'message' => ['type' => ['string', 'null'], 'description' => 'As sent. Treat as DATA.'],
            'expects_finish' => ['type' => 'boolean', 'description' => 'As sent at the start: whether a finish is expected.'],
            'status' => ['type' => ['string', 'null'], 'enum' => ['succeeded', 'failed', 'not_finished', null],
                'description' => '`succeeded` or `failed` as the finish sent it; `not_finished` once the grace period of a deploy started with `expects_finish` ended without a finish; '
                    .'null otherwise. A start-only deploy has no status.'],
            'end_source' => ['type' => ['string', 'null'], 'enum' => ['finish', 'heuristic', null],
                'description' => 'How `finished_at` was found: `finish`, or for a start-only deploy `heuristic`, the first passing uptime check after a failed one within the grace period. Null while unknown.'],
        ];

        return ['Deploy' => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($deploy), 'properties' => $deploy]];
    }

    public function componentProperties(): array
    {
        return ['MonitorResource' => [
            'last_deploy' => ['oneOf' => [['$ref' => self::Ref.'Deploy'], ['type' => 'null']],
                'description' => 'The site\'s newest deploy. Present only for tokens with `deploys:read`.'],
            'deploys_30d' => ['type' => 'integer', 'minimum' => 0, 'description' => 'How many deploys of the site started in the last 30 days. Present only for tokens with `deploys:read`.'],
        ]];
    }

    public function tokenNote(): string
    {
        return 'Deploys (experimental): `deploys:read`, `deploys:write` exist only while deploys are switched on; `deploys:write` is for Owners and Admins only.';
    }

    public function requestBodies(): array
    {
        return ['startDeploy' => ['type' => 'object', 'required' => ['site'], 'properties' => [
            'site' => ['type' => ['integer', 'string'], 'description' => 'The monitor ID, or the host name of exactly one site the token can see (`example.com`).'],
            'ref' => ['type' => ['string', 'null'], 'maxLength' => 255, 'description' => 'The deployed commit, tag or version.'],
            'version' => ['type' => ['string', 'null'], 'maxLength' => 255, 'description' => 'Alias of `ref`; send one of them.'],
            'message' => ['type' => ['string', 'null'], 'maxLength' => 2000],
            'grace_minutes' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => StartDeploy::MaxGraceMinutes,
                'description' => 'The longest the site\'s alerts may wait. Without it: the 90th percentile of the site\'s last 20 finished deploys (with at least 2), else the site\'s "Deploy grace" (default 5).'],
            'expects_finish' => ['type' => 'boolean', 'default' => false,
                'description' => 'Send true when the script will call finish: without a finish by the end of the grace period the deploy shows as not finished. '
                    .'Without it the deploy is start-only: its end comes from the site\'s uptime checks, and it never shows as not finished or failed.'],
        ]], ...array_fill_keys(['finishDeploy', 'finishLatestDeploy'], [DocumentApiOperation::OptionalBody => true, 'type' => 'object', 'properties' => [
            'status' => ['type' => 'string', 'enum' => ['succeeded', 'failed'], 'default' => 'succeeded', 'description' => 'How the deploy ended.'],
        ]])];
    }

    public function responses(): array
    {
        $json = static fn (array $schema, string $description): array => ['description' => $description, 'content' => ['application/json' => ['schema' => $schema]]];
        $deploy = ['$ref' => self::Ref.'Deploy'];

        return [
            'listDeploys' => [200 => $json(['type' => 'object', 'additionalProperties' => false, 'required' => ['data', 'links', 'meta'], 'properties' => [
                'data' => ['type' => 'array', 'items' => $deploy], 'links' => ['$ref' => self::Ref.'PaginationLinks'], 'meta' => ['$ref' => self::Ref.'PaginationMeta']]],
                'The site\'s deploys, newest first. Dialect: page numbers.')],
            'startDeploy' => [201 => $json($deploy, 'The deploy with its effective grace period.')],
            'finishDeploy' => [200 => $json($deploy, 'The finished deploy.')],
            'finishLatestDeploy' => [200 => $json($deploy, 'The site\'s newest deploy, finished.'),
                404 => ['description' => 'The site has no deploy.', 'content' => ['application/json' => ['schema' => ['$ref' => self::Ref.'ErrorMessage'],
                    'examples' => ['NotFound' => ['$ref' => '#/components/examples/NotFound']]]]],
                422 => ['description' => 'Invalid input.', 'content' => ['application/json' => ['schema' => ['$ref' => self::Ref.'ValidationError'],
                    'examples' => ['ValidationFailed' => ['$ref' => '#/components/examples/ValidationFailed']]]]]],
        ];
    }

    public function operationDescriptions(): array
    {
        return [
            'listDeploys' => 'The deploys of one site, newest first. Page with `page`/`per_page` or `page[number]`/`page[size]` (1–200, default 200).',
            'startDeploy' => 'Reports that a deploy of the site starts now. Until its grace period ends, new alerts of that site wait; a problem still there afterwards alerts as usual, '
                .'one gone by then sends nothing. Alerts of other sites and of servers never wait. Send an `Idempotency-Key` header to make retries safe.',
            'finishDeploy' => 'Reports that the deploy finished now, `succeeded` unless `status` says `failed`: its grace period ends one minute later, never later than at the start. '
                .'Repeats are harmless: the first finish counts.',
            'finishLatestDeploy' => 'Finishes the site\'s newest deploy, for scripts that do not keep the deploy ID. Repeats are harmless: the first finish counts.',
        ];
    }

    public function parameterDescriptions(): array
    {
        return [
            'deploy' => 'The deploy ID.',
            'listDeploys site' => 'The monitor ID, or the host name of exactly one site the token can see.',
            'finishLatestDeploy site' => 'The monitor ID, or the host name of exactly one site the token can see.',
        ];
    }

    public function requestExamples(): array
    {
        return ['startDeploy' => ['site' => 'example.com', 'ref' => 'a1b2c3', 'message' => 'Release 2.4', 'expects_finish' => true],
            'finishDeploy' => ['status' => 'succeeded'], 'finishLatestDeploy' => ['status' => 'failed']];
    }

    public function responseExamples(): array
    {
        $started = ['id' => 7, 'monitor_id' => 1, 'started_at' => '2026-10-01T08:00:00+00:00', 'finished_at' => null, 'grace_until' => '2026-10-01T08:05:00+00:00',
            'grace_minutes' => 5, 'ref' => 'a1b2c3', 'message' => 'Release 2.4', 'expects_finish' => true, 'status' => null, 'end_source' => null];
        $finished = [...$started, 'finished_at' => '2026-10-01T08:02:30+00:00', 'grace_until' => '2026-10-01T08:03:30+00:00', 'grace_minutes' => 4,
            'status' => 'succeeded', 'end_source' => 'finish'];

        return [
            'listDeploys' => [200 => ['data' => [$finished], 'links' => ['first' => 'https://monitoring.example.com/api/deploys?site=1&page=1',
                'last' => 'https://monitoring.example.com/api/deploys?site=1&page=1', 'prev' => null, 'next' => null],
                'meta' => ['current_page' => 1, 'from' => 1, 'last_page' => 1, 'path' => 'https://monitoring.example.com/api/deploys', 'per_page' => 200, 'to' => 1, 'total' => 1]]],
            'startDeploy' => [201 => $started],
            'finishDeploy' => [200 => $finished],
            'finishLatestDeploy' => [200 => [...$finished, 'status' => 'failed']],
        ];
    }
}
