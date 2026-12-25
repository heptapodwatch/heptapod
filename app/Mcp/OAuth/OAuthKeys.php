<?php

declare(strict_types=1);

namespace Heptapod\Mcp\OAuth;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The keys behind every connection: the pair that signs access tokens and the key that encrypts codes and refresh tokens.
 * Made when a user first opens a consent page and kept in the database, encrypted with APP_KEY, so they outlive the container, every
 * process shares them and a database backup holds them. The encryption key is its own, not APP_KEY, so apps stay
 * connected when APP_KEY is rotated with APP_PREVIOUS_KEYS.
 */
final class OAuthKeys
{
    private const int Row = 1;

    /** @var array{private: string, public: string, encryption: string}|null */
    private ?array $keys = null;

    /** Without keys no code or token was ever issued, so whatever a request presents is invalid. */
    public function exist(): bool
    {
        return ($this->keys ??= $this->stored()) !== null;
    }

    public function privateKey(): string
    {
        return $this->keys()['private'];
    }

    public function publicKey(): string
    {
        return $this->keys()['public'];
    }

    public function encryptionKey(): string
    {
        return $this->keys()['encryption'];
    }

    /** @return array{private: string, public: string, encryption: string} */
    private function keys(): array
    {
        return $this->keys ??= $this->stored() ?? DB::transaction(function (): array {
            // The first requests can arrive together: one makes the keys, the others wait here and read them.
            DB::statement('LOCK TABLE oauth_keys IN SHARE ROW EXCLUSIVE MODE');

            return $this->stored() ?? $this->generate();
        });
    }

    /** @return array{private: string, public: string, encryption: string}|null */
    private function stored(): ?array
    {
        $row = DB::table('oauth_keys')->where('id', self::Row)->first();
        if ($row === null) {
            return null;
        }
        /** @var \stdClass&object{private_key: string, public_key: string, encryption_key: string} $row */

        return ['private' => Crypt::decryptString($row->private_key), 'public' => Crypt::decryptString($row->public_key),
            'encryption' => Crypt::decryptString($row->encryption_key)];
    }

    /** @return array{private: string, public: string, encryption: string} */
    private function generate(): array
    {
        $pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 4096]);
        if ($pair === false || ! openssl_pkey_export($pair, $private) || ! is_string($private)) {
            throw new \RuntimeException('OpenSSL could not generate the OAuth signing keys: '.openssl_error_string());
        }
        $details = openssl_pkey_get_details($pair);
        if ($details === false || ! is_string($details['key'] ?? null)) {
            throw new \RuntimeException('OpenSSL could not read the OAuth public key: '.openssl_error_string());
        }
        $keys = ['private' => $private, 'public' => $details['key'], 'encryption' => base64_encode(random_bytes(32))];
        DB::table('oauth_keys')->insert(['id' => self::Row, 'private_key' => Crypt::encryptString($keys['private']), 'public_key' => Crypt::encryptString($keys['public']),
            'encryption_key' => Crypt::encryptString($keys['encryption']), 'created_at' => CarbonImmutable::now('UTC')]);

        return $keys;
    }
}
