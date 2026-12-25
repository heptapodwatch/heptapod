<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Group;
use Heptapod\Actions\AuthorizeSiteWrite;
use Heptapod\Actions\SaveIncidentNote;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Models\Incident;
use Heptapod\Models\User;
use Heptapod\Queries\IncidentsReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

#[Group('Incidents')]
final class IncidentNoteController extends Controller
{
    public function show(#[CurrentUser] User $user, int $incident, IncidentsReader $reader): JsonResponse
    {
        $incident = $reader->scoped($user)->findOrFail($incident);

        return $this->note($incident);
    }

    public function update(#[CurrentUser] User $user, Request $request, int $incident, IncidentsReader $reader, SaveIncidentNote $save, AuthorizeSiteWrite $authorize): JsonResponse
    {
        $data = Validator::make($request->all(), ['note' => ['present', 'nullable', 'string', 'max:10000'], 'replace' => ['sometimes', 'boolean:strict']])->validate();
        $replace = $request->boolean('replace', true);
        $note = $data['note'];
        if ($note !== null && ! is_string($note)) {
            throw new \LogicException('Validated incident note must be text.');
        }

        return $this->note($authorize->incident($user, $reader->scoped($user)->findOrFail($incident), static fn (Incident $visible): Incident => $save($visible, $user, $note, $replace)));
    }

    private function note(Incident $incident): JsonResponse
    {
        return response()->json(['note' => $incident->notes, 'note_author' => $incident->noteAuthor?->name,
            'note_updated_at' => $incident->note_updated_at?->toIso8601String()]);
    }
}
