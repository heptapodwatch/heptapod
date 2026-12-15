<?php

declare(strict_types=1);

namespace Heptapod\Addons\Performance;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckType;
use Heptapod\Contracts\Mail\Cell;
use Heptapod\Contracts\Mail\FactsBlock;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\MailEvidenceProvider;
use Heptapod\Contracts\Mail\MailTone;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldPresentation;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;
use Heptapod\Contracts\SummaryParameters;

final class PerformanceCheck implements CheckRunPresenter, CheckType, MailEvidenceProvider
{
    public function presentRun(CheckRunPresentationInput $run): CheckRunPresentationData
    {
        $improved = $run->eventPayload('performance.improved');
        if ($improved !== null) {
            $baseline = $improved['baseline'] ?? null;
            $median = $improved['median'] ?? null;
            $change = $improved['change_percentage'] ?? null;
            if ((! is_int($baseline) && ! is_float($baseline)) || (! is_int($median) && ! is_float($median)) || (! is_int($change) && ! is_float($change))) {
                throw new \LogicException('A performance improvement needs its retained baseline, median and change.');
            }
            $seconds = static fn (int|float $ms): float => round($ms / 1000, $ms < 1000 ? 2 : 1);

            return new CheckRunPresentationData([new CheckRunPresentationPartData('performance.presentation.improved',
                ['from' => $seconds($baseline), 'to' => $seconds($median), 'change' => (int) round($change)])]);
        }
        // Short headlines are mail wording.
        $short = $run->event instanceof MailEventFacts ? match ($run->summary) {
            'performance.median_above_configured_range' => 'performance.presentation.relative_short',
            'performance.median_above_threshold' => 'performance.presentation.threshold_short',
            'performance.recovered_below' => 'performance.presentation.recovered_short',
            'performance.slow_responses' => 'performance.presentation.slow_responses_short',
            default => null,
        } : null;
        $part = new CheckRunPresentationPartData($run->summary, $run->summaryParams, shortKey: $short);
        $history = match ($run->summary) {
            'performance.median_above_threshold' => 'checks.history.performance_threshold',
            'performance.median_above_configured_range' => 'checks.history.performance_increased',
            'performance.confirming_warning' => 'checks.history.confirming_warning',
            'performance.confirming_recovery' => 'checks.history.confirming_recovery',
            'performance.succeeded' => 'checks.history.performance_average',
            'performance.recovered_below' => 'checks.history.performance_recovered',
            'performance.recovery_band' => 'checks.history.performance_recovery_band',
            'performance.slow_responses' => 'performance.presentation.slow_responses_short',
            'performance.slow_responses_recovery_band' => 'performance.presentation.slow_responses_band_short',
            default => null,
        };

        return new CheckRunPresentationData([$part], history_label: $history === null ? null : $part->withKey($history));
    }

    public function namesCheck(string $key): bool
    {
        return false;
    }

    public function mailEventPhrases(): array
    {
        return [
            'check.failing' => 'performance.mail_event.check.failing',
            'check.warning' => 'performance.mail_event.check.warning',
            'check.recovered' => 'performance.mail_event.check.recovered',
            'performance.improved' => 'performance.mail_event.performance.improved',
        ];
    }

    public function mailEventTones(): array
    {
        return [
            'performance.improved' => ['failed' => MailTone::Failed, 'errored-or-timed-out' => MailTone::CheckError, 'warning' => MailTone::Changed, 'succeeded' => MailTone::Changed],
        ];
    }

    public function mailEvidence(CheckRunPresentationInput $run, CarbonImmutable $observedAt, string $locale, string $timezone, MailEventFacts $event): array
    {
        $recoveryRows = [];
        if ($run->summary === 'performance.recovered_below') {
            foreach (['median' => 'performance.mail_median', 'recovery_below' => 'performance.mail_recovers_below'] as $param => $label) {
                $value = $run->summaryParams[$param] ?? null;
                if (! is_int($value) && ! is_float($value)) {
                    throw new \LogicException('Performance recovery needs its retained median and bound.');
                }
                $recoveryRows[] = ['label' => __($label, locale: $locale), 'value' => new Cell(SummaryParameters::localizedMeasurements([$param => $value], $locale)[$param].' ms', mono: true)];
            }
        }
        if ($run->metrics === null) {
            return $recoveryRows === [] ? [] : [new FactsBlock(__('performance.mail_response', locale: $locale), $recoveryRows)];
        }
        $metrics = PerformanceMetrics::from($run->metrics);
        $rows = [
            ...$recoveryRows,
            ['label' => __('performance.mail_average', locale: $locale), 'value' => new Cell(SummaryParameters::localizedMeasurements(['value' => $metrics->average_response_time_in_ms], $locale)['value'].' ms', mono: true, tone: $run->result === RunResult::Warning ? MailTone::Warning : null)],
            ['label' => __('performance.mail_samples', locale: $locale), 'value' => new Cell((string) $metrics->sample_count)],
        ];
        if ($metrics->previous_average_response_time_in_ms !== null) {
            $rows[] = ['label' => __('performance.mail_baseline', locale: $locale), 'value' => new Cell(SummaryParameters::localizedMeasurements(['value' => $metrics->previous_average_response_time_in_ms], $locale)['value'].' ms', mono: true)];
        }
        if ($metrics->change_percentage !== null) {
            $rows[] = ['label' => __('performance.mail_change', locale: $locale), 'value' => new Cell(SummaryParameters::localizedMeasurements(['value' => $metrics->change_percentage], $locale)['value'].' %', mono: true)];
        }

        return [new FactsBlock(__('performance.mail_response', locale: $locale), $rows)];
    }

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(
            CheckKey::Performance, 'checks.performance.label', 'timer', 'checks-fast', 10, 60, 1,
            new Schema([
                'threshold_in_ms' => new Field(FieldType::Integer, ['sometimes', 'min:0'], presentation: new FieldPresentation('Threshold', 'performance.threshold_help'), default: 2000),
                'change_percentage' => new Field(FieldType::Integer, ['sometimes', 'min:0'], presentation: new FieldPresentation('performance.minimum_increase', 'performance.minimum_increase_help'), default: 50),
                'recovery_margin_percentage' => new Field(FieldType::Integer, ['sometimes', 'between:0,20'], presentation: new FieldPresentation('performance.recovery_margin', 'performance.recovery_margin_help'), default: 5),
                'slow_response_limit_in_ms' => new Field(FieldType::Integer, ['sometimes', 'min:1'], presentation: new FieldPresentation('performance.slow_response_limit', 'performance.slow_response_limit_help'), default: 5000),
                'slow_share_percentage' => new Field(FieldType::Integer, ['sometimes', 'between:0,100'], presentation: new FieldPresentation('performance.slow_share', 'performance.slow_share_help'), default: 5),
            ]),
            new Schema([
                'average_response_time_in_ms' => new Field(FieldType::Number, ['required', 'min:0']),
                'previous_average_response_time_in_ms' => new Field(FieldType::Number, ['present', 'nullable', 'min:0']),
                'change_percentage' => new Field(FieldType::Number, ['present', 'nullable']),
                'sample_count' => new Field(FieldType::Integer, ['required', 'min:1']),
                'previous_sample_count' => new Field(FieldType::Integer, ['required', 'min:0']),
                'consecutive_warning_samples' => new Field(FieldType::Integer, ['required', 'between:0,3']),
                'consecutive_good_samples' => new Field(FieldType::Integer, ['required', 'between:0,3']),
                'consecutive_improved_samples' => new Field(FieldType::Integer, ['required', 'between:0,3']),
                'consecutive_normal_samples' => new Field(FieldType::Integer, ['required', 'between:0,3']),
            ]),
            emittedEvents: ['performance.improved'],
            minimumIncreaseInMs: 200,
            intervalPresetsMinutes: [1, 5, 15, 60],
        );
    }

    public function persistence(): ?RunPersistence
    {
        return null;
    }
}
