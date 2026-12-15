<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The outcome of a deploy. A finish stores Succeeded or Failed; NotFinished is derived for a deploy started with
 * expects_finish whose grace ended without one. A start-only deploy has no outcome.
 */
#[TypeScript]
enum DeployStatus: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case NotFinished = 'not_finished';
}
