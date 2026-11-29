<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Heptapod\Actions\RotateMailCanaryAddress;
use Heptapod\Contracts\CheckKey;
use Heptapod\Models\Check;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

final class RotateMailCanaryAddressController extends Controller
{
    public function __invoke(#[CurrentUser] User $actor, int $site, int $check, SitePolicy $sites): RedirectResponse
    {
        $sites->visibleSites($actor)->whereKey($site)->firstOrFail();
        $target = Check::query()->where('site_id', $site)->findOrFail($check);
        // The route's feature:mail_delivery gate already refused an absent addon; the action is resolved only after it.
        abort_unless($target->type === CheckKey::MailDelivery, 404);
        app(RotateMailCanaryAddress::class)($actor, $target);

        Inertia::flash('toast', ['type' => 'warning', 'message' => __('mail_delivery.rotated')]);

        return redirect()->route('sites.checks.show', ['site' => $site, 'check' => $check]);
    }
}
