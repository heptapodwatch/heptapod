<?php

declare(strict_types=1);

namespace Heptapod\Exceptions;

use RuntimeException;

/** A check page's `?incident=` names no incident of that check; thrown only after the viewer may see the check. */
final class UnknownCheckIncident extends RuntimeException {}
