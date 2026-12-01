<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Checks\Execution\ManualRunRefused;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Models\Check;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Validation\ValidationException;

final readonly class RequestSiteChecks
{
    public function __construct(private RequestCheckRun $request, private CheckRegistry $registry) {}

    /** @return array{results: list<array{check_id: int, status: string, reason: ?string}>} */
    public function __invoke(Site $site, User $actor, bool $fastOnly = false): array
    {
        $results = [];
        $checks = Check::query()->where('site_id', $site->id)->where('enabled', true);
        $checks->getQuery()->orderBy('id');
        foreach ($checks->get() as $check) {
            $reason = null;
            if (! in_array($check->type, $this->registry->keys(), true) || $this->registry->availability($check->type)->reason !== null) {
                $reason = 'unavailable';
            } elseif ($fastOnly && $this->registry->get($check->type)->definition()->queue !== 'checks-fast') {
                $reason = 'fast_only';
            } elseif ($check->claim_token !== null) {
                $reason = 'busy';
            } else {
                try {
                    // A run that started since the check was read comes back as that run, not a new one.
                    if (($this->request)($check, RunOrigin::Manual, actor: $actor)->wasRecentlyCreated) {
                        $results[] = ['check_id' => $check->id, 'status' => 'queued', 'reason' => null];

                        continue;
                    }
                    $reason = 'busy';
                } catch (ValidationException $exception) {
                    if (! isset($exception->errors()['check'])) {
                        throw $exception;
                    }
                    $reason = 'busy';
                } catch (ManualRunRefused) {
                    $reason = 'queue_full';
                }
            }
            $results[] = ['check_id' => $check->id, 'status' => 'skipped', 'reason' => $reason];
        }

        return ['results' => $results];
    }
}
