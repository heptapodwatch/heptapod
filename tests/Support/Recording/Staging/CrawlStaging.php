<?php

declare(strict_types=1);

namespace Tests\Support\Recording\Staging;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Crawl\CrawlArtifactTooLarge;
use Heptapod\Addons\Crawl\CrawlDiscoveryReason;
use Heptapod\Addons\Crawl\CrawlFindingValues;
use Heptapod\Addons\Crawl\CrawlPersistence;
use Heptapod\Addons\Crawl\LinkClassificationPolicy;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\RunReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** What the engine stages and accepts for CrawlPersistence's tables in production (engine/crates/checks/src/crawl/persistence.rs), for tests and the review seeders. */
final readonly class CrawlStaging implements RunStaging
{
    public function stage(CheckContext $context, string $dataset, array $rows): void
    {
        if ($dataset !== 'artifact' || count($rows) !== 1) {
            throw new \InvalidArgumentException('Crawl persistence requires one artifact.');
        }
        $rules = [
            'evaluated_finding_ids' => ['present', 'array', 'list', 'max:'.CrawlPersistence::COMPARISON_LIMIT],
            'evaluated_finding_ids.*' => ['required', 'string', 'size:64'],
            'reclassified_finding_ids' => ['sometimes', 'nullable', 'array', 'list', 'max:'.CrawlPersistence::COMPARISON_LIMIT],
            'reclassified_finding_ids.*' => ['required', 'string', 'size:64'],
            'site_url' => ['required', 'string', 'max:4096'],
            'target_fingerprint' => ['required', 'string', 'size:64'],
            'config_fingerprint' => ['required', 'string', 'size:64'],
            'comparison_key' => ['sometimes', 'string', 'size:64'],
            'classification_policy_version' => ['required', 'integer', 'in:'.LinkClassificationPolicy::VERSION],
            'collected_at' => ['required', 'date'],
            'truncated' => ['required', 'boolean:strict'],
            'page_cap_reached' => ['sometimes', 'boolean:strict'],
            'time_limit_reached' => ['sometimes', 'boolean:strict'],
            'resource_cap_reached' => ['sometimes', 'boolean:strict'],
            'observed_urls' => ['present', 'array', 'list', 'max:'.CrawlPersistence::COMPARISON_LIMIT],
            'observed_urls.*' => ['required', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'observed_pages' => ['present', 'array', 'list', 'max:'.CrawlPersistence::COMPARISON_LIMIT],
            'observed_pages.*' => ['required', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'discovered_urls' => ['present', 'array', 'list', 'max:'.CrawlPersistence::COMPARISON_LIMIT],
            'discovered_urls.*' => ['required', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'discovery_complete' => ['required', 'boolean:strict'],
            'notes' => ['present', 'array', 'list', 'max:32'],
            // Every CheckRunPresentationPartData property; a missing one makes the array rule reject every note.
            'notes.*' => ['array:key,params,labels,shortKey,untrusted,trusted,lists'],
            'notes.*.key' => ['required', 'string'],
            'notes.*.params' => ['present', 'array'],
            'notes.*.labels' => ['present', 'array'],
            'notes.*.lists' => ['sometimes', 'array', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_array($value) && array_filter(array_keys($value), is_int(...)) !== []) {
                    $fail(__('validation.array', ['attribute' => $attribute]));
                }
            }],
            'notes.*.lists.*' => ['array', 'list'],
            'notes.*.lists.*.*' => ['string'],
            'settings' => ['required', 'array'],
            'urls' => ['present', 'array', 'list', 'max:'.CrawlPersistence::COMPARISON_LIMIT],
            'urls.*' => ['array:crawled_url,relative_crawled_url,status_code,found_on_url,relative_found_on_url,link_text,type,error_message,internal,carried_forward,current_error_message,failing_since,failing_days,current_failing_since'],
            'urls.*.failing_since' => ['sometimes', 'nullable', 'date'],
            'urls.*.failing_days' => ['sometimes', 'nullable', 'integer', 'between:0,65535'],
            'urls.*.current_failing_since' => ['sometimes', 'nullable', 'date'],
            'urls.*.current_error_message' => ['present', 'nullable', 'in:'.implode(',', array_keys(CrawlFindingValues::Results))],
            'urls.*.crawled_url' => ['required', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'urls.*.relative_crawled_url' => ['present', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'urls.*.status_code' => ['present', 'nullable', 'integer', 'between:100,999'],
            'urls.*.found_on_url' => ['present', 'nullable', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'urls.*.relative_found_on_url' => ['present', 'nullable', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'urls.*.link_text' => ['present', 'nullable', 'string', 'max:'.CrawlPersistence::MAX_LINK_TEXT_BYTES],
            'urls.*.type' => ['required', 'string', 'in:'.implode(',', array_keys(CrawlFindingValues::Kinds))],
            'urls.*.error_message' => ['present', 'nullable', 'in:'.implode(',', array_keys(CrawlFindingValues::Results))],
            'urls.*.internal' => ['required', 'boolean:strict'],
            'urls.*.carried_forward' => ['sometimes', 'nullable', 'boolean:strict'],
            'mixed_content' => ['present', 'array', 'list', 'max:'.CrawlPersistence::COMPARISON_LIMIT],
            'mixed_content.*' => ['array:element_name,mixed_content_url,found_on_url,source_url,carried_forward'],
            'mixed_content.*.element_name' => ['required', 'string', 'in:'.implode(',', array_keys(CrawlFindingValues::MixedKinds))],
            'mixed_content.*.mixed_content_url' => ['required', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'mixed_content.*.found_on_url' => ['required', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'mixed_content.*.source_url' => ['required', 'string', 'max:'.CrawlPersistence::MAX_URL_BYTES],
            'mixed_content.*.carried_forward' => ['sometimes', 'nullable', 'boolean:strict'],
        ];
        /** @var array{site_url: string, target_fingerprint: string, config_fingerprint: string, comparison_key?: string, classification_policy_version: int, collected_at: string, truncated: bool, notes: list<array{key: string, params: array<string, mixed>, labels: array<string, string>}>, page_cap_reached?: bool, time_limit_reached?: bool, resource_cap_reached?: bool, observed_urls: list<string>, observed_pages: list<string>, discovered_urls: list<string>, discovery_complete: bool, settings: array<string, mixed>, urls: list<array<string, mixed>>, mixed_content: list<array<string, mixed>>, evaluated_finding_ids: list<string>, reclassified_finding_ids?: list<string>|null} $values */
        $values = Validator::make($rows[0], array_filter($rules, static fn (string $field): bool => ! str_contains($field, '.*'), ARRAY_FILTER_USE_KEY))->validate();
        Validator::make($rows[0], array_filter($rules, static fn (string $field): bool => str_starts_with($field, 'notes.*'), ARRAY_FILTER_USE_KEY))->validate();
        if (! $values['discovery_complete']) {
            $reasonKeys = array_map(static fn (CrawlDiscoveryReason $reason): string => $reason->note()->key, CrawlDiscoveryReason::cases());
            if (array_intersect(array_column($values['notes'], 'key'), $reasonKeys) === []) {
                throw new \LogicException('Incomplete crawl discovery requires a declared reason.');
            }
        }
        foreach (['evaluated_finding_ids', 'reclassified_finding_ids', 'observed_urls', 'observed_pages', 'discovered_urls', 'urls', 'mixed_content'] as $key) {
            $itemRules = array_filter($rules, static fn (string $field): bool => str_starts_with($field, $key.'.*'), ARRAY_FILTER_USE_KEY);
            for ($offset = 0, $count = count($values[$key] ?? []); $offset < $count; $offset += 1000) {
                Validator::make([$key => array_slice($values[$key], $offset, 1000, true)], $itemRules)->validate();
            }
        }
        $encoded = json_encode($values, JSON_THROW_ON_ERROR);
        if (strlen($encoded) > CrawlPersistence::MAX_ARTIFACT_BYTES) {
            throw new CrawlArtifactTooLarge(strlen($encoded), is_int($values['settings']['max_pages'] ?? null) ? $values['settings']['max_pages'] : 0);
        }
        DB::transaction(function () use ($context, $values): void {
            $query = DB::table('crawl_snapshots')->where('run_id', $context->runId)->where('claim_token', $context->claimToken);
            $existing = $query->lockForUpdate()->first();
            if ($existing !== null && $existing->run_ended_at !== null) {
                throw new \LogicException('Cannot stage an accepted crawl artifact.');
            }
            $query->delete();
            $id = DB::table('crawl_snapshots')->insertGetId([
                'site_id' => $context->siteId, 'check_id' => $context->checkId, 'run_id' => $context->runId, 'claim_token' => $context->claimToken,
                'truncated' => $values['truncated'], 'page_cap_reached' => $values['page_cap_reached'] ?? false, 'time_limit_reached' => $values['time_limit_reached'] ?? false, 'resource_cap_reached' => $values['resource_cap_reached'] ?? false, 'observed_urls' => json_encode($values['observed_urls'], JSON_THROW_ON_ERROR),
                'observed_pages' => json_encode($values['observed_pages'], JSON_THROW_ON_ERROR),
                'discovered_urls' => json_encode($values['discovered_urls'], JSON_THROW_ON_ERROR), 'discovery_complete' => $values['discovery_complete'],
                'site_url' => $values['site_url'], 'target_fingerprint' => $values['target_fingerprint'], 'config_fingerprint' => $values['config_fingerprint'], 'comparison_key' => $values['comparison_key'] ?? null, 'collected_at' => $values['collected_at'], 'settings' => json_encode($values['settings'], JSON_THROW_ON_ERROR),
                'evaluated_finding_ids' => json_encode($values['evaluated_finding_ids'], JSON_THROW_ON_ERROR),
                'reclassified_finding_ids' => ($values['reclassified_finding_ids'] ?? null) === null ? null : json_encode($values['reclassified_finding_ids'], JSON_THROW_ON_ERROR),
                'classification_policy_version' => $values['classification_policy_version'],
            ]);
            // Plain OK links (100-399 without a label) are no finding and no reader returns them; run totals come from the artifact.
            $values['urls'] = array_filter($values['urls'], static fn (array $url): bool => $url['status_code'] === null || $url['status_code'] >= 400 || $url['error_message'] !== null);
            foreach (['urls' => 'crawl_findings', 'mixed_content' => 'mixed_content_findings'] as $key => $table) {
                foreach (array_chunk($values[$key], 1000) as $batch) {
                    DB::table($table)->insert(array_map(static fn (array $row): array => [...$row, 'snapshot_id' => $id], $batch));
                }
            }
        });
    }

    public function finalize(RunReference $run, string $claimToken): void
    {
        DB::transaction(function () use ($run, $claimToken): void {
            $query = DB::table('crawl_snapshots')->where('run_id', $run->id)->where('claim_token', $claimToken);
            $row = $query->lockForUpdate()->first();
            // Engine errors and no-observation attempts legitimately have no staged artifact.
            if ($row === null) {
                return;
            }
            /** @var \stdClass&object{run_ended_at: string|null} $row */
            if ($row->run_ended_at !== null && ! CarbonImmutable::parse($row->run_ended_at)->eq($run->endedAt)) {
                throw new \LogicException('Crawl attempt finalized with a different timestamp.');
            }
            $query->update(['run_ended_at' => $run->endedAt->format('Y-m-d H:i:s.uP')]);
        });
    }
}
