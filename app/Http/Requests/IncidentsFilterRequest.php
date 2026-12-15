<?php

declare(strict_types=1);

namespace Heptapod\Http\Requests;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\FilterKind;
use Heptapod\Contracts\FilterSlot;
use Heptapod\Contracts\ListFilters;
use Heptapod\Contracts\ServerIssues;
use Heptapod\Enums\Capability;
use Heptapod\Enums\IncidentCause;
use Heptapod\Enums\IncidentType;
use Heptapod\Http\ListPageSize;
use Heptapod\Models\User;
use Heptapod\Queries\IncidentsReader;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** @phpstan-import-type Filter from ListFilters */
final class IncidentsFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && Capability::ViewInstance->allows($user);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ListFilters::rules($this->definition(), 'filter') + [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', Rule::in(ListPageSize::Sizes)],
            'sort' => ['sometimes', 'string', Rule::in([...IncidentsReader::Sorts, ...array_map(static fn (string $key): string => '-'.$key, IncidentsReader::Sorts)])],
        ];
    }

    public function listFilters(): ListFilters
    {
        $values = $this->validated('filter', []);
        if (! is_array($values)) {
            throw new \LogicException('Expected a validated incident filter array.');
        }

        // The sort travels with the filters (ListFilters::parameter), so the list and its export read one order.
        return ListFilters::fromValidated($this->definition(), $values + Arr::only($this->validated(), ['sort']));
    }

    /**
     * IncidentsReader::history applies every filter to the branches it concerns; the Type filter offers only the types
     * this viewer may see, and only when there is more than one.
     *
     * @return array<string, Filter>
     */
    private function definition(): array
    {
        $user = $this->user();
        abort_unless($user instanceof User, 401);
        $clearUrl = static fn (array $remaining): string => route('incidents.index', ['filter' => $remaining], absolute: false);
        $labels = [IncidentCause::Errored->value => 'Check could not run', IncidentCause::Failed->value => 'Check failed'];
        $date = static fn (string $value, array $remaining): array => [
            'display' => CarbonImmutable::parse($value, $user->resolvedTimezone())->toIso8601String(),
            'clear_url' => $clearUrl($remaining),
        ];
        $typeLabels = [IncidentType::Site->value => 'Sites', IncidentType::Server->value => 'servers.title', IncidentType::System->value => 'System'];
        $reader = app(IncidentsReader::class);
        $types = $reader->visibleTypes($user);
        // Type offers what can match the other filters, plus an active choice that no longer can, so it stays clearable;
        // with one choice left and none active it is not offered.
        $requested = $this->input('filter');
        $requested = is_array($requested) ? $requested : [];
        $set = array_keys(array_filter($requested, static fn (mixed $value): bool => $value !== null && $value !== ''));
        $offered = array_column($reader->reachableTypes($user, array_map(strval(...), $set)), 'value');
        $active = $requested['type'] ?? null;
        if (is_string($active) && in_array($active, array_column($types, 'value'), true) && ! in_array($active, $offered, true)) {
            $offered[] = $active;
        }

        return [
            'status' => ['kind' => FilterKind::Segmented, 'label' => 'Status', 'default' => IncidentsReader::DefaultStatus, 'rules' => ['nullable'],
                'options' => ['open' => 'incidents.state.open', 'resolved' => 'Resolved', 'all' => 'All'], 'counted_option' => 'open', 'counted_label' => 'Open {{count}}'],
            'client_id' => ['kind' => FilterKind::Combobox, 'label' => 'Client', 'empty_label' => 'All clients', 'source' => 'clients', 'rules' => ['nullable', 'integer', 'min:1']],
            'period' => ['kind' => FilterKind::Select, 'label' => 'Time range', 'default' => '30d', 'rules' => ['nullable'], 'options' => ['30d' => 'Last 30 days', 'all' => 'All time']],
            ...(count($types) > 1 && (count($offered) > 1 || $active !== null) ? ['type' => ['kind' => FilterKind::Select, 'label' => 'Type', 'empty_label' => 'All types', 'slot' => FilterSlot::Menu, 'rules' => ['nullable'],
                'options' => array_intersect_key($typeLabels, array_flip($offered))]] : []),
            'check' => ['kind' => FilterKind::Select, 'label' => 'Check', 'empty_label' => 'All checks', 'slot' => FilterSlot::Menu, 'rules' => ['nullable'], 'enum' => CheckKey::class, 'options' => ListFilters::checkOptions()],
            ...(in_array(IncidentType::Server, $types, true) ? ['server_id' => ['kind' => FilterKind::Chip, 'label' => 'Server', 'rules' => ['nullable', 'integer', 'min:1'],
                'display' => static fn (string $value, array $remaining): array => ['display' => app(ServerIssues::class)->serverName((int) $value) ?? __('servers.issue.removed_server'),
                    'clear_url' => $clearUrl($remaining)]]] : []),
            'cause' => ['kind' => FilterKind::Chip, 'label' => 'Cause', 'rules' => ['nullable'], 'enum' => IncidentCause::class,
                'options' => $labels, 'display' => static fn (string $value, array $remaining): array => ['display' => __($labels[$value]), 'clear_url' => $clearUrl($remaining)]],
            'started_after' => ['kind' => FilterKind::Date, 'label' => 'Started on or after', 'rules' => ['nullable', 'date'], 'display' => $date],
            'started_before' => ['kind' => FilterKind::Date, 'label' => 'Started on or before', 'rules' => ['nullable', 'date', ...($this->filled('filter.started_after') ? ['after_or_equal:filter.started_after'] : [])], 'display' => $date],
        ];
    }
}
