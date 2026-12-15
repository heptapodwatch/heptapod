<?php

declare(strict_types=1);

namespace Heptapod\Addons\Cron;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckHistoryProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckType;
use Heptapod\Contracts\GuardsAcceptance;
use Heptapod\Contracts\Mail\Cell;
use Heptapod\Contracts\Mail\FactsBlock;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\MailEvidenceProvider;
use Heptapod\Contracts\Mail\MailTone;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;
use Heptapod\Contracts\TaskDefinitionSchemaProvider;

final readonly class CronCheckType implements CheckHistoryProvider, CheckRunPresenter, CheckType, GuardsAcceptance, MailEvidenceProvider, TaskDefinitionSchemaProvider
{
    public function __construct(private CronPersistence $store, private CronDefinitionRevision $revision) {}

    public function revision(int $checkId): int
    {
        return $this->revision->current($checkId);
    }

    public function serializeNext(int $checkId, bool $required): void
    {
        $this->revision->serializeNext($checkId, $required);
    }

    public function history(int $checkId, bool $canViewCapabilities = false): CronTasksDetailData
    {
        return $this->store->tasksDetail($checkId, $canViewCapabilities);
    }

    public function namesCheck(string $key): bool
    {
        return str_starts_with($key, 'cron.presentation.') && $key !== 'cron.presentation.task';
    }

    public function presentRun(CheckRunPresentationInput $run): ?CheckRunPresentationData
    {
        $name = $run->event?->payload['component_name'] ?? $run->event?->payload['name'] ?? null;
        $result = $run->event?->payload['result'] ?? null;
        if ($name === null && $result === null) {
            if ($run->result === RunResult::Errored) {
                return null;
            }
            // Task totals pluralize on the total ("1 task", "2 tasks"); retained runs carry no count of their own.
            if (in_array($run->summary, ['cron.tasks_on_time', 'cron.tasks_completed_late'], true) && is_int($run->summaryParams['total'] ?? null)) {
                return new CheckRunPresentationData([new CheckRunPresentationPartData($run->summary,
                    [...$run->summaryParams, 'count' => $run->summaryParams['total']])]);
            }
            $key = match ($run->summary) {
                'cron.tasks_failed' => 'cron.presentation.failed',
                'cron.tasks_failed_more' => 'cron.presentation.failed_more',
                'cron.tasks_late' => 'cron.presentation.late',
                'cron.tasks_late_named', 'cron.tasks_late_named_one' => 'cron.presentation.late_named',
                'cron.tasks_late_more' => 'cron.presentation.late_more',
                default => null,
            };

            if ($key === null) {
                return null;
            }
            $count = $run->summaryParams[str_starts_with($key, 'cron.presentation.failed') ? 'failed' : 'warning'] ?? null;
            $params = is_int($count) ? [...$run->summaryParams, 'count' => $count] : $run->summaryParams;

            return new CheckRunPresentationData([new CheckRunPresentationPartData($key, $params,
                untrusted: ['names' => str_starts_with($key, 'cron.presentation.failed') ? 'failing_tasks' : 'late_tasks'])]);
        }
        if (! is_string($name) || ! is_string($result)) {
            throw new \LogicException('Retained task presentation requires its name and result.');
        }
        $key = match ($result) {
            'failed' => 'cron.task_failed', 'warning' => 'cron.task_late', 'succeeded' => 'cron.task_succeeded',
            default => throw new \LogicException('Invalid retained task notification result.'),
        };

        return new CheckRunPresentationData([new CheckRunPresentationPartData('cron.presentation.task', ['name' => $name], ['result' => $key], untrusted: ['name' => 'task'])]);
    }

    public function mailEventPhrases(): array
    {
        return [
            'check.failing' => 'cron.mail_event.check.failing',
            'check.warning' => 'cron.mail_event.check.warning',
            'check.recovered' => 'cron.mail_event.check.recovered',
            'scheduled_task.missed' => 'cron.mail_event.scheduled_task.missed',
            'cron.task_result_changed' => 'cron.mail_event.cron.task_result_changed',
        ];
    }

    public function mailEventTones(): array
    {
        return [
            'cron.task_result_changed' => ['failed' => MailTone::Failed, 'errored-or-timed-out' => MailTone::CheckError, 'warning' => MailTone::Warning, 'succeeded' => MailTone::Recovered],
        ];
    }

    public function mailEvidence(CheckRunPresentationInput $run, CarbonImmutable $observedAt, string $locale, string $timezone, MailEventFacts $event): array
    {
        $name = $event->payload['component_name'] ?? $event->payload['name'] ?? null;
        if (is_string($name)) {
            $result = $event->payload['result'] ?? null;
            if (! is_string($result)) {
                throw new \LogicException('Task mail requires its retained result.');
            }
            $key = match ($result) {
                'failed' => 'cron.task_failed', 'warning' => 'cron.task_late', 'succeeded' => 'cron.task_succeeded',
                default => throw new \LogicException('Invalid retained task mail result.'),
            };
            $rows = [['label' => __('cron.mail_task', locale: $locale), 'value' => new Cell($name, mono: true)],
                ['label' => __('cron.mail_result', locale: $locale), 'value' => new Cell(__($key, locale: $locale), tone: $result === 'failed' ? MailTone::Failed : ($result === 'warning' ? MailTone::Warning : MailTone::Recovered))]];
            $message = $event->payload['failure_message'] ?? null;
            if (is_string($message) && $message !== '') {
                $rows[] = ['label' => __('cron.mail_message', locale: $locale), 'value' => new Cell(mb_strcut($message, 0, 1024, 'UTF-8'))];
            }
            $started = $event->payload['failure_started_at'] ?? null;
            if (is_string($started)) {
                $at = CarbonImmutable::parse($started)->setTimezone($timezone);
                $at->locale($locale);
                $rows[] = ['label' => __('cron.mail_failure_started', locale: $locale), 'value' => new Cell($at->isoFormat('ll, HH:mm z'), mono: true)];
            }

            return [new FactsBlock(__('cron.mail_task_result', locale: $locale), $rows)];
        }
        if ($run->metrics === null) {
            return [];
        }
        $metrics = CronMetrics::from($run->metrics);

        return [new FactsBlock(__('cron.mail_task_result', locale: $locale), [
            ['label' => __('cron.task_failed', locale: $locale), 'value' => new Cell((string) $metrics->failed)],
            ['label' => __('cron.task_late', locale: $locale), 'value' => new Cell((string) $metrics->warning)],
            ['label' => __('cron.task_succeeded', locale: $locale), 'value' => new Cell((string) $metrics->succeeded)],
        ])];
    }

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(
            CheckKey::Cron, 'checks.cron.label', 'clock', 'checks-fast', 30, 60, 1,
            new Schema([]),
            new Schema([
                'succeeded' => new Field(FieldType::Integer, ['required', 'min:0']),
                'warning' => new Field(FieldType::Integer, ['required', 'min:0']),
                'failed' => new Field(FieldType::Integer, ['required', 'min:0']),
                'pending' => new Field(FieldType::Integer, ['required', 'min:0']),
            ]), ['cron.task_result_changed'], recommended: false,
            intervalPresetsMinutes: [1, 5, 15, 60],
        );
    }

    public function taskDefinitionSchema(): Schema
    {
        return CronDefinitions::schema();
    }

    public function persistence(): RunPersistence
    {
        return $this->store;
    }
}
