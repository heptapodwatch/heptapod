<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Actions;

use Heptapod\Addons\Servers\Server;
use Heptapod\Addons\Servers\ServerToken;
use Illuminate\Support\Facades\DB;

/**
 * Gives the bundled agent (the host-agent service) its token, and the own host its server row, without any step by the
 * operator; its address is fixed (BUNDLED_ENDPOINT in agent/src/main.rs). The row comes first and is committed on its
 * own: if the token cannot be written, System → Server still shows the host, and its "No report" opens after the start-up
 * grace (EvaluateServerIssues). The token file in the host_agent volume is the source of truth: the agent reads it once
 * at start, so the row follows the file (a restored or reseeded database converges on it) and a new token is issued only
 * when the file is missing or unreadable as one. Idempotent: every run converges on the same file, mode and row.
 */
final readonly class ProvisionHostAgent
{
    public function __invoke(): void
    {
        $server = $this->ownHost();
        $tokenFile = config()->string('servers.host_agent.directory').'/token';
        $stored = is_file($tokenFile) ? file_get_contents($tokenFile) : false;
        $token = ServerToken::parse($stored === false ? null : trim($stored));
        if (! $token instanceof ServerToken) {
            $token = ServerToken::issue($server->public_id);
            // Before the row's hash: a failure in between leaves a file the next run adopts.
            $this->write($tokenFile, $token->plainText()."\n");
        }
        $server->forceFill(['public_id' => $token->publicId, 'token_hash' => $token->hash()])->save();
        $this->restrict($tokenFile);
    }

    /** The own host's row, created with a hash no token matches until the token is written. */
    private function ownHost(): Server
    {
        return DB::transaction(static function (): Server {
            $query = Server::query()->where('own_host', true);
            $query->getQuery()->lockForUpdate();
            $server = $query->first();
            if ($server instanceof Server) {
                return $server;
            }
            $server = Server::named('Heptapod')->forceFill(['own_host' => true]);
            $server->forceFill(['token_hash' => ServerToken::issue($server->public_id)->hash()])->save();

            return $server;
        });
    }

    /** Replaces the file at once, so the agent never reads half of it. */
    private function write(string $path, string $content): void
    {
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (file_put_contents($temporary, $content) === false) {
            throw new \RuntimeException('Cannot write '.$path.' for the host agent.');
        }
        $this->restrict($temporary);
        if (! rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException('Cannot write '.$path.' for the host agent.');
        }
    }

    /** Readable by its writer and the agent's group (servers.host_agent.group) only. */
    private function restrict(string $path): void
    {
        if (! chmod($path, 0640) || ! chgrp($path, config()->integer('servers.host_agent.group'))) {
            throw new \RuntimeException('Cannot restrict '.$path.' to the host agent\'s group.');
        }
    }
}
