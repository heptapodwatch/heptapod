<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/** What the experimental servers addon needs from core: who may see servers. Whether they exist is InstanceFeature::Servers. */
interface ServersAccess
{
    /** Owners and Admins only, and never through an API token limited to one client, whatever the role. */
    public function allows(Authenticatable $user): bool;

    /** The release whose agent the install command fetches: this version when it is a release, else the newest release the update check knows; null when neither exists. */
    public function agentReleaseTag(): ?string;
}
