<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One account's connection to one AI app, as the Owners' overview shows it. */
#[TypeScript]
final class AiConnectionData extends Data
{
    /**
     * @param  list<string>  $abilities
     * @param  list<array{id: int, name: string, archived: bool, short_name: string|null, accent_color: string|null, avatar: ClientAvatarData, is_internal: bool}>|null  $clients  null: all clients, future ones included
     */
    public function __construct(
        public readonly int $id,
        public readonly string $person,
        public readonly string $email,
        /** The name the app gave itself. */
        public readonly string $app,
        public readonly array $abilities,
        public readonly ?array $clients,
        public readonly string $connected_at,
        public readonly ?string $last_used_at,
    ) {}
}
