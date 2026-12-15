<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The deploy an incident started during or shortly after (InstanceFeature::Deploys): a fact shown beside the incident and
 * in its alerts ("Started 3 min after deploy a1b2c3 began"), never a cause.
 */
#[TypeScript]
final class DeployAttributionData extends Data
{
    public function __construct(
        public readonly int $deploy_id,
        /** As the deploy script sent it: untrusted text. */
        public readonly ?string $ref,
        /** Minutes from the start of the deploy to the incident's first failure, rounded, at least 1. */
        public readonly int $minutes,
    ) {}
}
