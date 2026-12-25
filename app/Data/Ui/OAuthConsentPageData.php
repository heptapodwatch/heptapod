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
        /** Whether the user can see servers, which a connection limited to one client cannot. */
        public readonly bool $servers_available,
        /** Whether write access covers sites, checks, clients and maintenance, or only what every member may do. */
        public readonly bool $manages,
        /** read or write: the choice of a refused answer, so correcting it never starts from a wider one; otherwise read. */
        public readonly string $access,
        /** all or client: the choice of a refused answer, so correcting it never starts from a wider one; otherwise all. */
        public readonly string $reach,
        public readonly string $auth_token,
        public readonly string $csrf_token,
        public readonly string $instance,
        public readonly string $host,
    ) {}
}
