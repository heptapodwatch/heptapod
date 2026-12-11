<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Heptapod\Contracts\Export\Column;
use Heptapod\Contracts\Export\ColumnType;
use Heptapod\Contracts\Export\Table;
use Heptapod\Enums\ExportFormat;
use Heptapod\Enums\IncidentCause;
use Heptapod\Export\ExportResponse;
use Heptapod\Http\ListPageSize;
use Heptapod\Http\Requests\IncidentsFilterRequest;
use Heptapod\Models\User;
use Heptapod\Queries\IncidentsReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class IncidentExportController extends Controller
{
    /** GET incidents/export.{format}: the incidents the list shows for the same filters; `page`/`per_page` (This page) limit it to that page. */
    public function __invoke(#[CurrentUser] User $user, IncidentsFilterRequest $request, ExportFormat $format, IncidentsReader $reader): StreamedResponse
    {
        // Server and system rows fill the columns as the list does: the name under Site, the type under Check.
        $present = static function (iterable $keys) use ($reader, $user): \Generator {
            foreach ($reader->listRows($user, $keys) as $row) {
                $state = (string) __($row->resolved_at === null ? 'incidents.state.open' : ($row->server_issue?->closed_reason !== null ? 'Closed' : 'Resolved'));
                $times = [$row->started_at, $row->resolved_at ?? '', (string) $row->duration_seconds];
                yield match (true) {
                    $row->incident !== null => [(string) $row->incident->id, $state, $row->incident->site_name, (string) $row->client_name,
                        (string) __('checks.'.$row->incident->check->value.'.label'),
                        (string) __($row->incident->cause === IncidentCause::Errored ? 'Check error' : 'Failed'),
                        $row->incident->summary === null ? '' : (string) __($row->incident->summary, $row->incident->summary_params), ...$times],
                    $row->server_issue !== null => ['', $state, $row->server_issue->server_name, '', (string) __('Server'),
                        $row->server_issue->name, $row->server_issue->summary.($row->server_issue->closed_reason === null ? '' : ' · '.$row->server_issue->closed_reason), ...$times],
                    $row->system_issue !== null => ['', $state, (string) __('System health'), '', (string) __('System'),
                        (string) __($row->system_issue->title_key, $row->system_issue->details), '', ...$times],
                    default => throw new \LogicException('An incident list row needs a payload.'),
                };
            }
        };
        $number = ['ID', 'Duration (seconds)'];

        return ExportResponse::make(static function () use ($request, $format, $reader, $user, $present, $number): Table {
            $query = $reader->history($user, $request->listFilters());
            if ($request->filled('page') || $request->filled('per_page')) {
                $perPage = $request->filled('per_page') ? $request->integer('per_page') : ListPageSize::Default;
                $page = max(1, $request->integer('page', 1));
                $keys = $query->limit($perPage)->offset(($page - 1) * $perPage)->get()->all();
                $total = count($keys);
                $rows = $present($keys);
            } else {
                // Snapshot the ordered keys inside the export's REPEATABLE READ transaction so cap decision, count and chunk reads share one snapshot.
                $keys = (clone $query)->limit(Table::RowLimit + 1)->get()->all();
                $total = count($keys) > Table::RowLimit && $format !== ExportFormat::Csv ? $query->count() : count($keys);
                $rows = (static function () use ($keys, $present): \Generator {
                    foreach (array_chunk($keys, 500) as $chunk) {
                        yield from $present($chunk);
                    }
                })();
            }

            return new Table(
                (string) __('Incidents'),
                [],
                array_map(static fn (string $label): Column => new Column((string) __($label), in_array($label, $number, true) ? ColumnType::Number : ColumnType::Text),
                    ['ID', 'State', 'Site', 'Client', 'Check', 'Cause', 'Summary', 'Started', 'Resolved', 'Duration (seconds)']),
                $rows,
                Str::slug(__('Incidents').' '.now($user->resolvedTimezone())->format('Y-m-d'), language: app()->getLocale()),
                $total,
            );
        }, $format, recoveryRoute: 'incidents.index', recoveryLabelKey: 'Back to Incidents', repeatableRead: true);
    }
}
