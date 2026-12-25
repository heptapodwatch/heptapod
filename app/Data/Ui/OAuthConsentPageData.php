<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final class OAuthConsentPageData extends Data
{
    public function __construct(
        /** What the app calls itself: untrusted text. */
        public readonly string $app_name,
        /** Where the answer goes, shown as text so the user can judge the app by it. */
        public readonly string $redirect_uri,
        public readonly string $account,
        public readonly bool $has_clients,
        /** The choices a refused answer made (read or write, all or client), so correcting it never starts from a wider one; otherwise the defaults. */
        public readonly string $access,
        public readonly string $reach,
        public readonly string $auth_token,
        public readonly string $csrf_token,
        public readonly string $instance,
        public readonly string $host,
    ) {}
}
