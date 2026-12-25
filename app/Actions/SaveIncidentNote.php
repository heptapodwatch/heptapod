<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Events\Notifications\NotificationLocks;
use Heptapod\Models\Incident;
use Heptapod\Models\User;
use Heptapod\Support\Api\ApiProblem;

final class SaveIncidentNote
{
    /** Without $replace a note that exists stays: the refusal carries it to a caller who may read incidents. */
    public function __invoke(Incident $incident, User $actor, ?string $text, bool $replace = true): Incident
    {
        return NotificationLocks::transaction(static function () use ($incident, $actor, $text, $replace): Incident {
            // NotificationLocks: the author's key (the note names it) before the incident row the update writes.
            NotificationLocks::users([$actor->id]);
            if (! $replace) {
                NotificationLocks::incidents([$incident->id]);
                $incident->refresh();
                if ($incident->notes !== null) {
                    throw new ApiProblem('note_exists', 409, $actor->tokenCan('incidents:read') ? ['note' => $incident->notes, 'note_author' => $incident->noteAuthor?->name,
                        'note_updated_at' => $incident->note_updated_at?->toIso8601String()] : []);
                }
            }
            $incident->update(['notes' => $text, 'note_author_user_id' => $text === null ? null : $actor->id,
                'note_updated_at' => $text === null ? null : now()]);

            return $incident;
        });
    }
}
