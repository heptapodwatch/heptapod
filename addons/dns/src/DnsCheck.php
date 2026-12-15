<?php

declare(strict_types=1);

namespace Heptapod\Addons\Dns;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckDetailProvider;
use Heptapod\Contracts\CheckHistoryProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckType;
use Heptapod\Contracts\DnsBaselineAcceptance;
use Heptapod\Contracts\LatestRunEvidence;
use Heptapod\Contracts\Mail\Cell;
use Heptapod\Contracts\Mail\DiffBlock;
use Heptapod\Contracts\Mail\FactsBlock;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\MailEvidenceProvider;
use Heptapod\Contracts\Mail\MailTone;
use Heptapod\Contracts\Mail\NoteBlock;
use Heptapod\Contracts\Mail\TableBlock;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldPresentation;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;
use Heptapod\Contracts\StoredValue;

final readonly class DnsCheck implements CheckDetailProvider, CheckHistoryProvider, CheckRunPresenter, CheckType, DnsBaselineAcceptance, MailEvidenceProvider
{
    public const array Types = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'CAA'];

    /** Record types a check may ignore; the engine's IGNORED_RECORD_TYPE_ALLOWLIST holds the same list. */
    private const array IgnoredTypeChoices = ['A', 'AAAA', 'CNAME', 'NS', 'PTR', 'SOA', 'MX', 'SRV', 'TXT', 'CAA'];

    /** Real DNS zones have 2–8 authoritative nameservers; 16 prevents NS fan-out amplification. */
    public const int MaxNameserversPerTarget = 16;

    /** Aggregate DNS records retained in one persisted snapshot across all targets and types. */
    public const int MaxTotalRecords = 5000;

    public function __construct(private DnsPersistence $store) {}

    public function detail(int $checkId, ?LatestRunEvidence $latestRun = null): ?DnsSnapshot
    {
        return ! $latestRun instanceof LatestRunEvidence || $latestRun->observationEvidence() === []
            ? null : DnsSnapshot::from($latestRun->observationEvidence())->bounded();
    }

    public function history(int $checkId, bool $canViewCapabilities = false): DnsComparisonData
    {
        return $this->store->comparison($checkId);
    }

    public function accept(int $checkId, int $actorId, string $actorName, int $expectedRunId): int
    {
        return $this->store->accept($checkId, $actorId, $actorName, $expectedRunId);
    }

    public function namesCheck(string $key): bool
    {
        return true;
    }

    public function presentRun(CheckRunPresentationInput $run): ?CheckRunPresentationData
    {
        if ($run->result === RunResult::Errored) {
            return null;
        }
        $evidence = $run->observationEvidence();
        $missingTypes = [];
        if ($evidence !== []) {
            foreach (DnsSnapshot::from($evidence)->issues as $issue) {
                if ($issue['type'] === 'dns.issue.records_missing') {
                    $missingTypes[] = $issue['record_type'];
                }
            }
        }
        $payload = $run->eventPayload('dns.records_changed');
        $change = null;
        if ($payload !== null) {
            if (! array_key_exists('changes', $payload)) {
                if (! is_string($payload['types'] ?? null) || ! is_int($payload['added'] ?? null) || ! is_int($payload['removed'] ?? null)) {
                    throw new \LogicException('Retained DNS headline facts are invalid.');
                }
                $types = explode(', ', $payload['types']);
                $added = $payload['added'];
                $removed = $payload['removed'];
            } else {
                if (! is_array($payload['changes'])) {
                    throw new \LogicException('DNS event changes must be a map.');
                }
                $added = 0;
                $removed = 0;
                $changedTypes = [];
                foreach ($payload['changes'] as $type => $difference) {
                    if (! is_array($difference) || ! is_array($difference['added'] ?? null) || ! is_array($difference['removed'] ?? null)) {
                        throw new \LogicException('DNS event changes must contain added and removed records.');
                    }
                    if (in_array($type, $missingTypes, true)) {
                        continue;
                    }
                    $changedTypes[] = $type;
                    $added += is_int($difference['added_count'] ?? null) ? $difference['added_count'] : count($difference['added']);
                    $removed += is_int($difference['removed_count'] ?? null) ? $difference['removed_count'] : count($difference['removed']);
                }
                $types = $changedTypes;
            }
            if ($added > 0 || $removed > 0) {
                sort($types);
                $key = match (true) {
                    $added === 0 => 'dns.presentation.removed',
                    $removed === 0 => 'dns.presentation.added',
                    default => 'dns.presentation.changed',
                };
                $change = new CheckRunPresentationPartData($key, ['added' => $added, 'removed' => $removed], shortKey: 'dns.presentation.changed_short', lists: ['types' => $types]);
            }
        }
        if (in_array($run->result, [RunResult::Failed, RunResult::Warning], true) && $evidence !== []) {
            $parts = $this->issueParts($evidence);
            if ($parts !== []) {
                return new CheckRunPresentationData($change instanceof CheckRunPresentationPartData ? [...$parts, $change] : $parts);
            }
            if ($change instanceof CheckRunPresentationPartData) {
                return new CheckRunPresentationData([$change]);
            }
        }
        // Runs without retained observation evidence keep their stored summary.
        if (! $change instanceof CheckRunPresentationPartData) {
            return null;
        }

        return new CheckRunPresentationData($run->result !== RunResult::Succeeded ? [new CheckRunPresentationPartData($run->summary, $run->summaryParams)] : [$change],
            changes: $run->result !== RunResult::Succeeded ? [$change] : []);
    }

    /** @param array<string, mixed> $evidence
     * @return list<CheckRunPresentationPartData>
     */
    private function issueParts(array $evidence): array
    {
        $issues = [];
        foreach (DnsSnapshot::from($evidence)->issues as $issue) {
            $issues[$issue['type']][] = $issue;
        }
        ksort($issues);
        $parts = [];
        foreach ($issues as $type => $group) {
            $lists = [];
            if ($type === 'dns.issue.records_missing') {
                /** @var list<string> $types record types a newer release adds are named as stored */
                $types = array_values(array_unique(array_filter(array_column($group, 'record_type'), is_string(...))));
                sort($types);
                $lists = ['types' => $types];
            }
            $key = match ($type) {
                'dns.issue.records_missing', 'dns.issue.nameservers_out_of_sync', 'dns.issue.nameserver_unreachable',
                'dns.issue.nameservers_unreachable', 'dns.issue.nameservers_missing', 'dns.issue.resolves_to_nothing' => $type,
                // An issue type only a newer release records has no wording here; the stored summary stays the fallback.
                default => null,
            };
            if ($key === null) {
                StoredValue::unknown('dns.retained_issue_type', $type);

                continue;
            }
            $parts[] = new CheckRunPresentationPartData($key, lists: $lists);
        }

        return $parts;
    }

    public function mailEventPhrases(): array
    {
        return [
            'check.failing' => 'dns.mail_event.check.failing',
            'check.warning' => 'dns.mail_event.check.warning',
            'check.recovered' => 'dns.mail_event.check.recovered',
            'dns.records_changed' => 'dns.mail_event.dns.records_changed',
        ];
    }

    public function mailEventTones(): array
    {
        return [
            'dns.records_changed' => ['failed' => MailTone::Failed, 'errored-or-timed-out' => MailTone::CheckError, 'warning' => MailTone::Changed, 'succeeded' => MailTone::Changed],
        ];
    }

    public function mailEvidence(CheckRunPresentationInput $run, CarbonImmutable $observedAt, string $locale, string $timezone, MailEventFacts $event): array
    {
        $blocks = [];
        $changes = $event->payload['changes'] ?? null;
        if (is_array($changes) && $changes !== []) {
            $lines = [];
            $total = 0;
            foreach ($changes as $change) {
                if (! is_array($change) || ! is_array($change['added'] ?? null) || ! is_array($change['removed'] ?? null)) {
                    throw new \LogicException('Invalid retained DNS change.');
                }
                foreach (['removed' => '-', 'added' => '+'] as $side => $sign) {
                    $records = $side === 'removed' ? $change['removed'] : $change['added'];
                    $countKey = $side.'_count';
                    $total += is_int($change[$countKey] ?? null) ? $change[$countKey] : count($records);
                    foreach (array_slice($records, 0, max(0, 8 - count($lines))) as $record) {
                        if (! is_array($record)) {
                            throw new \LogicException('DNS change record must be structured.');
                        }
                        $lines[] = ['sign' => $sign, 'text' => $this->mailRecord($record), 'tone' => MailTone::Changed];
                    }
                }
            }
            $blocks = [new DiffBlock(__('dns.mail_changes', locale: $locale), $lines)];
            if ($total > count($lines)) {
                $blocks[] = new NoteBlock(__('dns.mail_more', ['count' => $total - count($lines)], $locale));
            }

        }
        $evidence = $run->observationEvidence();
        if ($evidence === []) {
            return $blocks;
        }
        $snapshot = DnsSnapshot::from($evidence);
        $rows = [];
        foreach (array_slice($snapshot->issues, 0, 5) as $issue) {
            $rows[] = [new Cell($issue['host'], mono: true), new Cell(__($issue['type'], ['types' => $issue['record_type'] ?? ''], $locale), tone: MailTone::Failed)];
        }
        if ($rows !== []) {
            $more = count($snapshot->issues) > count($rows) ? __('dns.mail_more', ['count' => count($snapshot->issues) - count($rows)], $locale) : null;
            if ($more !== null && ! is_string($more)) {
                throw new \LogicException('DNS more label must be text.');
            }

            return [...$blocks, new TableBlock(__('dns.mail_issues', locale: $locale), [__('dns.mail_host', locale: $locale), __('dns.mail_result', locale: $locale)], $rows, $more)];
        }

        if ($blocks !== []) {
            return $blocks;
        }

        return [new FactsBlock(__('dns.mail_records', locale: $locale), [['label' => __('dns.mail_record_count', locale: $locale), 'value' => new Cell((string) count($snapshot->dns_records))]])];
    }

    /** @param array<array-key, mixed> $record */
    private function mailRecord(array $record): string
    {
        $values = [];
        foreach ($record as $key => $value) {
            if (! is_string($key) || (! is_string($value) && ! is_int($value))) {
                throw new \LogicException('DNS event record values must be text or integers.');
            }
        }
        // JSONB object order is not DNS wire order; print the retained fields in their protocol order.
        foreach (['host', 'type', 'ip', 'ipv6', 'pri', 'target', 'txt', 'flags', 'tag', 'value'] as $key) {
            if (array_key_exists($key, $record)) {
                $values[] = (string) $record[$key];
            }
        }

        return mb_strcut(implode(' ', $values), 0, 512, 'UTF-8');
    }

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(
            CheckKey::Dns, 'checks.dns.label', 'network', 'checks-fast', 120, 3600, 1,
            new Schema([
                'extra_cnames' => new Field(FieldType::List, ['sometimes', 'max:20'], items: new Field(FieldType::String, ['required', 'max:253', 'regex:/^(?=.{1,253}\\.?$)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\\.)+[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\\.?$/D']), presentation: new FieldPresentation('dns.extra_cnames'), default: []),
                'monitor_main_domain' => new Field(FieldType::Boolean, ['sometimes'], presentation: new FieldPresentation('dns.monitor_main_domain'), default: false),
                'ignored_record_types' => new Field(FieldType::List, ['sometimes', 'max:'.count(self::IgnoredTypeChoices)], items: new Field(FieldType::String, ['required', 'distinct', 'in:'.implode(',', self::IgnoredTypeChoices)], uppercase: true), presentation: new FieldPresentation('dns.ignored_record_types'), default: []),
                'check_nameservers_in_sync' => new Field(FieldType::Boolean, ['sometimes'], presentation: new FieldPresentation('dns.check_nameservers_in_sync'), default: false),
                'accept_changes_automatically' => new Field(FieldType::Boolean, ['sometimes'], presentation: new FieldPresentation('dns.accept_changes_automatically'), default: false),
            ]),
            new Schema([
                'record_count' => new Field(FieldType::Integer, ['required', 'min:0']),
                'issue_count' => new Field(FieldType::Integer, ['required', 'min:0']),
                'changed' => new Field(FieldType::Boolean, ['required']),
            ]), emittedEvents: ['dns.records_changed'], detailDataClass: DnsSnapshot::class,
            intervalPresetsMinutes: [15, 60, 360, 1440],
        );
    }

    public function persistence(): RunPersistence
    {
        return $this->store;
    }
}
