<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Actions;

use Heptapod\Addons\Servers\Server;
use Heptapod\Addons\Servers\ServerToken;
use Illuminate\Support\Facades\DB;

/**
 * Gives the bundled agent (the host-agent service) its endpoint and token, and Heptapod's own host its server row, without
 * any step by the operator. The token file in the host_agent volume is the source of truth: the agent reads it once at
 * start, so the row follows the file (a restored or reseeded database converges on it) and a new token is issued only
 * when the file is missing or unreadable as one. Idempotent: every run converges on the same file and row.
 */
final readonly class ProvisionHostAgent
{
    public function __invoke(): void
    {
        $directory = config()->string('servers.host_agent.directory');
        $tokenFile = $directory.'/token';
        $stored = is_file($tokenFile) ? file_get_contents($tokenFile) : false;
        $token = ServerToken::parse($stored === false ? null : trim($stored));
        DB::transaction(function () use ($token, $tokenFile): void {
            $query = Server::query()->where('own_host', true);
            $query->getQuery()->lockForUpdate();
            $server = $query->first() ?? Server::named('Heptapod')->forceFill(['own_host' => true]);
            if (! $token instanceof ServerToken) {
                $token = ServerToken::issue($server->public_id);
                // Before the row: a failure in between leaves a file the next run adopts.
                self::write($tokenFile, $token->plainText()."\n");
            }
            $server->forceFill(['public_id' => $token->publicId, 'token_hash' => $token->hash()])->save();
        });
        $endpoint = config()->string('servers.host_agent.endpoint')."\n";
        if (! is_file($directory.'/endpoint') || file_get_contents($directory.'/endpoint') !== $endpoint) {
            self::write($directory.'/endpoint', $endpoint);
        }
    }

    /**
     * Replaces the file at once, so the agent never reads half of it. Readable by the agent's user (nobody) too: only the
     * app and the host-agent service mount the volume.
     */
    private static function write(string $path, string $content): void
    {
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (file_put_contents($temporary, $content) === false || ! chmod($temporary, 0644) || ! rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException('Cannot write '.$path.' for the host agent.');
        }
    }
}
