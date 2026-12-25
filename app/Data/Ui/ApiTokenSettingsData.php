<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Models\OAuthConnection;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final class ApiTokenSettingsData extends Data
{
    /**
     * @param  list<array{id: int, name: string, abilities: list<string>, client_id: int|null, client_name: string|null, created_at: string|null, last_used_at: string|null, expires_at: string|null, is_connection: bool, read_only: bool}>  $tokens  is_connection: an AI app's connection owns it (OAuthConnection)
     * @param  list<string>  $abilities  the abilities this role may grant
     * @param  list<string>  $client_abilities  the abilities it may grant a token limited to one client
     * @param  array{read: list<string>, write: list<string>, manage: list<string>, agent-read: list<string>}  $presets
     * @param  array{read-everything: list<string>, deploy-automation: list<string>|null, full-access: list<string>}  $starting_points
     * @param  list<array{id: int, name: string, short_name: string|null, accent_color: string|null, avatar: ClientAvatarData, is_internal: bool}>  $clients  the clients the tokens are limited to
     */
    public function __construct(
        public readonly array $tokens,
        public readonly array $abilities,
        public readonly array $client_abilities,
        public readonly array $presets,
        public readonly array $starting_points,
        public readonly array $clients,
        /** Whether the user can limit a token to one client at all. */
        public readonly bool $has_clients,
        public readonly string $timezone,
        /** The address an AI app connects to; null while AI connections are off. */
        public readonly ?string $mcp_url,
        /** After how many days without use an app's connection ends. */
        public readonly int $connection_days = OAuthConnection::UnusedDays,
    ) {}
}
