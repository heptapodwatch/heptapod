<?php

declare(strict_types=1);

namespace Tests\Support\Recording\Staging;

use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\RunReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** What the engine stages and accepts for LighthousePersistence's tables in production (engine/crates/checks/src/lighthouse/persistence.rs), for tests and the review seeders. */
final readonly class LighthouseStaging implements RunStaging
{
    public function stage(CheckContext $context, string $dataset, array $rows): void
    {
        if ($dataset !== 'report' || count($rows) !== 1) {
            throw new \InvalidArgumentException('Lighthouse persistence requires one report row.');
        }
        /** @var array{metrics: array<string, mixed>, evidence: array<string, mixed>} $row */
        $row = Validator::make($rows[0], ['metrics' => ['required', 'array'], 'evidence' => ['required', 'array']])->validate();
        SnapshotStaging::stage('lighthouse_reports', $context, [
            'site_id' => $context->siteId, 'check_id' => $context->checkId,
            'metrics' => json_encode($row['metrics'], JSON_THROW_ON_ERROR),
            'evidence' => json_encode($row['evidence'], JSON_THROW_ON_ERROR),
            'created_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
    }

    public function finalize(RunReference $run, string $claimToken): void
    {
        // Browser failures produce accepted errored runs without a staged report.
        SnapshotStaging::finalize('lighthouse_reports', $run, $claimToken, static function (\stdClass $row, string $endedAt) use ($run): void {
            /** @var \stdClass&object{check_id: int, metrics: string} $row */
            /** @var array<string, int|float|null> $metrics */
            $metrics = json_decode($row->metrics, true, flags: JSON_THROW_ON_ERROR);
            $scores = [];
            foreach (['performance', 'accessibility', 'best_practices', 'seo'] as $category) {
                $scores[$category] = $metrics[$category.'_score'];
            }
            DB::table('lighthouse_baselines')->updateOrInsert(['check_id' => $row->check_id], [
                'run_id' => $run->id, 'run_ended_at' => $endedAt, 'scores' => json_encode($scores, JSON_THROW_ON_ERROR),
            ]);
        });
    }
}
