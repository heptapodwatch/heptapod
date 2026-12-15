<?php

declare(strict_types=1);

namespace Tests\Support\Recording\Staging;

use Heptapod\Addons\ApplicationHealth\SecurityAdvisoryData;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\RunReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** What the engine stages and accepts for ApplicationHealthPersistence's tables in production (engine/crates/checks/src/application_health/persistence.rs), for tests and the review seeders. */
final readonly class ApplicationHealthStaging implements RunStaging
{
    public function stage(CheckContext $context, string $dataset, array $rows): void
    {
        if ($dataset !== 'components' || count($rows) !== 1) {
            throw new \InvalidArgumentException('Application health requires one components snapshot.');
        }
        /** @var array{components: list<array{snapshot: array{id: int, name: string, label: string, status: string, notificationMessage: string, shortSummary: string, meta: array<int|string, mixed>, latest_result: string, unresolved_result: ?string}, change_identity: string}>} $validated */
        $validated = Validator::make($rows[0], [
            'components' => ['present', 'array', 'list', 'max:1000'],
            'components.*' => ['required', 'array:snapshot,change_identity'],
            'components.*.change_identity' => ['required', 'string', 'size:64'],
            'components.*.snapshot' => ['required', 'array:id,name,label,status,notificationMessage,shortSummary,meta,latest_result,unresolved_result'],
            'components.*.snapshot.id' => ['required', 'integer:strict', 'min:1', 'distinct:strict'],
            'components.*.snapshot.name' => ['present', 'string', 'max:255'],
            'components.*.snapshot.label' => ['present', 'string', 'max:255'],
            'components.*.snapshot.status' => ['present', 'string', 'max:255'],
            'components.*.snapshot.notificationMessage' => ['present', 'string', 'max:255'],
            'components.*.snapshot.shortSummary' => ['present', 'string', 'max:255'],
            'components.*.snapshot.meta' => ['present', 'array'],
            'components.*.snapshot.latest_result' => ['required', 'in:succeeded,warning,failed,pending'],
            'components.*.snapshot.unresolved_result' => ['present', 'nullable', 'in:warning,failed'],
        ])->validate();
        $ids = array_map(static fn (array $row): int => $row['snapshot']['id'], $validated['components']);
        if (DB::table('application_health_components')->where('check_id', $context->checkId)->whereIn('id', $ids)->count() !== count($ids)) {
            throw new \InvalidArgumentException('Application health component belongs to another check.');
        }
        SnapshotStaging::stage('application_health_snapshots', $context, [
            'check_id' => $context->checkId,
            'components' => json_encode($validated['components'], JSON_THROW_ON_ERROR),
            'created_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
    }

    public function finalize(RunReference $run, string $claimToken): void
    {
        // Endpoint failures have no component observation to publish.
        SnapshotStaging::finalize('application_health_snapshots', $run, $claimToken, function (\stdClass $row, string $endedAt) use ($run): void {
            /** @var \stdClass&object{check_id: int, components: string} $row */
            /** @var list<array{snapshot: array{id: int, name: string, meta: array<int|string, mixed>, latest_result: string}, change_identity: string}> $components */
            $components = json_decode($row->components, true, flags: JSON_THROW_ON_ERROR);
            DB::table('application_health_components')->where('check_id', $row->check_id)->update(['active' => false]);
            foreach ($components as $component) {
                DB::table('application_health_components')->where('check_id', $row->check_id)->where('id', $component['snapshot']['id'])->update([
                    'snapshot' => json_encode($component['snapshot'], JSON_THROW_ON_ERROR),
                    'change_identity' => $component['change_identity'], 'active' => true,
                    'run_id' => $run->id, 'run_ended_at' => $endedAt, 'updated_at' => $endedAt,
                ]);
            }
            $this->replaceAdvisories($row->check_id, $components);
        });
    }

    /**
     * A skipped advisories component verified nothing, so the previous advisories stay open.
     *
     * @param  list<array{snapshot: array{name: string, meta: array<int|string, mixed>, latest_result: string}}>  $components
     */
    private function replaceAdvisories(int $checkId, array $components): void
    {
        $component = array_find($components, static fn (array $component): bool => $component['snapshot']['name'] === SecurityAdvisoryData::Component)['snapshot'] ?? null;
        if ($component !== null && $component['latest_result'] === 'pending') {
            return;
        }
        DB::table('application_health_advisories')->where('check_id', $checkId)->delete();
        $rows = array_map(static fn (SecurityAdvisoryData $advisory): array => [
            'check_id' => $checkId, 'package' => $advisory->package, 'advisory_id' => $advisory->advisory_id,
            'title' => $advisory->title, 'link' => $advisory->link, 'cve' => $advisory->cve, 'severity' => $advisory->severity,
            'affected_versions' => $advisory->affected_versions, 'reported_at' => $advisory->reported_at,
        ], $component === null ? [] : SecurityAdvisoryData::parseSpatieMeta($component['meta']));
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('application_health_advisories')->insert($chunk);
        }
    }
}
