<?php

declare(strict_types=1);

namespace Heptapod\Settings;

use Spatie\LaravelSettings\SettingsRepositories\SettingsRepository;
use Spatie\LaravelSettings\Support\Crypto;

/**
 * The mail relay's bearer secret, encrypted in its own settings group that no Settings class holds: a General settings save
 * saves every property it loaded, and could otherwise write a revoked secret back. Only replace() writes it. Read once per
 * request or job (a scoped instance), like the instance feature toggles.
 */
final class CanaryMailRelaySecret
{
    private const string Group = 'canary_mail_relay';

    private bool $loaded = false;

    private ?string $secret = null;

    public function __construct(private readonly SettingsRepository $repository) {}

    public function current(): ?string
    {
        if (! $this->loaded) {
            $payload = $this->repository->getPropertyPayload(self::Group, 'secret');
            $secret = is_string($payload) ? Crypto::decrypt($payload) : null;
            $this->secret = is_string($secret) ? $secret : null;
            $this->loaded = true;
        }

        return $this->secret;
    }

    public function replace(string $secret): void
    {
        $this->repository->updatePropertiesPayload(self::Group, ['secret' => Crypto::encrypt($secret)]);
        $this->secret = $secret;
        $this->loaded = true;
    }
}
