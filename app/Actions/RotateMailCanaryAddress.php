<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Contracts\MailCanaryInbox;
use Heptapod\Models\Check;
use Heptapod\Models\User;

final readonly class RotateMailCanaryAddress
{
    public function __construct(private MailCanaryInbox $inbox, private AuthorizeSiteWrite $authorize) {}

    /** Authorized against the state it writes into: a revoked right or a site marked for deletion refuses under the lock. */
    public function __invoke(User $actor, Check $check): void
    {
        ($this->authorize)($actor, 'update', function (User $current) use ($check): void {
            $this->inbox->rotate($check->id);
            activity('audit')->causedBy($current)->performedOn($check)->event('mail_delivery.address_rotated')->log('mail_delivery.address_rotated');
        }, $check);
    }
}
